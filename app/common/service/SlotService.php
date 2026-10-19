<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\CpsGroup;
use app\common\model\Game;
use app\common\model\GameSlot;
use app\common\model\System;
use app\common\model\User;
use think\facade\Db;
use think\facade\Log;

/**
 * 名额分配服务
 */
class SlotService
{
    private static function getAdProgressConfig(): array
    {
        $totalMinutes = max(1, min(30, (int)System::get('ad_progress_total_minutes', '15')));
        $fastMinutes = max(0, min($totalMinutes, (int)System::get('ad_progress_fast_minutes', '2')));
        $fastPercent = max(0, min(90, (int)System::get('ad_progress_fast_percent', '50')));
        $fastPercent = (int)(floor($fastPercent / 10) * 10);
        $desc = trim((string)System::get('ad_progress_desc', '进度受广告观看时长、活跃行为及平台权重影响，仅供参考'));

        return [
            'total_minutes' => $totalMinutes,
            'total_seconds' => $totalMinutes * 60,
            'fast_minutes' => $fastMinutes,
            'fast_seconds' => $fastMinutes * 60,
            'fast_percent' => $fastPercent,
            'desc' => $desc,
        ];
    }

    private static function calcAdProgress(string $startedAt, array $config): array
    {
        $totalSeconds = max(60, (int)$config['total_seconds']);
        $fastSeconds = max(0, min($totalSeconds, (int)$config['fast_seconds']));
        $fastPercent = max(0, min(90, (int)$config['fast_percent']));
        $startedAt = trim($startedAt);
        $percent = 0;
        $elapsedSeconds = 0;

        if ($startedAt !== '') {
            $startTs = strtotime($startedAt);
            if ($startTs) {
                $elapsedSeconds = max(0, time() - $startTs);
                if ($elapsedSeconds >= $totalSeconds) {
                    $percent = 100;
                } elseif ($fastSeconds > 0 && $elapsedSeconds <= $fastSeconds) {
                    $percent = (int)floor((($elapsedSeconds / $fastSeconds) * $fastPercent) / 10) * 10;
                } else {
                    $slowSeconds = max(1, $totalSeconds - $fastSeconds);
                    $slowElapsed = max(0, $elapsedSeconds - $fastSeconds);
                    $rawPercent = $fastPercent + (($slowElapsed / $slowSeconds) * (100 - $fastPercent));
                    $percent = (int)floor($rawPercent / 10) * 10;
                }
            }
        }

        $percent = max(0, min(100, $percent));

        return [
            'started_at' => $startedAt,
            'elapsed_seconds' => $elapsedSeconds,
            'remaining_seconds' => $percent >= 100 ? 0 : max(0, $totalSeconds - $elapsedSeconds),
            'percent' => $percent,
            'remaining_percent' => max(0, 100 - $percent),
            'total_minutes' => (int)$config['total_minutes'],
            'total_seconds' => $totalSeconds,
            'fast_minutes' => (int)$config['fast_minutes'],
            'fast_seconds' => $fastSeconds,
            'fast_percent' => $fastPercent,
            'desc' => $config['desc'],
        ];
    }

    private static function resolveProgressStartAt(GameSlot $slot, array $playTimes): string
    {
        $startedAt = trim((string)($slot->progress_started_at ?? ''));
        if ($startedAt !== '') {
            return $startedAt;
        }

        $assignedTs = strtotime((string)$slot->assigned_at) ?: 0;
        foreach ($playTimes as $playTime) {
            $playTs = strtotime((string)$playTime) ?: 0;
            if ($playTs > 0 && $playTs >= $assignedTs) {
                return (string)$playTime;
            }
        }

        return '';
    }

