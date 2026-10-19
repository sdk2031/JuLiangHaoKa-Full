<?php
declare(strict_types=1);

namespace app\api\controller;

use think\facade\Request;
use think\facade\Db;
use think\facade\Cache;
use app\common\model\Game as GameModel;
use app\common\model\GameSlot;
use app\common\model\PlayLog;
use app\common\service\JwtService;
use app\common\service\SlotService;
use app\common\service\WxCodeService;
use app\common\service\H5LinkService;

class Game
{
    private function hasGameAppidColumn(): bool
    {
        static $checked = null;
        if ($checked !== null) {
            return $checked;
        }

        try {
            $columns = Db::query("SHOW COLUMNS FROM game_slot LIKE 'game_appid'");
            $checked = !empty($columns);
        } catch (\Throwable $e) {
            $checked = false;
        }

        return $checked;
    }

    private function remember(string $key, int $ttl, callable $resolver)
    {
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }
        $value = $resolver();
        Cache::set($key, $value, $ttl);
        return $value;
    }

    private function normalizeCpsPath(string $cpsParam): string
    {
        $cpsParam = trim($cpsParam);
        if ($cpsParam === '') {
            return '';
        }
        return strpos($cpsParam, '?wxgamepro=') === 0 ? $cpsParam : '?wxgamepro=' . $cpsParam;
    }

    private function getCategoryNameMap(): array
    {
        return $this->remember('api:game:category:name_map', 60, function () {
            return \app\common\model\GameCategory::column('name', 'id');
        });
    }

    private function addSlotIndexRow(array &$index, string $prefix, array $row, bool $hasGameAppidColumn): void
    {
        $groupId = (int)($row['cps_group_id'] ?? 0);
        if ($groupId <= 0) {
            return;
        }

        $appid = $hasGameAppidColumn ? trim((string)($row['game_appid'] ?? '')) : '';
        if ($appid !== '') {
            $index[$prefix . '_by_appid'][$appid][$groupId] = 1;
            return;
        }

        $gameId = (int)($row['game_id'] ?? 0);
        if ($gameId > 0) {
            $index[$prefix . '_by_game_id'][$gameId][$groupId] = 1;
        }
    }

    private function addSlotHistoryIndexRow(array &$index, array $row, bool $hasGameAppidColumn): void
    {
        $gameId = (int)($row['game_id'] ?? 0);
        if ($gameId > 0) {
            $index['recycled_history_by_game_id'][$gameId] = 1;
        }

        $appid = $hasGameAppidColumn ? trim((string)($row['game_appid'] ?? '')) : '';
        if ($appid !== '') {
            $index['recycled_history_by_appid'][$appid] = 1;
        }
    }

    private function addSlotHistoryTimeIndexRow(array &$index, array $row, bool $hasGameAppidColumn): void
    {
        $recycledAt = (string)($row['last_recycled_at'] ?? $row['recycled_at'] ?? '');
        if ($recycledAt === '') {
            return;
        }

        $gameId = (int)($row['game_id'] ?? 0);
        if ($gameId > 0) {
            $current = $index['recycled_history_time_by_game_id'][$gameId] ?? '';
            if ($current === '' || $recycledAt > $current) {
                $index['recycled_history_time_by_game_id'][$gameId] = $recycledAt;
            }
        }

        $appid = $hasGameAppidColumn ? trim((string)($row['game_appid'] ?? '')) : '';
        if ($appid !== '') {
            $current = $index['recycled_history_time_by_appid'][$appid] ?? '';
            if ($current === '' || $recycledAt > $current) {
                $index['recycled_history_time_by_appid'][$appid] = $recycledAt;
            }
        }
    }

    private function getSlotSortIndex(array $enabledGroups): array
    {
        $enabledGroups = array_values(array_unique(array_map('intval', $enabledGroups)));
        sort($enabledGroups);

        $emptyIndex = [
            'active_by_game_id' => [],
            'active_by_appid' => [],
            'recycled_by_game_id' => [],
            'recycled_by_appid' => [],
            'recycled_history_by_game_id' => [],
            'recycled_history_by_appid' => [],
            'recycled_history_time_by_game_id' => [],
            'recycled_history_time_by_appid' => [],
        ];

        if (empty($enabledGroups)) {
            return $emptyIndex;
        }

        $todayStart = date('Y-m-d 00:00:00');
        $cacheKey = 'api:game:slot_sort_index:v4:' . date('Ymd') . ':' . md5(implode(',', $enabledGroups));

        return $this->remember($cacheKey, 20, function () use ($enabledGroups, $todayStart, $emptyIndex) {
            $index = $emptyIndex;
            $hasGameAppidColumn = $this->hasGameAppidColumn();
            $field = $hasGameAppidColumn ? 'cps_group_id, game_id, game_appid' : 'cps_group_id, game_id';

            $activeRows = Db::name('game_slot')
                ->whereIn('cps_group_id', $enabledGroups)
                ->where('status', GameSlot::STATUS_ACTIVE)
                ->field($field)
                ->select()
                ->toArray();

            foreach ($activeRows as $row) {
                $this->addSlotIndexRow($index, 'active', $row, $hasGameAppidColumn);
            }

            $recycledRows = Db::name('game_slot')
                ->whereIn('cps_group_id', $enabledGroups)
                ->where('status', GameSlot::STATUS_RECYCLED)
                ->whereNotNull('recycled_at')
                ->where('recycled_at', '<>', '')
                ->where('recycled_at', '>=', $todayStart)
                ->field($field)
                ->select()
                ->toArray();

            foreach ($recycledRows as $row) {
                $this->addSlotIndexRow($index, 'recycled', $row, $hasGameAppidColumn);
            }

            $recycledHistoryRows = Db::name('game_slot')
                ->whereNotNull('recycled_at')
                ->where('recycled_at', '<>', '')
                ->field($hasGameAppidColumn ? 'game_id, game_appid' : 'game_id')
                ->select()
                ->toArray();

            foreach ($recycledHistoryRows as $row) {
                $this->addSlotHistoryIndexRow($index, $row, $hasGameAppidColumn);
            }

            $historyTimeField = $hasGameAppidColumn
                ? 'game_id, game_appid, MAX(recycled_at) as last_recycled_at'
                : 'game_id, MAX(recycled_at) as last_recycled_at';
            $historyTimeRows = Db::name('game_slot')
                ->whereNotNull('recycled_at')
                ->where('recycled_at', '<>', '')
                ->field($historyTimeField)
                ->group($hasGameAppidColumn ? 'game_id, game_appid' : 'game_id')
                ->select()
                ->toArray();

            foreach ($historyTimeRows as $row) {
                $this->addSlotHistoryTimeIndexRow($index, $row, $hasGameAppidColumn);
            }

            return $index;
        });
    }

    /**
     * 从JWT获取当前用户ID
     */
    private function getUserId(): int
    {
        $token = JwtService::getTokenFromHeader();
        if (!$token) {
            return 0;
        }
        $data = JwtService::verifyToken($token, 'user');
        return $data ? (int)($data['id'] ?? 0) : 0;
    }

    /**
     * 计算一批游戏的名额状态
     * @param array $items GameModel[]
     * @param int $userId
     * @param array $enabledGroups
     * @return array
     */
    private function buildSlotStatusData(array $items, int $userId, array $enabledGroups, array $slotIndex = []): array
    {
        if (empty($items)) {
            return [];
        }

        $categories = $this->getCategoryNameMap();

        $gameIds = array_map(function ($g) {
            return (int)$g->id;
        }, $items);

        $appidToGameId = [];
        foreach ($items as $g) {
            $appid = (string)($g->appid ?? '');
            if ($appid !== '') {
                $appidToGameId[$appid] = (int)$g->id;
            }
        }

        $totalGroups = count($enabledGroups);
        $todayStart = date('Y-m-d 00:00:00');
        $hasGameAppidColumn = $this->hasGameAppidColumn();

        $occupiedMap = [];
        $recycledTodayMap = [];
        $recycledHistoryMap = [];
        $userAppliedMap = [];

        if ($totalGroups > 0 && !empty($gameIds) && !empty($slotIndex)) {
            foreach ($items as $g) {
                $gid = (int)$g->id;
                $appid = (string)($g->appid ?? '');

                foreach (($slotIndex['active_by_game_id'][$gid] ?? []) as $groupId => $_) {
                    $occupiedMap[$gid][(int)$groupId] = 1;
                }
                if ($appid !== '') {
                    foreach (($slotIndex['active_by_appid'][$appid] ?? []) as $groupId => $_) {
                        $occupiedMap[$gid][(int)$groupId] = 1;
                    }
                }

                foreach (($slotIndex['recycled_by_game_id'][$gid] ?? []) as $groupId => $_) {
                    $recycledTodayMap[$gid][(int)$groupId] = 1;
                }
                if ($appid !== '') {
                    foreach (($slotIndex['recycled_by_appid'][$appid] ?? []) as $groupId => $_) {
                        $recycledTodayMap[$gid][(int)$groupId] = 1;
                    }
                }

                if (!empty($slotIndex['recycled_history_by_game_id'][$gid])) {
                    $recycledHistoryMap[$gid] = true;
                }
                if ($appid !== '' && !empty($slotIndex['recycled_history_by_appid'][$appid])) {
                    $recycledHistoryMap[$gid] = true;
                }
            }
        } elseif ($totalGroups > 0 && !empty($gameIds)) {
            $activeQuery = Db::name('game_slot')
                ->whereIn('cps_group_id', $enabledGroups)
                ->where('status', \app\common\model\GameSlot::STATUS_ACTIVE);

            if ($hasGameAppidColumn) {
                $activeQuery->where(function ($q) use ($gameIds, $appidToGameId) {
                    $q->whereIn('game_id', $gameIds);
                    if (!empty($appidToGameId)) {
                        $q->whereOr('game_appid', 'in', array_keys($appidToGameId));
                    }
                })->field('cps_group_id, game_id, game_appid');
            } else {
                $activeQuery->whereIn('game_id', $gameIds)
                    ->field('cps_group_id, game_id');
            }

            $activeRows = $activeQuery->select()->toArray();

            foreach ($activeRows as $row) {
                $gid = 0;
                $slotAppid = $hasGameAppidColumn ? (string)($row['game_appid'] ?? '') : '';
                if ($hasGameAppidColumn && $slotAppid !== '' && isset($appidToGameId[$slotAppid])) {
                    $gid = (int)$appidToGameId[$slotAppid];
                } else {
                    $slotGameId = (int)($row['game_id'] ?? 0);
                    if (in_array($slotGameId, $gameIds, true)) {
                        $gid = $slotGameId;
                    }
                }
                if ($gid > 0) {
                    $occupiedMap[$gid][(int)$row['cps_group_id']] = 1;
                }
            }

            $recycledQuery = Db::name('game_slot')
                ->whereIn('cps_group_id', $enabledGroups)
                ->where('status', \app\common\model\GameSlot::STATUS_RECYCLED)
                ->where('recycled_at', '>=', $todayStart);

            if ($hasGameAppidColumn) {
                $recycledQuery->where(function ($q) use ($gameIds, $appidToGameId) {
                    $q->whereIn('game_id', $gameIds);
                    if (!empty($appidToGameId)) {
                        $q->whereOr('game_appid', 'in', array_keys($appidToGameId));
                    }
                })->field('cps_group_id, game_id, game_appid');
            } else {
                $recycledQuery->whereIn('game_id', $gameIds)
                    ->field('cps_group_id, game_id');
            }

            $recycledRows = $recycledQuery->select()->toArray();

            foreach ($recycledRows as $row) {
                $gid = 0;
                $slotAppid = $hasGameAppidColumn ? (string)($row['game_appid'] ?? '') : '';
                if ($hasGameAppidColumn && $slotAppid !== '' && isset($appidToGameId[$slotAppid])) {
                    $gid = (int)$appidToGameId[$slotAppid];
                } else {
                    $slotGameId = (int)($row['game_id'] ?? 0);
                    if (in_array($slotGameId, $gameIds, true)) {
                        $gid = $slotGameId;
                    }
                }
                if ($gid > 0) {
                    $recycledTodayMap[$gid][(int)$row['cps_group_id']] = 1;
                }
            }

            $recycledHistoryQuery = Db::name('game_slot')
                ->whereNotNull('recycled_at')
                ->where('recycled_at', '<>', '');

            if ($hasGameAppidColumn) {
                $recycledHistoryQuery->where(function ($q) use ($gameIds, $appidToGameId) {
                    $q->whereIn('game_id', $gameIds);
                    if (!empty($appidToGameId)) {
                        $q->whereOr('game_appid', 'in', array_keys($appidToGameId));
                    }
                })->field('game_id, game_appid');
            } else {
                $recycledHistoryQuery->whereIn('game_id', $gameIds)
                    ->field('game_id');
            }

            $recycledHistoryRows = $recycledHistoryQuery->select()->toArray();

            foreach ($recycledHistoryRows as $row) {
                $gid = 0;
                $slotAppid = $hasGameAppidColumn ? (string)($row['game_appid'] ?? '') : '';
                if ($hasGameAppidColumn && $slotAppid !== '' && isset($appidToGameId[$slotAppid])) {
                    $gid = (int)$appidToGameId[$slotAppid];
                } else {
                    $slotGameId = (int)($row['game_id'] ?? 0);
                    if (in_array($slotGameId, $gameIds, true)) {
                        $gid = $slotGameId;
                    }
                }
                if ($gid > 0) {
                    $recycledHistoryMap[$gid] = true;
                }
            }
        }

        if ($totalGroups > 0 && !empty($gameIds) && $userId > 0) {
            $userQuery = Db::name('game_slot')
                ->where('user_id', $userId)
                ->where('status', \app\common\model\GameSlot::STATUS_ACTIVE);

            if ($hasGameAppidColumn) {
                $userQuery->where(function ($q) use ($gameIds, $appidToGameId) {
                    $q->whereIn('game_id', $gameIds);
                    if (!empty($appidToGameId)) {
                        $q->whereOr('game_appid', 'in', array_keys($appidToGameId));
                    }
                })->field('game_id, game_appid');
            } else {
                $userQuery->whereIn('game_id', $gameIds)
                    ->field('game_id');
            }

            $userRows = $userQuery->select()->toArray();

            foreach ($userRows as $row) {
                $gid = 0;
                $slotAppid = $hasGameAppidColumn ? (string)($row['game_appid'] ?? '') : '';
                if ($hasGameAppidColumn && $slotAppid !== '' && isset($appidToGameId[$slotAppid])) {
                    $gid = (int)$appidToGameId[$slotAppid];
                } else {
                    $slotGameId = (int)($row['game_id'] ?? 0);
                    if (in_array($slotGameId, $gameIds, true)) {
                        $gid = $slotGameId;
                    }
                }
                if ($gid > 0) {
                    $userAppliedMap[$gid] = true;
                }
            }
        }

        $data = [];
        foreach ($items as $game) {
            $gid = (int)$game->id;
            $occupiedGroups = isset($occupiedMap[$gid]) ? array_keys($occupiedMap[$gid]) : [];
            $recycledGroups = isset($recycledTodayMap[$gid]) ? array_keys($recycledTodayMap[$gid]) : [];
            $blockedGroups = array_unique(array_merge($occupiedGroups, $recycledGroups));
            $availableCount = max(0, $totalGroups - count($blockedGroups));
            $userApplied = !empty($userAppliedMap[$gid]);
            $hasRecycledHistory = !empty($recycledHistoryMap[$gid]);
            $appid = (string)($game->appid ?? '');
            $lastRecycledAt = '';
            if (isset($slotIndex['recycled_history_time_by_game_id'][$gid])) {
                $lastRecycledAt = (string)$slotIndex['recycled_history_time_by_game_id'][$gid];
            }
            if ($appid !== '' && isset($slotIndex['recycled_history_time_by_appid'][$appid])) {
                $appidRecycledAt = (string)$slotIndex['recycled_history_time_by_appid'][$appid];
                if ($lastRecycledAt === '' || $appidRecycledAt > $lastRecycledAt) {
                    $lastRecycledAt = $appidRecycledAt;
                }
            }
            $slotStatus = $userApplied ? 'applied' : ($availableCount > 0 ? 'available' : 'full');

            if ($availableCount > 0 && !$hasRecycledHistory) {
                $sortRank = 0;
            } elseif (!$hasRecycledHistory) {
                $sortRank = 1;
            } elseif ($availableCount <= 0) {
                $sortRank = 2;
            } else {
                $sortRank = 3;
            }

            $data[] = [
                'id' => $game->id,
                'name' => $game->name,
                'icon' => $game->icon,
                'description' => $game->description,
                'category_id' => $game->category_id,
                'category_name' => $categories[$game->category_id] ?? '',
                'appid' => $game->appid,
                'gh_id' => $game->gh_id,
                'is_recommended' => $game->is_recommended ?? 0,
                'commission_rate' => $game->commission_rate ?? 0,
                'cps_param' => $game->cps_param ?? '',
                'slot_status' => $slotStatus,
                'available_count' => $availableCount,
                '_raw_available_count' => $availableCount,
                '_occupied_group_count' => count($occupiedGroups),
                '_recycled_today_group_count' => count($recycledGroups),
                '_has_recycled_history' => $hasRecycledHistory ? 1 : 0,
                '_last_recycled_at' => $lastRecycledAt,
                '_full_sort_flag' => $sortRank,
                '_returning_cps_percent' => $game->returning_cps_percent ?? 0,
                '_created_at' => $game->created_at ?? '',
            ];
        }

        return $data;
    }

    /**
     * 游戏列表（增加名额状态）
     */
    public function list()
    {
        $page = (int)Request::get('page', 1);
        $limit = (int)Request::get('limit', 20);
        $keyword = Request::get('keyword', '');
        $categoryId = (int)Request::get('category_id', 0);
        $recommended = Request::get('recommended', '');
        $userId = $this->getUserId();
        $cacheKey = 'api:game:list:v12:' . md5(json_encode([
            'page' => $page,
            'limit' => $limit,
            'keyword' => $keyword,
            'category_id' => $categoryId,
            'recommended' => $recommended,
        ], JSON_UNESCAPED_UNICODE));

        $payload = $this->remember($cacheKey, 20, function () use ($page, $limit, $keyword, $categoryId, $recommended) {
            $enabledGroups = \app\common\model\CpsGroup::where('status', 1)->column('id');
            $slotIndex = $this->getSlotSortIndex($enabledGroups);
            $query = GameModel::alias('g')
                ->where('g.status', 1)
                ->field('g.*');

            if ($keyword) {
                $query->where('g.name', 'like', "%{$keyword}%");
            }
            if ($categoryId > 0) {
                $query->where('g.category_id', $categoryId);
            }
            if ($recommended !== '') {
                $query->where('g.is_recommended', ((int)$recommended) === 1 ? 1 : 0);
            }

            $rawPage = 1;
            $rawPageSize = max(100, $limit * 5);
            $targetCount = max(1, $page * $limit);
            $rankedData = [
                0 => [],
                1 => [],
                2 => [],
                3 => [],
            ];

            while (true) {
                $rawItems = (clone $query)
                    ->order('is_recommended', 'desc')
                    ->order('commission_rate', 'desc')
                    ->order('returning_cps_percent', 'desc')
                    ->order('created_at', 'desc')
                    ->order('id', 'desc')
                    ->page($rawPage, $rawPageSize)
                    ->select()
                    ->all();

                if (empty($rawItems)) {
                    break;
                }

                $chunkData = $this->buildSlotStatusData($rawItems, 0, $enabledGroups, $slotIndex);
                foreach ($chunkData as $row) {
                    $rank = (int)($row['_full_sort_flag'] ?? 0);
                    if (!isset($rankedData[$rank])) {
                        $rank = 3;
                    }
                    $rankedData[$rank][] = $row;
                }

                if (count($rawItems) < $rawPageSize) {
                    break;
                }

                if (count($rankedData[0]) >= $targetCount) {
                    break;
                }

                $rawPage++;
                if ($rawPage > 300) {
                    break;
                }
            }

            foreach ([2, 3] as $recycledRank) {
                usort($rankedData[$recycledRank], function ($a, $b) {
                    $aTime = (string)($a['_last_recycled_at'] ?? '');
                    $bTime = (string)($b['_last_recycled_at'] ?? '');
                    if ($aTime === $bTime) {
                        return (int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0);
                    }
                    if ($aTime === '') {
                        return 1;
                    }
                    if ($bTime === '') {
                        return -1;
                    }
                    return strcmp($aTime, $bTime);
                });
            }

            $data = array_merge($rankedData[0], $rankedData[3], $rankedData[1], $rankedData[2]);
            $data = array_slice($data, max(0, ($page - 1) * $limit), $limit);
            foreach ($data as &$row) {
                unset(
                    $row['_full_sort_flag'],
                    $row['_returning_cps_percent'],
                    $row['_created_at'],
                    $row['_raw_available_count'],
                    $row['_occupied_group_count'],
                    $row['_recycled_today_group_count'],
                    $row['_has_recycled_history'],
                    $row['_last_recycled_at']
                );
            }
            unset($row);

            return [
                'code' => 0,
                'data' => $data,
                'total' => count($data),
            ];
        });

        // 用户态轻量补丁：单独标记当前页哪些是“已申请”
        if ($userId > 0 && !empty($payload['data']) && is_array($payload['data'])) {
            $gameIds = [];
            $appidToGameId = [];
            foreach ($payload['data'] as $row) {
                $gid = (int)($row['id'] ?? 0);
                if ($gid > 0) {
                    $gameIds[] = $gid;
                }
                $appid = (string)($row['appid'] ?? '');
                if ($appid !== '' && $gid > 0) {
                    $appidToGameId[$appid] = $gid;
                }
            }
            $gameIds = array_values(array_unique($gameIds));

            if (!empty($gameIds)) {
                $hasGameAppidColumn = $this->hasGameAppidColumn();
                $userQuery = Db::name('game_slot')
                    ->where('user_id', $userId)
                    ->where('status', \app\common\model\GameSlot::STATUS_ACTIVE);

                if ($hasGameAppidColumn) {
                    $userQuery->where(function ($q) use ($gameIds, $appidToGameId) {
                        $q->whereIn('game_id', $gameIds);
                        if (!empty($appidToGameId)) {
                            $q->whereOr('game_appid', 'in', array_keys($appidToGameId));
                        }
                    })->field('game_id, game_appid');
                } else {
                    $userQuery->whereIn('game_id', $gameIds)
                        ->field('game_id');
                }

                $userRows = $userQuery->select()->toArray();

                $appliedMap = [];
                foreach ($userRows as $uRow) {
                    $gid = 0;
                    $slotAppid = $hasGameAppidColumn ? (string)($uRow['game_appid'] ?? '') : '';
                    if ($hasGameAppidColumn && $slotAppid !== '' && isset($appidToGameId[$slotAppid])) {
                        $gid = (int)$appidToGameId[$slotAppid];
                    } else {
                        $slotGameId = (int)($uRow['game_id'] ?? 0);
                        if (in_array($slotGameId, $gameIds, true)) {
                            $gid = $slotGameId;
                        }
                    }
                    if ($gid > 0) {
                        $appliedMap[$gid] = true;
                    }
                }

                if (!empty($appliedMap)) {
                    foreach ($payload['data'] as &$row) {
                        $gid = (int)($row['id'] ?? 0);
                        if ($gid > 0 && !empty($appliedMap[$gid])) {
                            $row['slot_status'] = 'applied';
                        }
                    }
                    unset($row);
                }
            }
        }

        return json($payload);
    }

    /**
     * 游戏详情
     */
    public function detail()
    {
        $id = (int)Request::get('id');
        $userId = $this->getUserId();

        $game = GameModel::find($id);
        if (!$game) {
            return json(['code' => 1, 'msg' => '游戏不存在']);
        }

        $slotStatus = SlotService::getGameSlotStatus($game->id, $userId);

        return json([
            'code' => 0,
            'data' => [
                'id' => $game->id,
                'name' => $game->name,
                'icon' => $game->icon,
                'description' => $game->description,
                'appid' => $game->appid,
                'gh_id' => $game->gh_id,
                'slot_status' => $slotStatus['status'],
                'available_count' => $slotStatus['available_count'],
            ],
        ]);
    }

    /**
     * 申请游戏名额
     * POST /api/game/apply  {game_id}
     */
    public function apply()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $gameId = (int)Request::post('game_id');
        if ($gameId <= 0) {
            return json(['code' => 1, 'msg' => '游戏ID不能为空']);
        }

        $result = SlotService::applySlot($userId, $gameId);

        if (!$result['success']) {
            return json(['code' => 1, 'msg' => $result['message']]);
        }

        return json([
            'code' => 0,
            'msg' => $result['message'],
            'data' => [
                'slot_id' => $result['slot']->id,
                'jump_params' => $result['jump_params'],
            ],
        ]);
    }

    /**
     * 我的游戏名额列表
     * GET /api/game/mylist?status=active|recycled
     */
    public function mylist()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $status = Request::get('status', '');
        $slots = SlotService::getUserSlots($userId, $status);

        return json([
            'code' => 0,
            'data' => $slots,
        ]);
    }

    /**
     * 获取跳转参数
     * GET /api/game/jump?slot_id=xxx
     */
    public function jump()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $slotId = (int)Request::get('slot_id');
        if ($slotId <= 0) {
            return json(['code' => 1, 'msg' => '名额ID不能为空']);
        }

        $slot = GameSlot::find($slotId);
        if (!$slot || $slot->user_id !== $userId) {
            return json(['code' => 1, 'msg' => '名额不存在']);
        }

        if (!$slot->isValid()) {
            return json(['code' => 1, 'msg' => '名额已失效，请重新申请']);
        }

        // 记录访问日志
        PlayLog::create([
            'user_id' => $userId,
            'game_id' => $slot->game_id,
            'ip' => Request::ip(),
        ]);

        $jumpParams = $slot->getJumpParams();

        return json([
            'code' => 0,
            'data' => [
                'slot_id' => $slot->id,
                'game_name' => $slot->game ? $slot->game->name : '',
                'appid' => $jumpParams['appid'],
                'gh_id' => $jumpParams['gh_id'],
                'cps_param' => $jumpParams['cps_param'],
                'path' => $this->normalizeCpsPath($jumpParams['cps_param']),
            ],
        ]);
    }

    /**
     * 释放游戏名额（用户主动释放）
     * POST /api/game/release  {slot_id}
     */
    public function release()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $slotId = (int)Request::post('slot_id');
        if ($slotId <= 0) {
            return json(['code' => 1, 'msg' => '名额ID不能为空']);
        }

        $slot = GameSlot::where('id', $slotId)->where('user_id', $userId)->find();
        if (!$slot) {
            return json(['code' => 1, 'msg' => '名额不存在']);
        }

        if ($slot->status !== GameSlot::STATUS_ACTIVE) {
            return json(['code' => 1, 'msg' => '该名额已失效']);
        }

        $result = SlotService::recycleSlot($slotId, '用户主动释放', 0);
        if (!$result) {
            return json(['code' => 1, 'msg' => '释放失败，请重试']);
        }

        return json(['code' => 0, 'msg' => '释放成功']);
    }

    /**
     * 旧的play方法保留兼容（已废弃，建议用apply+jump）
     */
    public function play()
    {
        $gameId = (int)Request::post('game_id');
        if (!$gameId) {
            return json(['code' => 1, 'msg' => '游戏ID不能为空']);
        }

        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        // 直接走申请流程
        $result = SlotService::applySlot($userId, $gameId);
        if (!$result['success']) {
            return json(['code' => 1, 'msg' => $result['message']]);
        }

        return json([
            'code' => 0,
            'msg' => '申请成功',
            'data' => [
                'jump_params' => $result['jump_params'],
            ],
        ]);
    }

    /**
     * 通过名额ID获取游戏信息（小程序码扫码用，无需登录）
     * GET /api/game/slotInfo?slot_id=xxx
     */
    public function slotInfo()
    {
        $slotId = (int)Request::get('slot_id');
        if ($slotId <= 0) {
            return json(['code' => 1, 'msg' => '参数错误']);
        }

        $slot = GameSlot::with(['game', 'cpsGroup'])->find($slotId);
        if (!$slot || $slot->status !== GameSlot::STATUS_ACTIVE) {
            return json(['code' => 1, 'msg' => '名额不存在或已失效']);
        }

        $game = $slot->game;
        $cpsGroup = $slot->cpsGroup;
        $cpsParam = $cpsGroup ? ($cpsGroup->cps_param ?? '') : '';

        // 查询H5推广链接
        $h5Link = Db::name('game_h5_link')
            ->where('game_id', $slot->game_id)
            ->where('cps_group_id', $slot->cps_group_id)
            ->where('status', 1)
            ->value('promoted_link');

        return json([
            'code' => 0,
            'data' => [
                'game_id' => $slot->game_id,
                'game_name' => $game ? $game->name : '',
                'game_icon' => $game ? $game->icon : '',
                'appid' => $game ? ($game->appid ?? '') : '',
                'cps_param' => $cpsParam,
                'h5_link' => $h5Link ?: '',
            ],
        ]);
    }

    /**
     * 生成小程序码
     * GET /api/game/qrcode?slot_id=xxx
     */
    public function qrcode()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $slotId = (int)Request::get('slot_id');
        if ($slotId <= 0) {
            return json(['code' => 1, 'msg' => '参数错误']);
        }

        $slot = GameSlot::where('id', $slotId)->where('user_id', $userId)->find();
        if (!$slot || $slot->status !== GameSlot::STATUS_ACTIVE) {
            return json(['code' => 1, 'msg' => '名额不存在或已失效']);
        }

        $game = $slot->game;
        $cpsGroup = $slot->cpsGroup;
        if (!$game || !$cpsGroup) {
            return json(['code' => 1, 'msg' => '游戏或合作组数据异常']);
        }

        $inviteCode = '';
        $user = \app\common\model\User::find($userId);
        if ($user) $inviteCode = $user->invite_code ?? '';

        // scene最长32字符，用slot_id+invite_code缩短
        $scene = 's=' . $slotId;
        if ($inviteCode) $scene .= '&i=' . $inviteCode;

        // page必须是已发布的页面路径（不带前导斜杠）
        $page = 'pages/share/share';

        $base64 = WxCodeService::generateCode($scene, $page);
        if (!$base64) {
            return json(['code' => 1, 'msg' => '生成小程序码失败，请检查APPID和SECRET配置']);
        }

        return json([
            'code' => 0,
            'data' => [
                'qrcode' => $base64,
                'game_name' => $game->name,
                'game_icon' => $game->icon,
            ],
        ]);
    }

    /**
     * 短链接跳转 - 302重定向到H5推广链接
     * GET /api/go/:code
     */
    public function go()
    {
        $code = Request::route('code', '');
        if (empty($code)) {
            return response('链接无效', 404);
        }

        // 查找名额信息
        $slot = Db::name('game_slot')
            ->where('redirect_code', $code)
            ->where('status', 'active')
            ->find();

        $link = H5LinkService::getLinkByCode($code);
        if (!$link) {
            return response('链接不存在或已失效', 404);
        }

        // 记录试玩日志
        if ($slot) {
            try {
                SlotService::markAdProgressStarted((int)$slot['id']);
                Db::name('play_log')->insert([
                    'user_id' => $slot['user_id'] ?: 0,
                    'game_id' => $slot['game_id'],
                    'game_appid' => $slot['game_appid'] ?? '', // 添加 appid
                    'ip' => Request::ip(),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                // 记录失败不影响跳转
            }
        }

        return redirect($link, 302);
    }

    /**
     * 获取短链接
     * GET /api/game/shortLink?slot_id=xxx
     */
    public function shortLink()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '请先登录']);
        }

        $slotId = (int)Request::get('slot_id');
        if ($slotId <= 0) {
            return json(['code' => 1, 'msg' => '参数错误']);
        }

        $slot = GameSlot::where('id', $slotId)->where('user_id', $userId)->find();
        if (!$slot || $slot->status !== GameSlot::STATUS_ACTIVE) {
            return json(['code' => 1, 'msg' => '名额不存在或已失效']);
        }

        if (empty($slot->redirect_code)) {
            return json(['code' => 1, 'msg' => '短链接未生成']);
        }

        // 检查H5链接是否存在
        $h5Link = Db::name('game_h5_link')
            ->where('game_id', $slot->game_id)
            ->where('cps_group_id', $slot->cps_group_id)
            ->where('status', 1)
            ->value('promoted_link');

        if (!$h5Link) {
            // 尝试即时生成
            $h5Link = H5LinkService::generateLink($slot->game_id, $slot->cps_group_id);
            if (!$h5Link) {
                return json(['code' => 1, 'msg' => 'H5链接暂未生成，请稍后重试']);
            }
        }

        // 构建短链接URL（使用当前请求的host）
        $host = Request::scheme() . '://' . Request::host();
        $shortUrl = $host . '/go/' . $slot->redirect_code;

        return json([
            'code' => 0,
            'data' => [
                'short_url' => $shortUrl,
                'redirect_code' => $slot->redirect_code,
            ],
        ]);
    }
}