    public static function markAdProgressStarted(int $slotId): void
    {
        if ($slotId <= 0) {
            return;
        }

        try {
            Db::name('game_slot')
                ->where('id', $slotId)
                ->where(function ($query) {
                    $query->whereNull('progress_started_at')->whereOr('progress_started_at', '');
                })
                ->update(['progress_started_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            Log::warning('设置名额广告进度起始时间失败: slot_id=' . $slotId . ' ' . $e->getMessage());
        }
    }

    /**
     * 申请游戏名额
     * @param int $userId 用户ID
     * @param int $gameId 游戏ID
     * @return array ['success' => bool, 'slot' => GameSlot|null, 'message' => string, 'jump_params' => array|null]
     */
    public static function applySlot(int $userId, int $gameId): array
    {
        // 检查游戏是否存在
        $game = Game::find($gameId);
        if (!$game || $game->status != 1) {
            return [
                'success' => false,
                'slot' => null,
                'message' => '游戏不存在',
                'jump_params' => null,
            ];
        }
        
        // 检查用户是否存在
        $user = User::find($userId);
        if (!$user || $user->status != 1) {
            return [
                'success' => false,
                'slot' => null,
                'message' => '用户不存在',
                'jump_params' => null,
            ];
        }
        
        // 检查用户是否已有该游戏的有效名额（改用 appid 查询，兼容老数据）
        $existingSlot = GameSlot::where('user_id', $userId)
            ->where('status', GameSlot::STATUS_ACTIVE)
            ->where(function($query) use ($game, $gameId) {
                // 优先匹配 appid（新数据）
                $query->where('game_appid', $game->appid)
                      // 兼容老数据：匹配 game_id 且 appid 为空
                      ->whereOr(function($q) use ($gameId) {
                          $q->where('game_id', $gameId)
                            ->where(function($q2) {
                                $q2->whereNull('game_appid')->whereOr('game_appid', '');
                            });
                      });
            })
            ->find();
        
        if ($existingSlot) {
            return [
                'success' => true,
                'slot' => $existingSlot,
                'message' => '您已申请过该游戏',
                'jump_params' => $existingSlot->getJumpParams(),
            ];
        }
        
        // 开启事务，使用SELECT FOR UPDATE防止并发
        Db::startTrans();
        try {
            // 查找空闲合作组（使用悲观锁）
            $availableGroup = null;
            $hasRecycleCooldown = false;
            $todayStart = date('Y-m-d 00:00:00');
            $groups = CpsGroup::where('status', 1)->lock(true)->select();
            
            foreach ($groups as $group) {
                // 检查该合作组中该游戏是否已被占用（改用 appid，兼容老数据）
                $occupied = GameSlot::where('cps_group_id', $group->id)
                    ->where('status', GameSlot::STATUS_ACTIVE)
                    ->where(function($query) use ($game, $gameId) {
                        // 优先匹配 appid（新数据）
                        $query->where('game_appid', $game->appid)
                              // 兼容老数据：匹配 game_id 且 appid 为空
                              ->whereOr(function($q) use ($gameId) {
                                  $q->where('game_id', $gameId)
                                    ->where(function($q2) {
                                        $q2->whereNull('game_appid')->whereOr('game_appid', '');
                                    });
                              });
                    })
                    ->lock(true)
                    ->find();
                
                if ($occupied) {
                    continue;
                }

                // 仅当当前无占用时，检查最近一次回收是否发生在今天（当天回收次日可分配）
                $latestRecycled = GameSlot::where('cps_group_id', $group->id)
                    ->where('status', GameSlot::STATUS_RECYCLED)
                    ->where(function($query) use ($game, $gameId) {
                        // 优先匹配 appid（新数据）
                        $query->where('game_appid', $game->appid)
                              // 兼容老数据：匹配 game_id 且 appid 为空
                              ->whereOr(function($q) use ($gameId) {
                                  $q->where('game_id', $gameId)
                                    ->where(function($q2) {
                                        $q2->whereNull('game_appid')->whereOr('game_appid', '');
                                    });
                              });
                    })
                    ->whereNotNull('recycled_at')
                    ->where('recycled_at', '<>', '')
                    ->order('recycled_at', 'desc')
                    ->order('id', 'desc')
                    ->lock(true)
                    ->find();

                if ($latestRecycled && $latestRecycled->recycled_at >= $todayStart) {
                    $hasRecycleCooldown = true;
                    continue;
                }

                $availableGroup = $group;
                break;
            }
            
            if (!$availableGroup) {
                Db::rollback();
                return [
                    'success' => false,
                    'slot' => null,
                    'message' => $hasRecycleCooldown ? '名额当天回收后次日可重新分配，请明天再试' : '名额已满，请稍后再试',
                    'jump_params' => null,
                ];
            }
            
            // 创建名额记录
            $slot = new GameSlot();
            $slot->game_id = $gameId;
            $slot->game_appid = $game->appid; // 添加 appid
            $slot->cps_group_id = $availableGroup->id;
            $slot->user_id = $userId;
            $slot->org_id = $user->org_id;
            $slot->redirect_code = self::generateRedirectCode();
            $slot->status = GameSlot::STATUS_ACTIVE;
            $slot->assigned_at = date('Y-m-d H:i:s');
            $slot->save();
            
            Db::commit();
            
            // 生成H5推广链接（必须成功，否则申请失败）
            try {
                $h5Link = H5LinkService::generateLink($gameId, $availableGroup->id);
                if (!$h5Link) {
                    // H5链接生成失败，回滚申请
                    Log::warning('H5链接生成失败，回滚申请: game_id=' . $gameId . ' group_id=' . $availableGroup->id);
                    
                    // 删除刚创建的名额记录
                    $slot->delete();
                    
                    return [
                        'success' => false,
                        'slot' => null,
                        'message' => '申请失败，请联系渠道商',
                        'jump_params' => null,
                    ];
                }
            } catch (\Exception $e) {
                Log::error('生成H5链接异常: game_id=' . $gameId . ' group_id=' . $availableGroup->id . ' ' . $e->getMessage());
                
                // 删除刚创建的名额记录
                $slot->delete();
                
                return [
                    'success' => false,
                    'slot' => null,
                    'message' => '申请失败，请联系渠道商',
                    'jump_params' => null,
                ];
            }
            
            return [
                'success' => true,
                'slot' => $slot,
                'message' => '申请成功',
                'jump_params' => $slot->getJumpParams(),
            ];
            
        } catch (\Exception $e) {
            Db::rollback();
            return [
                'success' => false,
                'slot' => null,
                'message' => '系统繁忙，请重试',
                'jump_params' => null,
            ];
        }
    }

    /**
     * 获取用户的游戏名额列表
     * @param int $userId 用户ID
     * @return array
     */
    public static function getUserSlots(int $userId, string $statusFilter = ''): array
    {
        $query = GameSlot::with(['game', 'cpsGroup'])
            ->where('user_id', $userId);
        
        if ($statusFilter) {
            $query->where('status', $statusFilter);
        }
        
        $slots = $query->order('assigned_at', 'desc')->select();
        
        // 批量查询每个游戏的活跃人数（独立IP数）
        $gameIds = [];
        $slotIds = [];
        foreach ($slots as $slot) {
            $gameIds[] = $slot->game_id;
            $slotIds[] = $slot->id;
        }
        $activeCounts = [];
        if ($gameIds) {
            $rows = Db::name('play_log')
                ->where('user_id', $userId)
                ->whereIn('game_id', array_unique($gameIds))
                ->field('game_id, COUNT(DISTINCT ip) as uv')
                ->group('game_id')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $activeCounts[$row['game_id']] = (int)$row['uv'];
            }
        }
        
        // 批量查询每个名额的用户实际收益（从daily_bill表统计user_amount）
        $userIncomes = [];
        if ($slotIds) {
            $rows = Db::name('daily_bill')
                ->where('user_id', $userId)
                ->whereIn('game_slot_id', $slotIds)
                ->field('game_slot_id, SUM(user_amount) as total_user_income')
                ->group('game_slot_id')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $userIncomes[$row['game_slot_id']] = (float)$row['total_user_income'];
            }
        }

        $playTimesByGame = [];
        if ($gameIds) {
            $rows = Db::name('play_log')
                ->where('user_id', $userId)
                ->whereIn('game_id', array_unique($gameIds))
                ->field('game_id, created_at')
                ->order('created_at', 'asc')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $playTimesByGame[(int)$row['game_id']][] = $row['created_at'];
            }
        }

        $adProgressConfig = self::getAdProgressConfig();

        $result = [];
        foreach ($slots as $slot) {
            // 使用属性访问器获取关联数据（会自动使用预加载的数据）
            $game = $slot->game;
            $cpsGroup = $slot->cpsGroup;
            
            // 直接在这里判断有效性，避免重复查询
            $isActive = $slot->status === GameSlot::STATUS_ACTIVE;
            $remainingDays = $isActive ? $slot->getRemainingDays() : -1;
            $actualRemainingDays = $isActive ? $slot->getActualRemainingDays() : -1;
            $groupOk = $cpsGroup && $cpsGroup->status == 1;
            $gameOk = $game && $game->status == 1;
            $isValid = $isActive && $actualRemainingDays >= 0 && $groupOk && $gameOk;
            
            $jumpParams = null;
            if ($isActive && $game && $cpsGroup) {
                // 查询H5推广链接
                $h5Link = Db::name('game_h5_link')
                    ->where('game_id', $slot->game_id)
                    ->where('cps_group_id', $slot->cps_group_id)
                    ->where('status', 1)
                    ->value('promoted_link');

                $jumpParams = [
                    'appid' => $game->appid ?? '',
                    'gh_id' => $game->gh_id ?? '',
                    'cps_param' => $cpsGroup->cps_param ?? '',
                    'h5_link' => $h5Link ?: '',
                ];
            }
            
            // 使用从daily_bill统计的用户实际收益，而不是game_slot.total_income
            $userIncome = $userIncomes[$slot->id] ?? 0;
            $progressStartedAt = self::resolveProgressStartAt($slot, $playTimesByGame[(int)$slot->game_id] ?? []);
            $adProgress = self::calcAdProgress($progressStartedAt, $adProgressConfig);
            
            $result[] = [
                'id' => $slot->id,
                'game_id' => $slot->game_id,
                'game_name' => $game ? $game->name : '',
                'game_icon' => $game ? $game->icon : '',
                'game_desc' => $game ? ($game->description ?? '') : '',
                'game_appid' => $game ? ($game->appid ?? '') : '',
                'cps_param' => $cpsGroup ? ($cpsGroup->cps_param ?? '') : '',
                'cps_rate' => $game ? ($game->cps_rate ?? 0) : 0,
                'status' => $slot->status,
                'redirect_code' => $slot->redirect_code ?? '',
                'total_income' => $userIncome, // 用户实际收益
                'assigned_at' => $slot->assigned_at,
                'last_income_at' => $slot->last_income_at,
                'remaining_days' => $remainingDays,
                'is_valid' => $isValid,
                'active_count' => $activeCounts[$slot->game_id] ?? 0,
                'ad_progress' => $adProgress,
                'jump_params' => $jumpParams,
            ];
        }
        
        return $result;
    }

    /**
     * 获取游戏的名额状态
     * @param int $gameId 游戏ID
     * @param int $userId 当前用户ID(可选)
     * @return array ['available' => bool, 'user_applied' => bool, 'available_count' => int, 'status' => string]
     */
    public static function getGameSlotStatus(int $gameId, int $userId = 0): array
    {
        $game = Game::find($gameId);
        if (!$game) {
            return [
                'available' => false,
                'user_applied' => false,
                'available_count' => 0,
                'status' => 'full',
            ];
        }

        $todayStart = date('Y-m-d 00:00:00');
        $groups = CpsGroup::where('status', 1)->select();
        $availableCount = 0;

        foreach ($groups as $group) {
            // 和申请逻辑保持一致：有 active 占用则不可用
            $occupied = GameSlot::where('cps_group_id', $group->id)
                ->where('status', GameSlot::STATUS_ACTIVE)
                ->where(function($query) use ($game, $gameId) {
                    $query->where('game_appid', $game->appid)
                          ->whereOr(function($q) use ($gameId) {
                              $q->where('game_id', $gameId)
                                ->where(function($q2) {
                                    $q2->whereNull('game_appid')->whereOr('game_appid', '');
                                });
                          });
                })
                ->find();

            if ($occupied) {
                continue;
            }

            // 当天回收过则次日才可用（视同占用）
            $latestRecycled = GameSlot::where('cps_group_id', $group->id)
                ->where('status', GameSlot::STATUS_RECYCLED)
                ->where(function($query) use ($game, $gameId) {
                    $query->where('game_appid', $game->appid)
                          ->whereOr(function($q) use ($gameId) {
                              $q->where('game_id', $gameId)
                                ->where(function($q2) {
                                    $q2->whereNull('game_appid')->whereOr('game_appid', '');
                                });
                          });
                })
                ->whereNotNull('recycled_at')
                ->where('recycled_at', '<>', '')
                ->order('recycled_at', 'desc')
                ->order('id', 'desc')
                ->find();

            if ($latestRecycled && $latestRecycled->recycled_at >= $todayStart) {
                continue;
            }

            $availableCount++;
        }

        $available = $availableCount > 0;
        
        // 检查当前用户是否已申请
        $userApplied = false;
        if ($userId > 0) {
            $userApplied = GameSlot::where('user_id', $userId)
                ->where('status', GameSlot::STATUS_ACTIVE)
                ->where(function($query) use ($game, $gameId) {
                    $query->where('game_appid', $game->appid)
                          ->whereOr(function($q) use ($gameId) {
                              $q->where('game_id', $gameId)
                                ->where(function($q2) {
                                    $q2->whereNull('game_appid')->whereOr('game_appid', '');
                                });
                          });
                })
                ->find() !== null;
        }
        
        // 确定状态标签
        $status = 'available'; // 有名额
        if ($userApplied) {
            $status = 'applied'; // 已申请
        } elseif (!$available) {
            $status = 'full'; // 已满
        }
        
        return [
            'available' => $available,
            'user_applied' => $userApplied,
            'available_count' => $availableCount,
            'status' => $status,
        ];
    }

    /**
     * 回收名额
     * @param int $slotId 名额ID
     * @param string $reason 回收原因
     * @param int $operatorId 操作人ID(0表示系统自动)
     * @return bool
     */
    public static function recycleSlot(int $slotId, string $reason, int $operatorId = 0): bool
    {
        $slot = GameSlot::find($slotId);
        if (!$slot || $slot->status !== GameSlot::STATUS_ACTIVE) {
            return false;
        }
        
        $slot->status = GameSlot::STATUS_RECYCLED;
        $slot->recycled_at = date('Y-m-d H:i:s');
        $slot->recycle_reason = $reason;
        $slot->recycled_by = $operatorId;
        
        return $slot->save();
    }

    /**
     * 执行名额回收检查(定时任务调用)
     * @return array ['recycled_count' => int, 'details' => array]
     */
    public static function runRecycleCheck(): array
    {
        $slots = GameSlot::where('status', GameSlot::STATUS_ACTIVE)->select();
        
        $recycledCount = 0;
        $details = [];
        
        foreach ($slots as $slot) {
            if ($slot->shouldRecycle()) {
                $reason = empty($slot->last_income_at) 
                    ? GameSlot::RECYCLE_REASON_NO_INCOME 
                    : GameSlot::RECYCLE_REASON_INACTIVE;
                
                if (self::recycleSlot($slot->id, $reason, 0)) {
                    $recycledCount++;
                    $details[] = [
                        'slot_id' => $slot->id,
                        'user_id' => $slot->user_id,
                        'game_id' => $slot->game_id,
                        'reason' => $reason,
                    ];
                }
            }
        }
        
        return [
            'recycled_count' => $recycledCount,
            'details' => $details,
        ];
    }

    /**
     * 生成唯一的重定向码
     * @return string 8位随机字符串
     */
    private static function generateRedirectCode(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $length = 8;
        
        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= $chars[random_int(0, strlen($chars) - 1)];
            }
            // 检查是否已存在
            $exists = GameSlot::where('redirect_code', $code)->find();
        } while ($exists);
        
        return $code;
    }

    /**
     * 获取名额统计概览
     * @return array
     */
    public static function getSlotStats(): array
    {
        $totalGames = Game::where('status', 1)->count();
        $totalGroups = CpsGroup::where('status', 1)->count();
        
        $totalSlots = $totalGames * $totalGroups;
        $usedSlots = GameSlot::where('status', GameSlot::STATUS_ACTIVE)->count();
        $recycledSlots = GameSlot::where('status', GameSlot::STATUS_RECYCLED)->count();
        
        return [
            'total' => $totalSlots,
            'used' => $usedSlots,
            'available' => $totalSlots - $usedSlots,
            'recycled' => $recycledSlots,
        ];
    }
}
