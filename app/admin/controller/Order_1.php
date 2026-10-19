<?php
namespace app\admin\controller;

use think\facade\Db;
use think\facade\View;
use think\facade\Cache;
use app\common\helper\AuHelper;
use app\common\service\BlacklistService;
use app\common\service\OrderSecurityService;
use app\common\service\OrderCallbackService;
use app\common\service\OrderStatusService;
use app\common\service\OrderSubmitLimitService;
use app\common\service\ProductionOverdueService;
use app\admin\service\AdminEmployeeService;
use app\admin\service\AuthService;
use app\common\service\FeaturePolicyService;
use app\common\service\UploadPathService;
use app\common\service\SystemEventLogService;
use app\common\service\IdcardService;
class Order extends Base
{
    protected static $customOrderFieldsColumnChecked = null;

    public function __construct()
    {
        parent::__construct(); // 调用父类构造函数，执行登录检查
        AuHelper::check();      // 然后执行授权检查
    }
    // 订单列表
    public function index()
    {
        if (request()->isAjax()) {
            $this->ensureCustomOrderFieldsColumn();
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            // 获取分页参数
            $page = max(1, intval(input('page', 1)));
            $limit = intval(input('limit', 15));
            $top_agent_id = $this->normalizeAdminOrderSearchKeyword(input('top_agent_id', ''), true);
            if ($limit < 1) {
                $limit = 15;
            } elseif ($top_agent_id !== '' && $limit > 500) {
                $limit = 500;
            } elseif ($top_agent_id === '' && $limit > 50) {
                $limit = 50;
            }

            // 生成缓存键
            $cacheVersion = $this->getOrderListCacheVersion();
            $cacheInput = input();
            unset($cacheInput['_t'], $cacheInput['no_cache']);
            $cacheInput['page'] = $page;
            $cacheInput['limit'] = $limit;
            ksort($cacheInput);
            $cacheKey = 'order_list_v9_' . $cacheVersion . '_' . md5(json_encode($cacheInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            
            // 尝试从缓存获取（缓存30秒）
            $cachedResult = $this->safeCacheGet($cacheKey, false);
            if ($cachedResult !== false && !input('no_cache') && is_array($cachedResult) && isset($cachedResult['code'])) {
                // 添加缓存标识
                $cachedResult['from_cache'] = true;
                return json($cachedResult);
            }
            $offset = ($page - 1) * $limit;

            // 获取搜索条件
            $where = [];
            $order_no = $this->normalizeAdminOrderSearchKeyword(input('order_no', ''), true);
            $partner_order_no = $this->normalizeAdminOrderSearchKeyword(input('partner_order_no', ''), true);
            $api_name = $this->normalizeAdminOrderSearchKeyword(input('api_name', ''));
            $customer_info = $this->normalizeAdminOrderSearchKeyword(input('customer_info', ''), true);
            $production_info = $this->normalizeAdminOrderSearchKeyword(input('production_info', ''), true);
            $product_name = $this->normalizeAdminOrderSearchKeyword(input('product_name', ''));
            $product_code = $this->normalizeAdminOrderSearchKeyword(input('product_code', ''));
            $fulfillment_status = $this->normalizeAdminOrderSearchKeyword(input('fulfillment_status', ''));
            $activation_state = $this->normalizeAdminOrderSearchKeyword(input('activation_state', input('activation_status_filter', '')));
            $settlement_status = $this->normalizeAdminOrderSearchKeyword(input('settlement_status', ''));
            $refund_status = $this->normalizeAdminOrderSearchKeyword(input('refund_status', ''));
            $pay_status = $this->normalizeAdminOrderSearchKeyword(input('pay_status', ''));
            $payment_scope = $this->normalizeAdminOrderSearchKeyword(input('payment_scope', ''));
            $strict_payment_scope = intval(input('strict_payment_scope', 0)) === 1;
            $self_only = intval(input('self_only', 0)) === 1;
            $shipping_status = $this->normalizeAdminOrderSearchKeyword(input('shipping_status', ''));
            $activation_status = $this->normalizeAdminOrderSearchKeyword(input('activation_status', ''));
            $agent_info = $this->normalizeAdminOrderSearchKeyword(input('agent_info', ''), true);
            $card_type = $this->normalizeAdminOrderSearchKeyword(input('card_type', '')); // 卡类型筛选
            $security_status = $this->normalizeAdminOrderSearchKeyword(input('security_status', ''));
            $start_time = $this->normalizeAdminOrderSearchKeyword(input('start_time', ''));
            $end_time = $this->normalizeAdminOrderSearchKeyword(input('end_time', ''));
            $time_type = $this->normalizeAdminOrderSearchKeyword(input('time_type', 'create')); // 时间类型：create（创建时间）或 update（更新时间）
            $production_overdue = $this->isProductionPageRequest() && intval(input('production_overdue', 0)) === 1;

            $batch_order_nos = input('order_nos', '');
            $has_explicit_search = $this->hasAdminOrderExplicitSearch(
                $order_no,
                $batch_order_nos,
                $customer_info,
                $production_info,
                $product_name,
                $partner_order_no,
                $fulfillment_status,
                $activation_state,
                $settlement_status,
                $refund_status
            );

            // 订单编号支持本地订单号、上游订单号和下游单号
            $this->appendAdminOrderNoWhere($where, $order_no, $batch_order_nos);
            if ($partner_order_no !== '') {
                $where[] = ['partner_order_no', 'like', '%' . $partner_order_no . '%'];
            }
            
            // 渠道筛选（兼容 api_name / api:xxx / self:ID）
            $this->appendChannelWhere($where, $api_name);
            
            // 客户信息支持姓名、手机号和证件号
            if (!empty($customer_info)) {
                $where[] = ['customer_name|phone|idcard', 'like', '%' . $customer_info . '%'];
            }
            
            // 生产信息支持生产号码、物流公司和物流单号
            if (!empty($production_info)) {
                $where[] = ['production_number|express_company|tracking_number', 'like', '%' . $production_info . '%'];
            }
            
            // 产品信息筛选：支持产品名称模糊和产品ID
            if (!empty($product_name)) {
                $this->appendProductKeywordWhere($where, $product_name);
            }
            $this->appendProductCodeWhere($where, $product_code);
            
            $this->appendNewOrderStatusWhere($where, $fulfillment_status, $activation_state, $settlement_status, $refund_status);
            $this->appendProductionStatusWhere($where, $shipping_status, $activation_status);

            $this->appendAdminPayStatusWhere($where, $pay_status);
            $this->appendAdminOrderPaymentScopeWhere($where, $payment_scope, $pay_status, $has_explicit_search, $strict_payment_scope);
            
            // 代理信息支持代理ID、用户名、实名、手机号
            $this->appendAgentInfoWhere($where, $agent_info);
            $this->appendTopAgentTeamWhere($where, $top_agent_id);
            
            // 卡类型筛选
            if ($card_type !== '' && $card_type !== null) {
                $where[] = ['card_type', '=', $card_type];
            }
            if ($security_status !== '' && $security_status !== null) {
                $where[] = ['security_check_status', '=', $security_status];
            }
            
            // 时间筛选：根据 time_type 决定筛选字段
            $timeFieldMap = [
                'create' => 'create_time',
                'update' => 'update_time',
                'jh' => 'jh_time',
                'js' => 'js_time'
            ];
            $timeField = isset($timeFieldMap[$time_type]) ? $timeFieldMap[$time_type] : 'create_time';
            if (!empty($start_time)) {
                $where[] = [$timeField, '>=', $start_time];
            }
            if (!empty($end_time)) {
                $where[] = [$timeField, '<=', $end_time . ' 23:59:59'];
            }
            $employeeScopeResult = $this->appendCurrentEmployeeOrderScopeWhere($where);
            if ($employeeScopeResult !== null) {
                return json($employeeScopeResult);
            }

            try {
                // 列表页只取渲染需要的字段，避免把大字段和图片地址整包返回
                $orderQuery = Db::table('order')
                    ->field($this->getAdminOrderListFieldList())
                    ->where($where);
                if ($self_only) {
                    $this->applySelfOrderWhere($orderQuery);
                }
                if ($strict_payment_scope && $payment_scope === 'normal') {
                    $this->applyAdminOrderProductionPaymentScopeWhere($orderQuery);
                }
                if ($payment_scope === 'settlement_payable') {
                    $this->applyAdminOrderSettlementPayableScopeWhere($orderQuery);
                }
                if ($payment_scope === 'settlement_preview') {
                    $this->applyAdminOrderSettlementPreviewScopeWhere($orderQuery);
                }
                $productionOverdueCount = null;
                if ($production_overdue) {
                    ProductionOverdueService::applyQuery($orderQuery);
                    $productionOverdueCount = intval((clone $orderQuery)->count());
                }
                $statusCounts = $this->getAdminOrderStatusCounts(
                    $this->removeWhereCondition($where, 'fulfillment_status', '='),
                    $cacheVersion,
                    input('no_cache'),
                    $self_only,
                    $strict_payment_scope,
                    $payment_scope,
                    ''
                );

                $orders = $orderQuery
                    ->order('create_time desc')
                    ->limit($offset, $limit)
                    ->select();

                // 获取总数（按筛选条件短缓存，避免翻页时重复 count 大表）
                $count = $productionOverdueCount !== null
                    ? $productionOverdueCount
                    : $this->getCachedAdminOrderListCount(
                        $where,
                        $cacheVersion,
                        input('no_cache'),
                        $self_only,
                        $strict_payment_scope,
                        $payment_scope
                    );
                if (empty($orders)) {
                    $result = [
                        'code' => 0,
                        'msg' => '',
                        'count' => $count,
                        'status_counts' => $statusCounts,
                        'data' => [],
                        'from_cache' => false,
                        'query_time' => microtime(true) - (isset($_SERVER['REQUEST_TIME_FLOAT']) ? $_SERVER['REQUEST_TIME_FLOAT'] : 0)
                    ];
                    $this->safeCacheSet($cacheKey, $result, 30);
                    return json($result);
                }

                // 转换为数组格式便于处理
                $orders = $orders->toArray();
                $blacklistLookup = $this->buildBlacklistLookup($orders);
                $orderNos = array_values(array_filter(array_map(function ($row) {
                    return trim((string)($row['order_no'] ?? ''));
                }, $orders)));
                $paymentRecordMap = [];
                if (!empty($orderNos)) {
                    try {
                        $paymentRecords = Db::name('payment_records')
                            ->field('id, order_no, amount, pay_channel, pay_mode, pay_status, transaction_id, refund_amount')
                            ->whereIn('order_no', array_unique($orderNos))
                            ->whereIn('pay_status', [1, 2, 3])
                            ->order('id desc')
                            ->select()
                            ->toArray();
                        foreach ($paymentRecords as $paymentRecord) {
                            $recordOrderNo = trim((string)($paymentRecord['order_no'] ?? ''));
                            if ($recordOrderNo === '' || isset($paymentRecordMap[$recordOrderNo])) {
                                continue;
                            }
                            $paymentRecordMap[$recordOrderNo] = $paymentRecord;
                        }
                    } catch (\Throwable $e) {
                        $paymentRecordMap = [];
                    }
                }

                // 批量获取代理商信息
                $agentIds = array_filter(array_column($orders, 'agent_id'));
                $agents = [];
                $topAgents = [];
                $employeeOwnerMap = [];
                if (!empty($agentIds)) {
                    $agentIds = array_unique(array_map('intval', $agentIds));
                    $agentList = Db::table('agents')
                        ->field('id, parent_id, real_name, username, mobile')
                        ->whereIn('id', $agentIds)
                        ->select();
                    foreach ($agentList as $agent) {
                        $agents[$agent['id']] = [
                            'id' => (int)$agent['id'],
                            'parent_id' => (int)($agent['parent_id'] ?? 0),
                            'real_name' => $agent['real_name'],
                            'username' => $agent['username'],
                            'mobile' => $this->formatAgentMobileForDisplay($agent['mobile'] ?? '')
                        ];
                    }
                    $topAgents = $this->buildOrderTopAgentMap($agents);
                    $employeeOwnerMap = $this->buildOrderAgentEmployeeOwnerMap($agentIds);
                }

                // 批量获取自营渠道名称（用于动态展示“自营/渠道名”）
                $selfChannelIds = array_values(array_unique(array_filter(array_map(function ($row) {
                    return intval($row['self_channel_id'] ?? 0);
                }, $orders))));
                $selfChannelNames = [];
                if (!empty($selfChannelIds)) {
                    try {
                        $selfChannelNames = Db::name('self_channel')
                            ->whereIn('id', $selfChannelIds)
                            ->column('name', 'id');
                    } catch (\Throwable $e) {
                        $selfChannelNames = [];
                    }
                }

                // 格式化数据
                // 批量获取产品的转图图片（display_image）
                $productIds = array_filter(array_unique(array_column($orders, 'product_id')));
                $productImages = [];
                $productMeta = [];
                if (!empty($productIds)) {
                    try {
                        $productRows = Db::name('product')
                            ->field('id, js_type, is_four_photo, four_photo_title, product_custom_fields, product_type, product_category, category_id, number')
                            ->whereIn('id', $productIds)
                            ->select()
                            ->toArray();
                        $productImages = \app\common\service\ImageTemplateService::getDisplayImageMapForProducts($productRows);
                        foreach ($productRows as $row) {
                            $productMeta[intval($row['id'] ?? 0)] = [
                                'js_type' => isset($row['js_type']) ? strval($row['js_type']) : '',
                                'is_four_photo' => intval($row['is_four_photo'] ?? 0),
                                'four_photo_title' => trim((string)($row['four_photo_title'] ?? '')),
                                'product_custom_fields' => (string)($row['product_custom_fields'] ?? ''),
                                'number' => trim((string)($row['number'] ?? ''))
                            ];
                        }
                    } catch (\Exception $e) {
                        // 转图查询失败不影响主流程
                    }
                }

                $provinceCache = [];
                foreach ($orders as &$order) {
                    // 渠道名称动态展示：自营渠道始终按 self_channel_id 实时拼接，渠道改名后历史订单可同步显示
                    $order['api_name_raw'] = $order['api_name'];
                    $selfChannelId = intval($order['self_channel_id'] ?? 0);
                    if ($selfChannelId > 0 && isset($selfChannelNames[$selfChannelId]) && trim((string)$selfChannelNames[$selfChannelId]) !== '') {
                        $order['api_name'] = '自营/' . trim((string)$selfChannelNames[$selfChannelId]);
                    }
                    $order['api_name_display'] = $order['api_name'];

                    // 修正历史数据：订单js_type为空时，回退使用商品结算方式
                    $jsTypeRaw = isset($order['js_type']) ? trim((string)$order['js_type']) : '';
                    if (($jsTypeRaw === '' || strtolower($jsTypeRaw) === 'null')
                        && isset($productMeta[$order['product_id']]['js_type'])) {
                        $order['js_type'] = $productMeta[$order['product_id']]['js_type'];
                    }
                    $order['js_type_text'] = (intval(trim((string)$order['js_type'])) === 1) ? '秒返' : '次月返';

                    // 添加转图后的图片（优先显示）
                    $order['display_image'] = isset($productImages[$order['product_id']]) ? $productImages[$order['product_id']] : '';
                    $order['is_four_photo'] = isset($productMeta[$order['product_id']]) ? intval($productMeta[$order['product_id']]['is_four_photo']) : 0;
                    $order['four_photo_title'] = isset($productMeta[$order['product_id']]) && !empty($productMeta[$order['product_id']]['four_photo_title'])
                        ? $productMeta[$order['product_id']]['four_photo_title']
                        : '一证通查';
                    $order['custom_order_fields_display'] = $this->buildCustomOrderFieldsDisplay(
                        $order['custom_order_fields'] ?? '',
                        $productMeta[$order['product_id']]['product_custom_fields'] ?? ''
                    );
                    $this->applyProductionNumberFromCustomFields(
                        $order,
                        $productMeta[$order['product_id']]['product_custom_fields'] ?? ''
                    );
                    $order['product_upstream_number'] = $productMeta[$order['product_id']]['number'] ?? '';
                    // 添加代理商真实姓名和用户名
                    $order['agent_real_name'] = isset($agents[$order['agent_id']]) ? $agents[$order['agent_id']]['real_name'] : '';
                    $order['agent_username'] = isset($agents[$order['agent_id']]) ? $agents[$order['agent_id']]['username'] : '';
                    $order['agent_mobile'] = isset($agents[$order['agent_id']]) ? $agents[$order['agent_id']]['mobile'] : '';
                    $topAgent = $topAgents[(int)($order['agent_id'] ?? 0)] ?? [];
                    $order['top_agent_id'] = (int)($topAgent['id'] ?? 0);
                    $order['top_agent_real_name'] = (string)($topAgent['real_name'] ?? '');
                    $order['top_agent_username'] = (string)($topAgent['username'] ?? '');
                    $order['top_agent_mobile'] = isset($topAgent['mobile']) ? $this->formatAgentMobileForDisplay($topAgent['mobile']) : '';
                    $employeeOwner = $employeeOwnerMap[$order['agent_id']] ?? [];
                    $order['employee_owner_text'] = !empty($employeeOwner['option_label']) ? (string)$employeeOwner['option_label'] : '未归属员工';
                    $order['employee_owner_code'] = (string)($employeeOwner['employee_code'] ?? '');
                    $order['employee_owner_username'] = (string)($employeeOwner['username'] ?? '');
                    $order['employee_owner_nickname'] = (string)($employeeOwner['nickname'] ?? '');
                    
                    // 格式化订单状态
                    $order = OrderStatusService::normalizeOrder($order);
                    $order['pay_time'] = (!empty($order['pay_time']) && $order['pay_time'] > 0) ? date('Y-m-d H:i:s', $order['pay_time']) : '-';

                    // 格式化金额
                    $order['commission_text'] = '¥' . number_format($order['commission'], 2);
                    
                    // 格式化支付金额
                    if ($order['total_price']) {
                        $order['total_price_formatted'] = '¥' . number_format($order['total_price'], 2);
                        // 保留原始数值用于前端判断
                    } else {
                        $order['total_price_formatted'] = '-';
                        $order['total_price'] = 0;
                    }

                    $paymentRecord = $paymentRecordMap[$order['order_no']] ?? null;
                    $order['payment_record_id'] = $paymentRecord ? intval($paymentRecord['id'] ?? 0) : 0;
                    $order['payment_amount'] = $paymentRecord ? floatval($paymentRecord['amount'] ?? 0) : floatval($order['total_price'] ?? 0);
                    $order['payment_refund_amount'] = $paymentRecord ? floatval($paymentRecord['refund_amount'] ?? 0) : 0;
                    $order['payment_channel'] = $paymentRecord ? (string)($paymentRecord['pay_channel'] ?? '') : '';
                    $order['payment_mode'] = $paymentRecord ? (string)($paymentRecord['pay_mode'] ?? '') : '';

                    // 证件照片状态按“是否需要上传 + 是否已上传”双重判断，避免历史脏数据误判
                    $hasUploadedPhotos = intval($order['has_uploaded_photos'] ?? 0) === 1;
                    $normalizedPhotoStatus = $this->normalizePhotoStatus($order['photo_status'], $order['fulfillment_status'], $hasUploadedPhotos);
                    $order['photo_status'] = (string)$normalizedPhotoStatus;
                    $order['photo_status_text'] = $this->getPhotoStatusText($normalizedPhotoStatus, $order['fulfillment_status'], $hasUploadedPhotos);

                    // 解析备注：提供最新一条备注文本供前端直接显示
                    $order['remark_latest'] = '';
                    if (!empty($order['remark'])) {
                        $latestItem = \app\common\helper\OrderRemarkHelper::getLatest($order['remark']);
                        $order['remark_latest'] = $latestItem ? (string)($latestItem['content'] ?? '') : '';
                    }
                    $order['remark_encoded'] = rawurlencode((string)($order['remark'] ?? ''));
                    $rawFlagColor = (string)($order['flag_color'] ?? '');
                    $order['flag_color'] = $this->normalizeOrderFlagColor($rawFlagColor);
                    $order['flag_color_hex'] = $this->getOrderFlagColorHex($rawFlagColor);

                    // 检查是否在黑名单中
                    $order['is_blacklisted'] = $this->isOrderBlacklisted($order, $blacklistLookup);
                    $order['submit_ip_order_count_current'] = intval($order['submit_ip_order_count'] ?? 0);
                    // 列表页不能同步请求第三方 IP 归属地接口，否则单条订单超时会拖慢首屏。
                    // 订单详情仍保留 IP 归属地补全。
                    $this->applyAdminOrderSecurityCheckDisplay($order);
                    if (trim((string)($order['idcard_gender'] ?? '')) === '' || intval($order['idcard_age'] ?? 0) <= 0) {
                        $idcardAnalysis = OrderSecurityService::analyzeIdCard($order['idcard'] ?? '');
                        if (trim((string)($order['idcard_gender'] ?? '')) === '' && !empty($idcardAnalysis['gender'])) {
                            $order['idcard_gender'] = $idcardAnalysis['gender'];
                        }
                        if (intval($order['idcard_age'] ?? 0) <= 0 && intval($idcardAnalysis['age'] ?? 0) > 0) {
                            $order['idcard_age'] = intval($idcardAnalysis['age']);
                        }
                    }
                    $productProvince = $this->extractProvinceCached($order['product_guishudi'] ?? '', $provinceCache);
                    $nativeProvince = $this->extractProvinceCached($order['idcard_native_place'] ?? '', $provinceCache);
                    $ipProvince = $this->extractProvinceCached($order['submit_ip_location'] ?? '', $provinceCache);
                    $order['product_guishudi_display'] = trim((string)($order['product_guishudi'] ?? '')) ?: '-';
                    $order['idcard_native_place_display'] = trim((string)($order['idcard_native_place'] ?? '')) ?: '-';
                    $order['idcard_gender_display'] = trim((string)($order['idcard_gender'] ?? '')) ?: '-';
                    $order['idcard_age_display'] = intval($order['idcard_age'] ?? 0) > 0 ? (intval($order['idcard_age']) . '岁') : '-';
                    $order['idcard_profile_display'] = $this->formatIdcardProfileDisplay($order['idcard_gender'] ?? '', $order['idcard_age'] ?? 0);
                    $order['submit_ip_display'] = trim((string)($order['submit_ip'] ?? '')) ?: '-';
                    $order['submit_ip_location_display'] = trim((string)($order['submit_ip_location'] ?? '')) ?: '-';
                    $order['product_guishudi_tag_status'] = $productProvince !== '' ? 'success' : 'default';
                    $order['idcard_native_place_tag_status'] = ($productProvince !== '' && $nativeProvince !== '' && $nativeProvince === $productProvince) ? 'success' : 'danger';
                    $order['submit_ip_location_tag_status'] = ($productProvince !== '' && $ipProvince !== '' && $ipProvince === $productProvince) ? 'success' : 'danger';
                }

                $result = [
                    'code' => 0,
                    'msg' => '',
                    'count' => $count,
                    'status_counts' => $statusCounts,
                    'data' => $orders,
                    'from_cache' => false,
                    'query_time' => microtime(true) - (isset($_SERVER['REQUEST_TIME_FLOAT']) ? $_SERVER['REQUEST_TIME_FLOAT'] : 0)
                ];
                if (json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) === false) {
                    foreach ($result['data'] as &$row) {
                        $row = $this->cleanUtf8($row);
                    }
                    unset($row);
                }

                // 缓存结果（30秒）
                $this->safeCacheSet($cacheKey, $result, 30);

                return json($result);

            } catch (\Exception $e) {
                return json([
                    'code' => 1,
                    'msg' => '获取订单列表失败：' . $e->getMessage(),
                    'count' => 0,
                    'data' => []
                ]);
            }
        }

        // 获取快递查询启用状态
        $expressEnabled = \app\common\helper\SystemConfig::get('express_enabled', '0');

        return View::fetch('', [
            'express_enabled' => $expressEnabled,
            'order_export_field_defs' => json_encode($this->getAdminExportFieldDefinitions(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'order_export_default_fields' => json_encode($this->getAdminDefaultExportFields(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ]);
    }

    /**
     * 导出订单：兼容旧入口，统一改为创建导出任务，避免一次性大查询和同步下载卡死。
     */
    public function export()
    {
        return $this->createExport();
    }

    /**
     * 订单导出字段配置，供新后台导出弹窗使用。
     */
    public function exportConfig()
    {
        return json([
            'code' => 1,
            'msg' => 'ok',
            'data' => [
                'fields' => $this->getAdminExportFieldDefinitions(),
                'default_fields' => $this->getAdminDefaultExportFields()
            ]
        ]);
    }

    /**
     * 创建订单导出任务，先写入 Excel 表头和任务元数据。
     */
    public function createExport()
    {
        try {
            $this->releaseSessionForLongRequest();

            $isProductionExport = $this->isProductionPageRequest();
            if (!AuthService::checkPermission($isProductionExport ? 'production:export' : 'order:export')) {
                return json(['code' => 403, 'msg' => '没有导出权限']);
            }

            $fieldDefinitions = $this->getAdminExportFieldDefinitions();
            $selectedFields = $this->normalizeAdminExportFields(input('fields/a', []), $fieldDefinitions);
            $exportIds = $this->normalizeAdminOrderExportIds(input('ids', input('ids/a', [])));
            $where = $this->buildOrderSearchWhere(empty($exportIds));
            $exportQuery = Db::table('order')->where($where);
            if (!empty($exportIds)) {
                $exportQuery->whereIn('id', $exportIds);
            }
            $this->ensureCustomOrderFieldsColumn();

            if ($this->countActiveAdminOrderExportJobs() >= 3) {
                return json(['code' => 0, 'msg' => '导出队列已有任务在生成，请稍后再创建']);
            }

            $maxId = intval((clone $exportQuery)->max('id'));
            // 不在创建任务时做全量 count，大范围导出时 count 会长时间占用数据库资源。
            // 后续按 id 游标分批处理，完成条件以本批不足批量或无数据为准。
            $total = !empty($exportIds) && $maxId > 0
                ? intval((clone $exportQuery)->where('id', '<=', $maxId)->count())
                : 0;

            $jobId = date('YmdHis') . '_' . $this->makeAdminOrderExportToken();
            $dateDir = date('Ymd');
            $fileName = ($isProductionExport ? '生产导出_' : '订单导出_') . date('YmdHis') . '.xlsx';
            $exportTarget = $this->getAdminOrderExportFileTarget($dateDir, $jobId);
            $filePath = $exportTarget['absolute_path'];
            $fileUrl = $exportTarget['url'];

            $headers = [];
            foreach ($selectedFields as $field) {
                $headers[] = $fieldDefinitions[$field]['label'];
            }
            $columnWidths = $this->buildAdminOrderExportInitialColumnWidths($selectedFields, $fieldDefinitions);
            $this->createAdminOrderExportWorkbook($filePath, $selectedFields, $headers, $columnWidths);

            $job = [
                'job_id' => $jobId,
                'type' => $isProductionExport ? 'production_export' : 'order_export',
                'source' => $isProductionExport ? 'production' : 'order',
                'status' => $maxId > 0 ? 'processing' : 'done',
                'where' => $where,
                'selected_ids' => $exportIds,
                'fields' => $selectedFields,
                'max_id' => $maxId,
                'last_id' => $maxId + 1,
                'total' => $total,
                'processed' => 0,
                'file_path' => $filePath,
                'file_url' => $fileUrl,
                'file_name' => $fileName,
                'column_widths' => $columnWidths,
                'created_at' => time(),
                'updated_at' => time(),
                'error' => ''
            ];
            $this->saveAdminOrderExportJob($job);

            return json([
                'code' => 1,
                'msg' => $maxId > 0 ? '导出任务已创建' : '没有符合条件的订单，已生成空文件',
                'data' => $this->formatAdminOrderExportJobPayload($job)
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 0, 'msg' => '创建导出任务失败：' . $e->getMessage()]);
        }
    }

    /**
     * 创建订单照片打包任务，按当前筛选条件生成 ZIP。
     */
    public function createPhotoExport()
    {
        try {
            $this->releaseSessionForLongRequest();

            $isProductionPhotoExport = $this->isProductionPageRequest();
            if (!AuthService::checkPermission($isProductionPhotoExport ? 'production:photo_export' : 'order:photo_export')) {
                return json(['code' => 403, 'msg' => '没有批量下载照片权限']);
            }

            if (!class_exists('\ZipArchive')) {
                return json(['code' => 0, 'msg' => '服务器未安装 ZipArchive 扩展，无法生成照片压缩包']);
            }

            $where = $this->buildOrderSearchWhere();
            if ($this->countActiveAdminOrderExportJobs() >= 3) {
                return json(['code' => 0, 'msg' => '导出队列已有任务在生成，请稍后再创建']);
            }

            $maxId = intval(Db::table('order')->where($where)->max('id'));
            $total = $maxId > 0
                ? intval(Db::table('order')->where($where)->where('id', '<=', $maxId)->count())
                : 0;
            $jobId = date('YmdHis') . '_' . $this->makeAdminOrderExportToken();
            $dateDir = date('Ymd');
            $fileName = ($isProductionPhotoExport ? '生产照片_' : '订单照片_') . date('YmdHis') . '.zip';
            $exportTarget = $this->getAdminOrderPhotoExportFileTarget($dateDir, $jobId);

            $job = [
                'job_id' => $jobId,
                'type' => 'photo_zip',
                'source' => $isProductionPhotoExport ? 'production' : 'order',
                'status' => $total > 0 ? 'processing' : 'done',
                'where' => $where,
                'max_id' => $maxId,
                'last_id' => $maxId + 1,
                'total' => $total,
                'processed' => 0,
                'added_orders' => 0,
                'added_files' => 0,
                'skipped_files' => 0,
                'file_path' => $exportTarget['absolute_path'],
                'file_url' => $exportTarget['url'],
                'file_name' => $fileName,
                'base_domain' => rtrim((string)request()->domain(), '/'),
                'created_at' => time(),
                'updated_at' => time(),
                'error' => ''
            ];

            if ($total <= 0) {
                $this->createEmptyPhotoZip($job['file_path'], '没有符合条件的订单');
            }

            $this->saveAdminOrderExportJob($job);

            return json([
                'code' => 1,
                'msg' => $total > 0 ? '照片打包任务已创建' : '没有符合条件的订单，已生成空压缩包',
                'data' => $this->formatAdminOrderExportJobPayload($job)
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 0, 'msg' => '创建照片打包任务失败：' . $e->getMessage()]);
        }
    }

    /**
     * 预览当前筛选条件下可打包的订单照片情况。
     */
    public function photoExportPreview()
    {
        try {
            $this->releaseSessionForLongRequest();

            $isProductionPhotoExport = $this->isProductionPageRequest();
            if (!AuthService::checkPermission($isProductionPhotoExport ? 'production:photo_export' : 'order:photo_export')) {
                return json(['code' => 403, 'msg' => '没有批量下载照片权限', 'count' => 0, 'data' => []]);
            }

            $page = max(1, intval(input('page', 1)));
            $limit = intval(input('limit', 20));
            if ($limit < 5) {
                $limit = 5;
            } elseif ($limit > 100) {
                $limit = 100;
            }
            $where = $this->buildOrderSearchWhere();
            $total = intval(Db::table('order')->where($where)->count());
            $rows = Db::table('order')
                ->field('id, order_no, product_id, customer_name, idcard, id_card_front, id_card_back, id_card_face, id_card_four')
                ->where($where)
                ->order('id desc')
                ->page($page, $limit)
                ->select()
                ->toArray();

            $productIds = [];
            foreach ($rows as $row) {
                $productId = intval($row['product_id'] ?? 0);
                if ($productId > 0) {
                    $productIds[] = $productId;
                }
            }
            $fourPhotoProductMap = [];
            if (!empty($productIds)) {
                $productRows = Db::name('product')
                    ->whereIn('id', array_values(array_unique($productIds)))
                    ->column('is_four_photo', 'id');
                foreach ($productRows as $productId => $isFourPhoto) {
                    $fourPhotoProductMap[intval($productId)] = intval($isFourPhoto) === 1;
                }
            }

            $data = [];
            foreach ($rows as $row) {
                $productId = intval($row['product_id'] ?? 0);
                $requiresFourPhoto = !empty($fourPhotoProductMap[$productId]);
                $data[] = $this->buildOrderPhotoExportPreviewRow($row, $requiresFourPhoto);
            }

            return json([
                'code' => 1,
                'msg' => 'ok',
                'count' => $total,
                'data' => $data
            ]);
        } catch (\Throwable $e) {
            return json(['code' => 0, 'msg' => '获取照片预览失败：' . $e->getMessage(), 'count' => 0, 'data' => []]);
        }
    }

    /**
     * 分批生成订单导出文件，由前端连续调用，避免单个请求长时间占用资源。
     */
    public function processExport()
    {
        $exportLockHandle = null;
        $exportLockAcquired = false;
        try {
            $this->releaseSessionForLongRequest();
            if (function_exists('set_time_limit')) {
                @set_time_limit(60);
            }

            $jobId = trim((string)input('job_id', ''));
            $job = $this->loadAdminOrderExportJob($jobId);
            if (!$job) {
                return json(['code' => 0, 'msg' => '导出任务不存在或已过期']);
            }
            if (!$this->canAccessAdminOrderExportJob($job)) {
                return json(['code' => 403, 'msg' => '没有操作权限']);
            }
            if (($job['status'] ?? '') === 'failed') {
                return json(['code' => 0, 'msg' => $job['error'] ?: '导出任务失败']);
            }
            if (($job['status'] ?? '') === 'cancelled') {
                return json(['code' => 1, 'msg' => '导出任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }
            if (($job['status'] ?? '') === 'done') {
                return json(['code' => 1, 'msg' => '导出文件已生成', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $lockPath = $this->getAdminOrderExportLockPath($jobId);
            $exportLockHandle = $lockPath !== '' ? fopen($lockPath, 'c') : false;
            if (!$exportLockHandle) {
                throw new \RuntimeException('导出任务锁创建失败，请检查 runtime 目录权限');
            }
            if (function_exists('flock')) {
                if (!flock($exportLockHandle, LOCK_EX | LOCK_NB)) {
                    return json(['code' => 1, 'msg' => '导出任务处理中', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
                }
                $exportLockAcquired = true;
            }

            $job = $this->loadAdminOrderExportJob($jobId);
            if (!$job) {
                return json(['code' => 0, 'msg' => '导出任务不存在或已过期']);
            }
            if (($job['status'] ?? '') === 'failed') {
                return json(['code' => 0, 'msg' => $job['error'] ?: '导出任务失败']);
            }
            if (($job['status'] ?? '') === 'cancelled') {
                return json(['code' => 1, 'msg' => '导出任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }
            if (($job['status'] ?? '') === 'done') {
                return json(['code' => 1, 'msg' => '导出文件已生成', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $batchSize = intval(input('batch_size', 50));
            if ($batchSize < 10) {
                $batchSize = 10;
            } elseif ($batchSize > 100) {
                $batchSize = 100;
            }

            if (!is_file($job['file_path'] ?? '')) {
                throw new \RuntimeException('导出文件不存在，请重新创建导出任务');
            }

            $where = is_array($job['where'] ?? null) ? $job['where'] : [];
            $selectedIds = $this->normalizeAdminOrderExportIds($job['selected_ids'] ?? []);
            $maxId = intval($job['max_id'] ?? 0);
            $lastId = intval($job['last_id'] ?? 0);
            $exportQuery = Db::table('order')
                ->field($this->getAdminOrderExportQueryFieldList((array)($job['fields'] ?? [])))
                ->where($where);
            if (!empty($selectedIds)) {
                $exportQuery->whereIn('id', $selectedIds);
            }
            if ($maxId > 0) {
                $exportQuery->where('id', '<=', $maxId);
            }
            if ($lastId > 0) {
                $exportQuery->where('id', '<', $lastId);
            }

            $orders = $exportQuery
                ->order('id desc')
                ->limit($batchSize)
                ->select()
                ->toArray();

            if (empty($orders)) {
                $job['status'] = 'done';
                $job['updated_at'] = time();
                $this->saveAdminOrderExportJob($job);
                return json(['code' => 1, 'msg' => '导出文件已生成', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $fields = (array)($job['fields'] ?? []);
            $context = $this->buildAdminOrderExportContext($orders, $fields);
            $xlsxRows = [];
            $columnWidths = is_array($job['column_widths'] ?? null) ? (array)$job['column_widths'] : [];
            foreach ($orders as $order) {
                $row = $this->buildAdminOrderExportRow(
                    $order,
                    $context['agents'],
                    $context['payment_records'] ?? [],
                    $context['self_channel_names'],
                    $context['product_settle_types'],
                    $context['product_custom_fields_configs'],
                    $context['ip_order_counts'],
                    $fields
                );

                $xlsxRow = [];
                foreach ($fields as $field) {
                    $value = $row[$field] ?? '';
                    $xlsxRow[] = $value;
                    $this->updateAdminOrderExportColumnWidth($columnWidths, (string)$field, $value);
                }
                $xlsxRows[] = $xlsxRow;
            }
            if (!empty($xlsxRows)) {
                $this->appendAdminOrderExportWorkbookRows((string)$job['file_path'], $fields, $xlsxRows, $columnWidths);
            }

            $ids = array();
            foreach ($orders as $order) {
                $orderId = intval(isset($order['id']) ? $order['id'] : 0);
                if ($orderId > 0) {
                    $ids[] = $orderId;
                }
            }
            if (!empty($ids)) {
                $job['last_id'] = min($ids);
            }
            $total = intval($job['total'] ?? 0);
            $processed = intval($job['processed'] ?? 0) + count($orders);
            $job['processed'] = $total > 0 ? min($total, $processed) : $processed;
            $job['column_widths'] = $columnWidths;
            $job['updated_at'] = time();
            if (($total > 0 && $job['processed'] >= $total) || count($orders) < $batchSize) {
                $job['status'] = 'done';
            }
            $latestJob = $this->loadAdminOrderExportJob($jobId);
            if ($latestJob && ($latestJob['status'] ?? '') === 'cancelled') {
                $latestJob['processed'] = $job['processed'];
                $latestJob['last_id'] = $job['last_id'];
                $latestJob['updated_at'] = time();
                $this->saveAdminOrderExportJob($latestJob);
                return json(['code' => 1, 'msg' => '导出任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($latestJob)]);
            }
            $this->saveAdminOrderExportJob($job);

            return json([
                'code' => 1,
                'msg' => $job['status'] === 'done' ? '导出文件已生成' : '导出文件生成中',
                'data' => $this->formatAdminOrderExportJobPayload($job)
            ]);
        } catch (\Throwable $e) {
            $jobId = trim((string)input('job_id', ''));
            if ($jobId !== '') {
                $job = $this->loadAdminOrderExportJob($jobId);
                if ($job) {
                    $job['status'] = 'failed';
                    $job['error'] = $e->getMessage();
                    $job['updated_at'] = time();
                    $this->saveAdminOrderExportJob($job);
                }
            }
            return json(['code' => 0, 'msg' => '生成导出文件失败：' . $e->getMessage()]);
        } finally {
            if (is_resource($exportLockHandle)) {
                if ($exportLockAcquired && function_exists('flock')) {
                    @flock($exportLockHandle, LOCK_UN);
                }
                @fclose($exportLockHandle);
            }
        }
    }

    /**
     * 分批生成订单照片 ZIP。
     */
    public function processPhotoExport()
    {
        $exportLockHandle = null;
        $exportLockAcquired = false;
        $zip = null;

        try {
            $this->releaseSessionForLongRequest();
            if (function_exists('set_time_limit')) {
                @set_time_limit(60);
            }
            if (!class_exists('\ZipArchive')) {
                throw new \RuntimeException('服务器未安装 ZipArchive 扩展');
            }

            $jobId = trim((string)input('job_id', ''));
            $job = $this->loadAdminOrderExportJob($jobId);
            if (!$job) {
                return json(['code' => 0, 'msg' => '照片打包任务不存在或已过期']);
            }
            if (($job['type'] ?? '') !== 'photo_zip') {
                return json(['code' => 0, 'msg' => '任务类型错误']);
            }
            if (($job['status'] ?? '') === 'failed') {
                return json(['code' => 0, 'msg' => $job['error'] ?: '照片打包任务失败']);
            }
            if (($job['status'] ?? '') === 'cancelled') {
                return json(['code' => 1, 'msg' => '照片打包任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }
            if (($job['status'] ?? '') === 'done') {
                return json(['code' => 1, 'msg' => '照片压缩包已生成', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $lockPath = $this->getAdminOrderExportLockPath($jobId);
            $exportLockHandle = $lockPath !== '' ? fopen($lockPath, 'c') : false;
            if (!$exportLockHandle) {
                throw new \RuntimeException('导出任务锁创建失败，请检查 runtime 目录权限');
            }
            if (function_exists('flock')) {
                if (!flock($exportLockHandle, LOCK_EX | LOCK_NB)) {
                    return json(['code' => 1, 'msg' => '照片打包任务处理中', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
                }
                $exportLockAcquired = true;
            }

            $batchSize = intval(input('batch_size', 5));
            if ($batchSize < 1) {
                $batchSize = 1;
            } elseif ($batchSize > 20) {
                $batchSize = 20;
            }

            $filePath = (string)($job['file_path'] ?? '');
            if ($filePath === '') {
                throw new \RuntimeException('照片压缩包路径无效');
            }
            $zip = new \ZipArchive();
            if ($zip->open($filePath, \ZipArchive::CREATE) !== true) {
                throw new \RuntimeException('照片压缩包打开失败');
            }

            $where = is_array($job['where'] ?? null) ? $job['where'] : [];
            $maxId = intval($job['max_id'] ?? 0);
            $lastId = intval($job['last_id'] ?? 0);
            if ($maxId > 0) {
                $where[] = ['id', '<=', $maxId];
            }
            if ($lastId > 0) {
                $where[] = ['id', '<', $lastId];
            }

            $orders = Db::table('order')
                ->field('id, order_no, customer_name, idcard, id_card_front, id_card_back, id_card_face, id_card_four')
                ->where($where)
                ->order('id desc')
                ->limit($batchSize)
                ->select()
                ->toArray();

            if (empty($orders)) {
                $this->finishPhotoZipJob($zip, $job);
                $this->saveAdminOrderExportJob($job);
                $zip = null;
                return json(['code' => 1, 'msg' => '照片压缩包已生成', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $ids = [];
            $batchStartedAt = microtime(true);
            foreach ($orders as $order) {
                if (!empty($ids) && microtime(true) - $batchStartedAt >= 20) {
                    break;
                }
                $orderId = intval($order['id'] ?? 0);
                if ($orderId > 0) {
                    $ids[] = $orderId;
                }
                $result = $this->addOrderPhotosToZip($zip, $order);
                if ($result['files'] > 0) {
                    $job['added_orders'] = intval($job['added_orders'] ?? 0) + 1;
                    $job['added_files'] = intval($job['added_files'] ?? 0) + $result['files'];
                }
                $job['skipped_files'] = intval($job['skipped_files'] ?? 0) + $result['skipped'];
            }

            if (!empty($ids)) {
                $job['last_id'] = min($ids);
            }
            $processedCount = count($ids);
            $job['processed'] = intval($job['processed'] ?? 0) + $processedCount;
            $job['updated_at'] = time();
            if ($processedCount === count($orders) && count($orders) < $batchSize) {
                $this->finishPhotoZipJob($zip, $job);
            } else {
                $zip->close();
            }
            $zip = null;

            $latestJob = $this->loadAdminOrderExportJob($jobId);
            if ($latestJob && ($latestJob['status'] ?? '') === 'cancelled') {
                $latestJob['processed'] = $job['processed'];
                $latestJob['last_id'] = $job['last_id'];
                $latestJob['added_orders'] = $job['added_orders'] ?? 0;
                $latestJob['added_files'] = $job['added_files'] ?? 0;
                $latestJob['skipped_files'] = $job['skipped_files'] ?? 0;
                $latestJob['updated_at'] = time();
                $this->saveAdminOrderExportJob($latestJob);
                return json(['code' => 1, 'msg' => '照片打包任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($latestJob)]);
            }
            $this->saveAdminOrderExportJob($job);

            return json([
                'code' => 1,
                'msg' => $job['status'] === 'done' ? '照片压缩包已生成' : '照片压缩包生成中',
                'data' => $this->formatAdminOrderExportJobPayload($job)
            ]);
        } catch (\Throwable $e) {
            if ($zip instanceof \ZipArchive) {
                @$zip->close();
            }
            $jobId = trim((string)input('job_id', ''));
            if ($jobId !== '') {
                $job = $this->loadAdminOrderExportJob($jobId);
                if ($job) {
                    $job['status'] = 'failed';
                    $job['error'] = $e->getMessage();
                    $job['updated_at'] = time();
                    $this->saveAdminOrderExportJob($job);
                }
            }
            return json(['code' => 0, 'msg' => '生成照片压缩包失败：' . $e->getMessage()]);
        } finally {
            if ($zip instanceof \ZipArchive) {
                @$zip->close();
            }
            if (is_resource($exportLockHandle)) {
                if ($exportLockAcquired && function_exists('flock')) {
                    @flock($exportLockHandle, LOCK_UN);
                }
                @fclose($exportLockHandle);
            }
        }
    }

    /**
     * 下载已经生成完成的订单导出文件。
     */
    public function downloadExport()
    {
        try {
            $jobId = trim((string)input('job_id', ''));
            $job = $this->loadAdminOrderExportJob($jobId);
            if (!$job) {
                return json(['code' => 0, 'msg' => '导出任务不存在或已过期']);
            }
            if (!$this->canAccessAdminOrderExportJob($job)) {
                return json(['code' => 403, 'msg' => '没有操作权限']);
            }
            if (($job['status'] ?? '') !== 'done') {
                return json(['code' => 0, 'msg' => '导出文件还未生成完成']);
            }
            $filePath = (string)($job['file_path'] ?? '');
            if ($filePath === '' || !is_file($filePath)) {
                return json(['code' => 0, 'msg' => '导出文件不存在，请重新生成']);
            }

            $fileName = (string)($job['file_name'] ?? ('订单导出_' . date('YmdHis') . '.xlsx'));
            if (ob_get_length()) {
                ob_end_clean();
            }
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            if ($extension === 'zip') {
                $contentType = 'application/zip';
            } elseif ($extension === 'xlsx') {
                $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } else {
                $contentType = 'text/csv; charset=UTF-8';
            }
            header('Content-Type: ' . $contentType);
            header('Content-Disposition: attachment; filename="' . rawurlencode($fileName) . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
            header('Content-Length: ' . filesize($filePath));
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            readfile($filePath);
            exit;
        } catch (\Throwable $e) {
            return json(['code' => 0, 'msg' => '下载失败：' . $e->getMessage()]);
        }
    }

    /**
     * 订单导出记录列表。
     */
    public function exportRecords()
    {
        try {
            $page = max(1, intval(input('page', 1)));
            $limit = intval(input('limit', 20));
            if ($limit < 5) {
                $limit = 5;
            } elseif ($limit > 100) {
                $limit = 100;
            }
            $source = trim((string)input('source', ''));

            $jobs = $this->listAdminOrderExportJobsSimple($page, $limit, $this->getAllowedAdminOrderExportTypes($source), $source);

            return json([
                'code' => 1,
                'msg' => 'ok',
                'count' => $jobs['count'],
                'data' => $jobs['data']
            ]);
        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '获取导出记录失败：' . $e->getMessage(), 'count' => 0, 'data' => []]);
        }
    }

    public function exportRecordsPing()
    {
        return json(['code' => 1, 'msg' => 'ok', 'time' => date('Y-m-d H:i:s')]);
    }

    public function cancelExport()
    {
        try {
            $this->releaseSessionForLongRequest();

            $jobId = trim((string)input('job_id', ''));
            $job = $this->loadAdminOrderExportJob($jobId);
            if (!$job) {
                return json(['code' => 0, 'msg' => '导出任务不存在或已过期']);
            }
            if (!$this->canAccessAdminOrderExportJob($job)) {
                return json(['code' => 403, 'msg' => '没有操作权限']);
            }

            $status = (string)($job['status'] ?? '');
            if ($status === 'done') {
                return json(['code' => 0, 'msg' => '导出文件已生成，不能取消']);
            }
            if ($status === 'cancelled') {
                return json(['code' => 1, 'msg' => '导出任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
            }

            $job['status'] = 'cancelled';
            $job['updated_at'] = time();
            $job['error'] = '';
            $this->saveAdminOrderExportJob($job);

            return json(['code' => 1, 'msg' => '导出任务已取消', 'data' => $this->formatAdminOrderExportJobPayload($job)]);
        } catch (\Throwable $e) {
            return json(['code' => 0, 'msg' => '取消导出任务失败：' . $e->getMessage()]);
        }
    }

    // 按渠道统计订单数量
    public function channelStats()
    {
        // 获取搜索条件（与index方法保持一致）
        $where = [];
        $order_no = $this->normalizeAdminOrderSearchKeyword(input('order_no', ''), true);
        $api_name = $this->normalizeAdminOrderSearchKeyword(input('api_name', ''));
        $customer_info = $this->normalizeAdminOrderSearchKeyword(input('customer_info', ''), true);
        $production_info = $this->normalizeAdminOrderSearchKeyword(input('production_info', ''), true);
        $product_name = $this->normalizeAdminOrderSearchKeyword(input('product_name', ''));
        $fulfillmentStatus = $this->normalizeAdminOrderSearchKeyword(input('fulfillment_status', ''));
        $activationState = $this->normalizeAdminOrderSearchKeyword(input('activation_state', input('activation_status_filter', '')));
        $settlementStatus = $this->normalizeAdminOrderSearchKeyword(input('settlement_status', ''));
        $refundStatus = $this->normalizeAdminOrderSearchKeyword(input('refund_status', ''));
        $pay_status = $this->normalizeAdminOrderSearchKeyword(input('pay_status', ''));
        $payment_scope = $this->normalizeAdminOrderSearchKeyword(input('payment_scope', ''));
        $agent_info = $this->normalizeAdminOrderSearchKeyword(input('agent_info', ''), true);
        $security_status = $this->normalizeAdminOrderSearchKeyword(input('security_status', ''));
        $start_time = $this->normalizeAdminOrderSearchKeyword(input('start_time', ''));
        $end_time = $this->normalizeAdminOrderSearchKeyword(input('end_time', ''));
        $time_type = $this->normalizeAdminOrderSearchKeyword(input('time_type', 'create'));

        $batch_order_nos = input('order_nos', '');
        $has_explicit_search = $this->hasAdminOrderExplicitSearch(
            $order_no,
            $batch_order_nos,
            $customer_info,
            $production_info,
            $product_name,
            '',
            $fulfillmentStatus,
            $activationState,
            $settlementStatus,
            $refundStatus
        );

        $this->appendAdminOrderNoWhere($where, $order_no, $batch_order_nos);
        $this->appendChannelWhere($where, $api_name);
        // 客户信息支持姓名、手机号和证件号
        if (!empty($customer_info)) {
            $where[] = ['customer_name|phone|idcard', 'like', '%' . $customer_info . '%'];
        }
        // 生产信息支持生产号码、物流公司和物流单号
        if (!empty($production_info)) {
            $where[] = ['production_number|express_company|tracking_number', 'like', '%' . $production_info . '%'];
        }
        // 产品名称筛选
        if (!empty($product_name)) {
            $this->appendProductKeywordWhere($where, $product_name);
        }
        $this->appendNewOrderStatusWhere($where, $fulfillmentStatus, $activationState, $settlementStatus, $refundStatus);
        $this->appendAdminPayStatusWhere($where, $pay_status);
        $this->appendAdminOrderPaymentScopeWhere($where, $payment_scope, $pay_status, $has_explicit_search);
        // 代理信息只支持代理ID
        if (!empty($agent_info)) {
            $where[] = ['agent_id', 'like', '%' . $agent_info . '%'];
        }
        if ($security_status !== '' && $security_status !== null) {
            $where[] = ['security_check_status', '=', $security_status];
        }
        
        // 时间筛选：根据 time_type 决定筛选字段
        $timeFieldMap = [
            'create' => 'create_time',
            'update' => 'update_time',
            'jh' => 'jh_time',
            'js' => 'js_time'
        ];
        $timeField = isset($timeFieldMap[$time_type]) ? $timeFieldMap[$time_type] : 'create_time';
        if (!empty($start_time)) {
            $where[] = [$timeField, '>=', $start_time];
        }
        if (!empty($end_time)) {
            $where[] = [$timeField, '<=', $end_time . ' 23:59:59'];
        }
        $employeeScopeResult = $this->appendCurrentEmployeeOrderScopeWhere($where);
        if ($employeeScopeResult !== null) {
            return json($employeeScopeResult);
        }

        try {
            // 按渠道统计订单数量（自营按 self_channel_id 拆分）
            $stats = Db::table('order')
                ->field('api_name,self_channel_id, COUNT(*) as count')
                ->where($where)
                ->group('api_name,self_channel_id')
                ->order('count', 'desc')
                ->select()
                ->toArray();

            // 获取总数
            $total = Db::table('order')->where($where)->count();

            // 补齐自营渠道名称
            $selfChannelIds = [];
            foreach ($stats as $row) {
                $sid = intval($row['self_channel_id'] ?? 0);
                if ($sid > 0) {
                    $selfChannelIds[] = $sid;
                }
            }
            $selfChannelIds = array_values(array_unique($selfChannelIds));
            $selfChannelNames = [];
            if (!empty($selfChannelIds)) {
                try {
                    $selfChannelNames = Db::name('self_channel')
                        ->whereIn('id', $selfChannelIds)
                        ->column('name', 'id');
                } catch (\Throwable $e) {
                    $selfChannelNames = [];
                }
            }
            
            // 清理非UTF-8字符
            foreach ($stats as &$stat) {
                $stat['api_name_display'] = $this->buildChannelDisplayName(
                    (string)($stat['api_name'] ?? ''),
                    intval($stat['self_channel_id'] ?? 0),
                    $selfChannelNames
                );
                $stat = $this->cleanUtf8($stat);
            }

            return json([
                'code' => 0,
                'msg' => '获取成功',
                'data' => [
                    'stats' => $stats,
                    'total' => $total
                ]
            ]);
        } catch (\Exception $e) {
            return json([
                'code' => 1,
                'msg' => '获取统计失败：' . $e->getMessage(),
                'data' => []
            ]);
        }
    }

    // 订单详情
    public function detail()
    {
        $id = input('id', 0);
        $orderNo = input('order_no', '');

        try {
            $this->ensureCustomOrderFieldsColumn();
            $query = Db::table('order');
            
            if ($id) {
                $query->where('id', $id);
            } elseif ($orderNo) {
                $query->where('order_no', $orderNo);
            } else {
                return json(['code' => 0, 'msg' => '参数错误']);
            }
            
            $order = $query->find();
            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrder($order)) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            $productCustomFieldsConfig = '';
            $productChannelInfo = null;
            if (!empty($order['product_id'])) {
                try {
                    $product = Db::name('product')
                        ->where('id', $order['product_id'])
                        ->field('id,api_name,self_channel_id,number,product_custom_fields')
                        ->find();
                    if ($product) {
                        $productCustomFieldsConfig = (string)($product['product_custom_fields'] ?? '');
                        $productSelfChannelId = intval($product['self_channel_id'] ?? 0);
                        $productSelfChannelNames = [];
                        if ($productSelfChannelId > 0) {
                            $productSelfChannelNames = Db::name('self_channel')->where('id', $productSelfChannelId)->column('name', 'id');
                        }
                        $productApiName = (string)($product['api_name'] ?? '');
                        $productNumber = trim((string)($product['number'] ?? ''));
                        $productChannelInfo = [
                            'api_name' => $productApiName,
                            'self_channel_id' => $productSelfChannelId,
                            'number' => $productNumber,
                            'display' => $this->buildChannelDisplayName($productApiName, $productSelfChannelId, $productSelfChannelNames),
                            'requires_upstream_number' => !$this->isSelfChannelName($productApiName, $productSelfChannelId)
                        ];
                    }
                } catch (\Throwable $e) {
                    $productCustomFieldsConfig = '';
                    $productChannelInfo = null;
                }
            }
            $order['custom_order_fields_display'] = $this->buildCustomOrderFieldsDisplay(
                $order['custom_order_fields'] ?? '',
                $productCustomFieldsConfig
            );
            $this->applyProductionNumberFromCustomFields($order, $productCustomFieldsConfig);
            $order['api_name_raw'] = (string)($order['api_name'] ?? '');
            $selfChannelNames = [];
            $selfChannelId = intval($order['self_channel_id'] ?? 0);
            if ($selfChannelId > 0) {
                try {
                    $selfChannelNames = Db::name('self_channel')->where('id', $selfChannelId)->column('name', 'id');
                } catch (\Throwable $e) {
                    $selfChannelNames = [];
                }
            }
            $order['api_name_display'] = $this->buildChannelDisplayName((string)($order['api_name'] ?? ''), $selfChannelId, $selfChannelNames);
            $order['product_channel_display'] = $productChannelInfo ? $productChannelInfo['display'] : '';
            $order['product_upstream_number'] = $productChannelInfo ? $productChannelInfo['number'] : '';
            $order['product_requires_upstream_number'] = $productChannelInfo ? $productChannelInfo['requires_upstream_number'] : false;
            
            // 修正历史数据：订单js_type为空时，回退使用商品结算方式
            $jsTypeRaw = isset($order['js_type']) ? trim((string)$order['js_type']) : '';
            if (($jsTypeRaw === '' || strtolower($jsTypeRaw) === 'null')
                && !empty($order['product_id'])) {
                $productJsType = Db::name('product')->where('id', $order['product_id'])->value('js_type');
                if ($productJsType !== null && $productJsType !== '') {
                    $order['js_type'] = strval($productJsType);
                }
            }
            $order['js_type_text'] = (intval(trim((string)$order['js_type'])) === 1) ? '秒返' : '次月返';

            // 格式化订单状态
            $order = OrderStatusService::normalizeOrder($order);
            
            // 证件照片状态按“是否需要上传 + 是否已上传”双重判断，避免历史脏数据误判
            $hasUploadedPhotos = !empty($order['id_card_front']) || !empty($order['id_card_back']) || !empty($order['id_card_face']) || !empty($order['id_card_four']);
            $normalizedPhotoStatus = $this->normalizePhotoStatus($order['photo_status'], $order['fulfillment_status'], $hasUploadedPhotos);
            $order['photo_status'] = (string)$normalizedPhotoStatus;
            $order['photo_status_text'] = $this->getPhotoStatusText($normalizedPhotoStatus, $order['fulfillment_status'], $hasUploadedPhotos);

            // 格式化时间
            $order['create_time_text'] = $order['create_time'] ? date('Y-m-d H:i:s', strtotime($order['create_time'])) : '-';
            $order['update_time_text'] = $order['update_time'] ? date('Y-m-d H:i:s', strtotime($order['update_time'])) : '-';
            $order['pay_time'] = (!empty($order['pay_time']) && $order['pay_time'] > 0) ? date('Y-m-d H:i:s', $order['pay_time']) : '-';
            $order['refund_time'] = (!empty($order['refund_time']) && $order['refund_time'] !== '0000-00-00 00:00:00') ? date('Y-m-d H:i:s', strtotime($order['refund_time'])) : '-';
            
            // 处理可能为空的字段
              $order['transaction_id'] = $order['transaction_id'] ?: '-';
              $order['refund_reason'] = $order['refund_reason'] ?: '-';
              $order['refund_no'] = $order['refund_no'] ?: '-';

              $currentIpCount = 0;
              if (!empty($order['submit_ip'])) {
                  try {
                      $currentIpCount = intval(Db::table('order')->where('submit_ip', $order['submit_ip'])->count());
                  } catch (\Throwable $e) {
                      $currentIpCount = intval($order['submit_ip_order_count'] ?? 0);
                  }
              }
              $order['submit_ip_order_count_current'] = $currentIpCount;
              IdcardService::refreshOrderIpLocationIfGeneric($order);
              $this->applyAdminOrderSecurityCheckDisplay($order);
              $idcardAnalysis = OrderSecurityService::analyzeIdCard($order['idcard'] ?? '');
              if (trim((string)($order['idcard_gender'] ?? '')) === '' && !empty($idcardAnalysis['gender'])) {
                  $order['idcard_gender'] = $idcardAnalysis['gender'];
              }
              if (intval($order['idcard_age'] ?? 0) <= 0 && intval($idcardAnalysis['age'] ?? 0) > 0) {
                  $order['idcard_age'] = intval($idcardAnalysis['age']);
              }
              $productProvince = OrderSecurityService::extractProvince($order['product_guishudi'] ?? '');
              $nativeProvince = OrderSecurityService::extractProvince($order['idcard_native_place'] ?? '');
              $ipProvince = OrderSecurityService::extractProvince($order['submit_ip_location'] ?? '');
              $order['product_guishudi_display'] = trim((string)($order['product_guishudi'] ?? '')) ?: '-';
              $order['idcard_native_place_display'] = trim((string)($order['idcard_native_place'] ?? '')) ?: '-';
              $order['idcard_gender_display'] = trim((string)($order['idcard_gender'] ?? '')) ?: '-';
              $order['idcard_age_display'] = intval($order['idcard_age'] ?? 0) > 0 ? (intval($order['idcard_age']) . '岁') : '-';
              $order['idcard_profile_display'] = $this->formatIdcardProfileDisplay($order['idcard_gender'] ?? '', $order['idcard_age'] ?? 0);
              $order['submit_ip_display'] = trim((string)($order['submit_ip'] ?? '')) ?: '-';
              $order['submit_ip_location_display'] = trim((string)($order['submit_ip_location'] ?? '')) ?: '-';
              $order['product_guishudi_tag_status'] = $productProvince !== '' ? 'success' : 'default';
              $order['idcard_native_place_tag_status'] = ($productProvince !== '' && $nativeProvince !== '' && $nativeProvince === $productProvince) ? 'success' : 'danger';
              $order['submit_ip_location_tag_status'] = ($productProvince !== '' && $ipProvince !== '' && $ipProvince === $productProvince) ? 'success' : 'danger';

              // 检查是否在黑名单中
              $order['is_blacklisted'] = BlacklistService::isInBlacklist($order['phone'], $order['idcard']);
              $order['commission_text'] = '¥' . number_format((float)($order['commission'] ?? 0), 2);
              $paymentRecord = null;
              if (!empty($order['order_no'])) {
                  try {
                      $paymentRecord = Db::name('payment_records')
                          ->field('id, amount, pay_channel, pay_mode, pay_status, transaction_id, refund_amount')
                          ->where('order_no', $order['order_no'])
                          ->whereIn('pay_status', [1, 2, 3])
                          ->order('id desc')
                          ->find();
                  } catch (\Throwable $e) {
                      $paymentRecord = null;
                  }
              }
              $order['payment_record_id'] = $paymentRecord ? intval($paymentRecord['id'] ?? 0) : 0;
              $order['payment_amount'] = $paymentRecord ? floatval($paymentRecord['amount'] ?? 0) : floatval($order['total_price'] ?? 0);
              $order['payment_refund_amount'] = $paymentRecord ? floatval($paymentRecord['refund_amount'] ?? 0) : 0;
              $order['payment_channel'] = $paymentRecord ? (string)($paymentRecord['pay_channel'] ?? '') : '';
              $order['payment_mode'] = $paymentRecord ? (string)($paymentRecord['pay_mode'] ?? '') : '';
              $order['remark_latest'] = '';
              if (!empty($order['remark'])) {
                  $latestItem = \app\common\helper\OrderRemarkHelper::getLatest($order['remark']);
                  $order['remark_latest'] = $latestItem ? (string)($latestItem['content'] ?? '') : '';
              }
            
            // 清理非UTF-8字符
            $order = $this->cleanUtf8($order);

            return json(['code' => 1, 'msg' => '获取成功', 'data' => $order]);

        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '获取订单详情失败：' . $e->getMessage()]);
        }
    }

    protected function ensureCustomOrderFieldsColumn(): bool
    {
        if (self::$customOrderFieldsColumnChecked !== null) {
            return self::$customOrderFieldsColumnChecked;
        }

        try {
            $checked = count(Db::query("SHOW COLUMNS FROM `order` LIKE 'custom_order_fields'")) > 0;
            if (!$checked) {
                Db::execute("ALTER TABLE `order` ADD COLUMN `custom_order_fields` LONGTEXT NULL COMMENT '下单自定义字段JSON' AFTER `address`");
                $checked = count(Db::query("SHOW COLUMNS FROM `order` LIKE 'custom_order_fields'")) > 0;
            }
            self::$customOrderFieldsColumnChecked = $checked;
        } catch (\Throwable $e) {
            self::$customOrderFieldsColumnChecked = false;
        }

        return self::$customOrderFieldsColumnChecked;
    }

    protected function buildCustomOrderFieldsDisplay($storedValue, $productConfigRaw): array
    {
        $stored = json_decode((string)$storedValue, true);
        if (!is_array($stored) || empty($stored)) {
            return [];
        }

        $configMap = [];
        $configList = json_decode((string)$productConfigRaw, true);
        if (is_array($configList)) {
            foreach ($configList as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = trim((string)($item['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $configMap[$name] = trim((string)($item['label'] ?? '')) ?: $name;
            }
        }

        $result = [];
        foreach ($stored as $key => $value) {
            $fieldKey = trim((string)$key);
            if ($fieldKey === '') {
                continue;
            }

            if (is_array($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $itemText = trim((string)$item);
                    if ($itemText !== '') {
                        $parts[] = $itemText;
                    }
                }
                $value = implode(' / ', $parts);
            } else {
                $value = trim((string)$value);
            }

            if ($value === '') {
                continue;
            }

            $result[] = [
                'name' => $fieldKey,
                'label' => $configMap[$fieldKey] ?? $fieldKey,
                'value' => $value
            ];
        }

        return $result;
    }

    private function applyProductionNumberFromCustomFields(array &$order, string $productCustomFieldsConfig = ''): void
    {
        if (trim((string)($order['production_number'] ?? '')) !== '') {
            return;
        }

        $value = OrderSubmitLimitService::extractProductionNumberFromCustomFields(
            ['product_custom_fields' => $productCustomFieldsConfig],
            $order['custom_order_fields'] ?? ''
        );
        if ($value !== '') {
            $order['production_number'] = $value;
        }
    }

    private function normalizeAdminOrderSearchKeyword($value, bool $removeAllWhitespace = false): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }

        if ($removeAllWhitespace) {
            return preg_replace('/\s+/u', '', $value) ?? '';
        }

        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    private function parseAdminOrderNoList($value): array
    {
        $text = trim((string)$value);
        if ($text === '') {
            return [];
        }

        $items = preg_split('/[\s,，;；]+/u', $text);
        $result = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $result[$item] = $item;
            }
        }

        return array_values($result);
    }

    private function appendAdminOrderNoWhere(array &$where, string $orderNo, $batchOrderNos = ''): void
    {
        $orderNos = $this->parseAdminOrderNoList($batchOrderNos);
        if (empty($orderNos)) {
            $orderNos = $this->parseAdminOrderNoList($orderNo);
        }

        if (count($orderNos) > 1) {
            $where[] = ['order_no|up_order_no|partner_order_no', 'in', $orderNos];
            return;
        }

        if ($orderNo !== '') {
            $where[] = ['order_no|up_order_no|partner_order_no', 'like', '%' . $orderNo . '%'];
        }
    }

    private function buildOrderSearchWhere(bool $defaultToCurrentMonth = false): array
    {
        $where = [];
        $orderNo = $this->normalizeAdminOrderSearchKeyword(input('order_no', ''), true);
        $partnerOrderNo = $this->normalizeAdminOrderSearchKeyword(input('partner_order_no', ''), true);
        $apiName = $this->normalizeAdminOrderSearchKeyword(input('api_name', ''));
        $customerInfo = $this->normalizeAdminOrderSearchKeyword(input('customer_info', ''), true);
        $productionInfo = $this->normalizeAdminOrderSearchKeyword(input('production_info', ''), true);
        $productName = $this->normalizeAdminOrderSearchKeyword(input('product_name', ''));
        $productCode = $this->normalizeAdminOrderSearchKeyword(input('product_code', ''));
        $fulfillmentStatus = $this->normalizeAdminOrderSearchKeyword(input('fulfillment_status', ''));
        $activationState = $this->normalizeAdminOrderSearchKeyword(input('activation_state', input('activation_status_filter', '')));
        $settlementStatus = $this->normalizeAdminOrderSearchKeyword(input('settlement_status', ''));
        $refundStatus = $this->normalizeAdminOrderSearchKeyword(input('refund_status', ''));
        $payStatus = $this->normalizeAdminOrderSearchKeyword(input('pay_status', ''));
        $paymentScope = $this->normalizeAdminOrderSearchKeyword(input('payment_scope', ''));
        $strictPaymentScope = intval(input('strict_payment_scope', 0)) === 1;
        $shippingStatus = $this->normalizeAdminOrderSearchKeyword(input('shipping_status', ''));
        $activationStatus = $this->normalizeAdminOrderSearchKeyword(input('activation_status', ''));
        $agentInfo = $this->normalizeAdminOrderSearchKeyword(input('agent_info', ''), true);
        $cardType = $this->normalizeAdminOrderSearchKeyword(input('card_type', ''));
        $securityStatus = $this->normalizeAdminOrderSearchKeyword(input('security_status', ''));
        $startTime = $this->normalizeAdminOrderSearchKeyword(input('start_time', ''));
        $endTime = $this->normalizeAdminOrderSearchKeyword(input('end_time', ''));
        $timeType = $this->normalizeAdminOrderSearchKeyword(input('time_type', 'create'));
        $allowAllTime = intval(input('allow_all_time', 0)) === 1;

        $batchOrderNos = input('order_nos', '');
        $hasExplicitSearch = $this->hasAdminOrderExplicitSearch(
            $orderNo,
            $batchOrderNos,
            $customerInfo,
            $productionInfo,
            $productName,
            $partnerOrderNo,
            $fulfillmentStatus,
            $activationState,
            $settlementStatus,
            $refundStatus
        );

        $this->appendAdminOrderNoWhere($where, $orderNo, $batchOrderNos);
        if ($partnerOrderNo !== '') {
            $where[] = ['partner_order_no', 'like', '%' . $partnerOrderNo . '%'];
        }

        $this->appendChannelWhere($where, (string)$apiName);

        if ($customerInfo !== '') {
            $where[] = ['customer_name|phone|idcard', 'like', '%' . $customerInfo . '%'];
        }

        if ($productionInfo !== '') {
            $where[] = ['production_number|express_company|tracking_number', 'like', '%' . $productionInfo . '%'];
        }

        if ($productName !== '') {
            $this->appendProductKeywordWhere($where, $productName);
        }
        $this->appendProductCodeWhere($where, $productCode);

        $this->appendNewOrderStatusWhere($where, $fulfillmentStatus, $activationState, $settlementStatus, $refundStatus);
        $this->appendProductionStatusWhere($where, $shippingStatus, $activationStatus);

        $this->appendAdminPayStatusWhere($where, $payStatus);
        $this->appendAdminOrderPaymentScopeWhere($where, $paymentScope, $payStatus, $hasExplicitSearch, $strictPaymentScope);

        $this->appendAgentInfoWhere($where, $agentInfo);

        if ($cardType !== '' && $cardType !== null) {
            $where[] = ['card_type', '=', $cardType];
        }

        if ($securityStatus !== '' && $securityStatus !== null) {
            $where[] = ['security_check_status', '=', $securityStatus];
        }

        $timeFieldMap = [
            'create' => 'create_time',
            'update' => 'update_time',
            'jh' => 'jh_time',
            'js' => 'js_time'
        ];
        $timeField = $timeFieldMap[$timeType] ?? 'create_time';
        if ($defaultToCurrentMonth && !$hasExplicitSearch && $startTime === '' && $endTime === '' && !$allowAllTime) {
            $startTime = date('Y-m-01');
            $endTime = date('Y-m-t');
            $timeType = 'create';
            $timeField = 'create_time';
        }

        if ($startTime !== '') {
            $where[] = [$timeField, '>=', $startTime];
        }
        if ($endTime !== '') {
            $where[] = [$timeField, '<=', $endTime . ' 23:59:59'];
        }
        $this->appendCurrentEmployeeOrderScopeWhere($where);

        return $where;
    }

    private function getAdminOrderBaseFieldList(): string
    {
        return 'id, order_no, up_order_no, partner_order_no, api_name, self_channel_id, shop_code, product_id, product_name, product_image, fulfillment_status, activation_status, settlement_status, refund_status, express_company, tracking_number, customer_name, phone, idcard, province, city, district, address, custom_order_fields, remark, agent_id, photo_status, commission, js_type, recharge_status, recharge_amount, production_number, iccid, jh_time, js_time, create_time, update_time, flag_color, card_type, card_price, total_price, pay_time, pay_status, transaction_id, refund_time, refund_reason, refund_no, id_card_front, id_card_back, id_card_face, id_card_four, submit_ip, submit_ip_location, submit_ip_order_count, idcard_native_place, idcard_gender, idcard_age, product_guishudi, security_check_status, puk, name_count, phone_count, id_card_count';
    }

    private function getAdminOrderListFieldList(): string
    {
        return "id, order_no, up_order_no, partner_order_no, api_name, self_channel_id, shop_code, product_id, product_name, product_image, fulfillment_status, activation_status, settlement_status, refund_status, express_company, tracking_number, customer_name, phone, idcard, province, city, district, address, custom_order_fields, remark, agent_id, photo_status, commission, js_type, recharge_status, recharge_amount, production_number, iccid, jh_time, js_time, create_time, update_time, flag_color, card_type, total_price, pay_time, pay_status, submit_ip, submit_ip_location, submit_ip_order_count, idcard_native_place, idcard_gender, idcard_age, product_guishudi, security_check_status, puk, name_count, phone_count, id_card_count, IF((COALESCE(id_card_front, '') <> '' OR COALESCE(id_card_back, '') <> '' OR COALESCE(id_card_face, '') <> '' OR COALESCE(id_card_four, '') <> ''), 1, 0) AS has_uploaded_photos";
    }

    private function getAdminOrderExportQueryFieldList(array $selectedFields): string
    {
        $fieldMap = [
            'order_no' => ['order_no'],
            'customer_name' => ['customer_name'],
            'phone' => ['phone'],
            'idcard' => ['idcard'],
            'full_address' => ['province', 'city', 'district', 'address'],
            'create_time' => ['create_time'],
            'up_order_no' => ['up_order_no'],
            'partner_order_no' => ['partner_order_no'],
            'api_name_display' => ['api_name', 'self_channel_id'],
            'shop_code' => ['shop_code'],
            'product_id' => ['product_id'],
            'product_name' => ['product_name'],
            'order_status_text' => ['fulfillment_status', 'activation_status', 'settlement_status', 'refund_status'],
            'agent_id' => ['agent_id'],
            'agent_real_name' => ['agent_id'],
            'agent_username' => ['agent_id'],
            'agent_mobile' => ['agent_id'],
            'photo_status_text' => ['photo_status', 'fulfillment_status', 'id_card_front', 'id_card_back', 'id_card_face', 'id_card_four'],
            'js_type_text' => ['js_type', 'product_id'],
            'commission' => ['commission'],
            'recharge_status_text' => ['recharge_status'],
            'recharge_amount' => ['recharge_amount'],
            'express_company' => ['express_company'],
            'tracking_number' => ['tracking_number'],
            'production_number' => ['production_number', 'custom_order_fields', 'product_id'],
            'iccid' => ['iccid'],
            'puk' => ['puk'],
            'jh_time' => ['jh_time'],
            'js_time' => ['js_time'],
            'update_time' => ['update_time'],
            'card_type_text' => ['card_type'],
            'card_price' => ['card_price'],
            'total_price' => ['total_price'],
            'payment_refund_amount' => ['order_no'],
            'pay_status_text' => ['card_type', 'pay_status'],
            'pay_time' => ['pay_time'],
            'transaction_id' => ['transaction_id'],
            'refund_time' => ['refund_time'],
            'refund_reason' => ['refund_reason'],
            'refund_no' => ['refund_no'],
            'id_card_front' => ['id_card_front'],
            'id_card_back' => ['id_card_back'],
            'id_card_face' => ['id_card_face'],
            'id_card_four' => ['id_card_four'],
            'submit_ip' => ['submit_ip'],
            'submit_ip_location' => ['submit_ip_location'],
            'submit_ip_order_count' => ['submit_ip', 'submit_ip_order_count'],
            'idcard_native_place' => ['idcard_native_place'],
            'idcard_gender' => ['idcard_gender'],
            'idcard_age' => ['idcard_age'],
            'product_guishudi' => ['product_guishudi'],
            'security_check_text' => ['product_guishudi', 'idcard_native_place', 'submit_ip_location'],
            'flag_color_text' => ['flag_color'],
            'remark_all' => ['remark'],
            'remark_latest' => ['remark'],
            'custom_order_fields_text' => ['custom_order_fields', 'product_id']
        ];

        $fields = ['id'];
        foreach ($selectedFields as $field) {
            $field = (string)$field;
            if (empty($fieldMap[$field])) {
                continue;
            }
            foreach ($fieldMap[$field] as $column) {
                $fields[] = $column;
            }
        }

        $fields = array_values(array_unique($fields));
        return implode(', ', $fields);
    }

    private function applyAdminOrderSecurityCheckDisplay(array &$order): array
    {
        $policyContext = [
            'product_id' => intval($order['product_id'] ?? 0),
            'channel_id' => intval($order['self_channel_id'] ?? 0)
        ];

        if (!FeaturePolicyService::isEnabled('order_security_check', $policyContext, true)) {
            $order['security_check_status'] = 'disabled';
            $order['security_check_text'] = '未开启';
            return [
                'status' => 'disabled',
                'text' => '未开启'
            ];
        }

        $nativePlace = trim((string)($order['idcard_native_place'] ?? ''));
        if ($nativePlace === '' && trim((string)($order['idcard'] ?? '')) !== '') {
            $idcardAnalysis = OrderSecurityService::analyzeIdCard($order['idcard'] ?? '');
            $nativePlace = trim((string)($idcardAnalysis['native_place'] ?? ''));
            if ($nativePlace !== '') {
                $order['idcard_native_place'] = $nativePlace;
            }
            if (trim((string)($order['idcard_gender'] ?? '')) === '' && !empty($idcardAnalysis['gender'])) {
                $order['idcard_gender'] = $idcardAnalysis['gender'];
            }
            if (intval($order['idcard_age'] ?? 0) <= 0 && intval($idcardAnalysis['age'] ?? 0) > 0) {
                $order['idcard_age'] = intval($idcardAnalysis['age']);
            }
        }

        $security = OrderSecurityService::evaluateOrderSecurity(
            $order['product_guishudi'] ?? '',
            $nativePlace,
            $order['submit_ip_location'] ?? ''
        );

        $order['security_check_status'] = $security['status'];
        $order['security_check_text'] = $security['text'];
        return $security;
    }

    private function getAdminExportFieldDefinitions(): array
    {
        return [
            'order_no' => ['label' => '订单号', 'default' => true],
            'customer_name' => ['label' => '姓名', 'default' => true],
            'phone' => ['label' => '联系方式', 'default' => true],
            'idcard' => ['label' => '证件号', 'default' => true],
            'full_address' => ['label' => '收货地址', 'default' => true],
            'create_time' => ['label' => '订单创建时间', 'default' => true],
            'up_order_no' => ['label' => '上游订单号', 'default' => false],
            'partner_order_no' => ['label' => '渠道单号', 'default' => false],
            'api_name_display' => ['label' => '渠道名称', 'default' => false],
            'shop_code' => ['label' => '店铺编码', 'default' => false],
            'product_id' => ['label' => '产品ID', 'default' => false],
            'product_name' => ['label' => '产品名称', 'default' => false],
            'order_status_text' => ['label' => '订单状态', 'default' => false],
            'agent_id' => ['label' => '代理ID', 'default' => false],
            'agent_real_name' => ['label' => '代理姓名', 'default' => false],
            'agent_username' => ['label' => '代理账号', 'default' => false],
            'agent_mobile' => ['label' => '代理手机号', 'default' => false],
            'photo_status_text' => ['label' => '照片状态', 'default' => false],
            'js_type_text' => ['label' => '结算方式', 'default' => false],
            'commission' => ['label' => '佣金', 'default' => false],
            'recharge_status_text' => ['label' => '充值状态', 'default' => false],
            'recharge_amount' => ['label' => '充值金额', 'default' => false],
            'express_company' => ['label' => '快递公司', 'default' => false],
            'tracking_number' => ['label' => '物流单号', 'default' => false],
            'production_number' => ['label' => '生产号码', 'default' => false],
            'iccid' => ['label' => 'ICCID', 'default' => false],
            'puk' => ['label' => 'PUK', 'default' => false],
            'jh_time' => ['label' => '激活时间', 'default' => false],
            'js_time' => ['label' => '结算时间', 'default' => false],
            'update_time' => ['label' => '更新时间', 'default' => false],
            'card_type_text' => ['label' => '卡类型', 'default' => false],
            'card_price' => ['label' => '卡费', 'default' => false],
            'total_price' => ['label' => '订单金额', 'default' => false],
            'payment_refund_amount' => ['label' => '退款金额', 'default' => false],
            'pay_status_text' => ['label' => '支付状态', 'default' => false],
            'pay_time' => ['label' => '支付时间', 'default' => false],
            'transaction_id' => ['label' => '支付流水号', 'default' => false],
            'refund_time' => ['label' => '退款时间', 'default' => false],
            'refund_reason' => ['label' => '退款原因', 'default' => false],
            'refund_no' => ['label' => '退款单号', 'default' => false],
            'id_card_front' => ['label' => '身份证正面', 'default' => false],
            'id_card_back' => ['label' => '身份证反面', 'default' => false],
            'id_card_face' => ['label' => '人像照', 'default' => false],
            'id_card_four' => ['label' => '四证照片', 'default' => false],
            'submit_ip' => ['label' => '提交IP', 'default' => false],
            'submit_ip_location' => ['label' => 'IP归属地', 'default' => false],
            'submit_ip_order_count' => ['label' => 'IP下单数', 'default' => false],
            'idcard_native_place' => ['label' => '身份证归属地', 'default' => false],
            'idcard_gender' => ['label' => '性别', 'default' => false],
            'idcard_age' => ['label' => '年龄', 'default' => false],
            'product_guishudi' => ['label' => '产品归属地', 'default' => false],
            'security_check_text' => ['label' => '安全校验', 'default' => false],
            'flag_color_text' => ['label' => '标旗', 'default' => false],
            'remark_all' => ['label' => '所有备注', 'default' => false],
            'remark_latest' => ['label' => '最新备注', 'default' => false],
            'custom_order_fields_text' => ['label' => '自定义字段', 'default' => false]
        ];
    }

    private function getAdminDefaultExportFields(): array
    {
        return [
            'product_name',
            'order_no',
            'agent_id',
            'agent_mobile',
            'commission',
            'total_price',
            'pay_status_text',
            'payment_refund_amount',
            'customer_name',
            'phone',
            'idcard',
            'full_address',
            'order_status_text',
            'id_card_front',
            'id_card_back',
            'id_card_face',
            'id_card_four',
            'recharge_status_text',
            'recharge_amount',
            'create_time',
            'remark_all',
            'production_number',
            'express_company',
            'tracking_number',
            'iccid',
            'puk'
        ];
    }

    private function normalizeAdminExportFields(array $requestedFields, array $fieldDefinitions): array
    {
        if (empty($requestedFields)) {
            $requestedFields = $this->getAdminDefaultExportFields();
        }

        $requestedLookup = [];
        foreach ($requestedFields as $field) {
            $field = trim((string)$field);
            if ($field !== '') {
                $requestedLookup[$field] = true;
            }
        }

        $selectedFields = [];
        foreach ($fieldDefinitions as $field => $meta) {
            if (isset($requestedLookup[$field])) {
                $selectedFields[] = $field;
            }
        }

        return !empty($selectedFields) ? $selectedFields : $this->getAdminDefaultExportFields();
    }

    private function normalizeAdminOrderExportIds($ids): array
    {
        if (is_array($ids)) {
            $parts = $ids;
        } else {
            $ids = trim((string)$ids);
            if ($ids === '') {
                return [];
            }
            $parts = preg_split('/[,\s;；，]+/u', $ids);
        }

        $result = [];
        foreach ($parts as $id) {
            $value = intval($id);
            if ($value > 0) {
                $result[$value] = $value;
            }
        }
        return array_values($result);
    }

    private function buildAdminOrderExportContext(array $orders, array $selectedFields = []): array
    {
        $agentIds = [];
        $selfChannelIds = [];
        $productIds = [];
        $needsAgentInfo = in_array('agent_real_name', $selectedFields, true)
            || in_array('agent_username', $selectedFields, true)
            || in_array('agent_mobile', $selectedFields, true);
        $needsSelfChannelName = in_array('api_name_display', $selectedFields, true);
        $needsCustomOrderFields = in_array('custom_order_fields_text', $selectedFields, true) || in_array('production_number', $selectedFields, true);
        $needsProductSettleType = in_array('js_type_text', $selectedFields, true);
        $needsPaymentRecord = in_array('payment_refund_amount', $selectedFields, true);
        $orderNos = [];
        foreach ($orders as $order) {
            if ($needsAgentInfo) {
                $agentId = intval($order['agent_id'] ?? 0);
                if ($agentId > 0) {
                    $agentIds[] = $agentId;
                }
            }

            if ($needsSelfChannelName) {
                $selfChannelId = intval($order['self_channel_id'] ?? 0);
                if ($selfChannelId > 0) {
                    $selfChannelIds[] = $selfChannelId;
                }
            }

            $productId = intval($order['product_id'] ?? 0);
            if ($productId > 0) {
                if ($needsCustomOrderFields || $needsProductSettleType) {
                    $productIds[] = $productId;
                }
            }

            if ($needsPaymentRecord) {
                $orderNo = trim((string)($order['order_no'] ?? ''));
                if ($orderNo !== '') {
                    $orderNos[] = $orderNo;
                }
            }
        }

        $agents = [];
        if (!empty($agentIds)) {
            $agentRows = Db::table('agents')
                ->field('id, real_name, username, mobile')
                ->whereIn('id', array_values(array_unique($agentIds)))
                ->select()
                ->toArray();
            foreach ($agentRows as $agent) {
                $agents[intval($agent['id'])] = [
                    'real_name' => trim((string)($agent['real_name'] ?? '')),
                    'username' => trim((string)($agent['username'] ?? '')),
                    'mobile' => trim((string)($agent['mobile'] ?? ''))
                ];
            }
        }

        $paymentRecords = [];
        if ($needsPaymentRecord && !empty($orderNos)) {
            $rows = Db::name('payment_records')
                ->field('order_no, refund_amount')
                ->whereIn('order_no', array_values(array_unique($orderNos)))
                ->whereIn('pay_status', [1, 2, 3])
                ->order('id desc')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $orderNo = trim((string)($row['order_no'] ?? ''));
                if ($orderNo !== '' && !isset($paymentRecords[$orderNo])) {
                    $paymentRecords[$orderNo] = $row;
                }
            }
        }

        $selfChannelNames = [];
        if (!empty($selfChannelIds)) {
            try {
                $selfChannelNames = Db::name('self_channel')
                    ->whereIn('id', array_values(array_unique($selfChannelIds)))
                    ->column('name', 'id');
            } catch (\Throwable $e) {
                $selfChannelNames = [];
            }
        }

        $productSettleTypes = [];
        $productCustomFieldsConfigs = [];
        if (!empty($productIds)) {
            $productRows = Db::name('product')
                ->field('id, js_type, product_custom_fields')
                ->whereIn('id', array_values(array_unique($productIds)))
                ->select()
                ->toArray();
            foreach ($productRows as $productRow) {
                $productId = intval($productRow['id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }
                if ($needsProductSettleType) {
                    $productSettleTypes[$productId] = isset($productRow['js_type']) ? trim((string)$productRow['js_type']) : '';
                }
                if ($needsCustomOrderFields) {
                    $productCustomFieldsConfigs[$productId] = (string)($productRow['product_custom_fields'] ?? '');
                }
            }
        }

        return [
            'agents' => $agents,
            'payment_records' => $paymentRecords,
            'self_channel_names' => $selfChannelNames,
            'product_settle_types' => $productSettleTypes,
            'product_custom_fields_configs' => $productCustomFieldsConfigs,
            'ip_order_counts' => []
        ];
    }

    private function releaseSessionForLongRequest(): void
    {
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
    }

    private function makeAdminOrderExportToken(): string
    {
        try {
            return bin2hex(random_bytes(4));
        } catch (\Throwable $e) {
            return substr(md5(uniqid('', true)), 0, 8);
        }
    }

    private function getAdminOrderExportJobDir(): string
    {
        $dir = app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'order_export_jobs' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('导出任务目录创建失败，请检查 runtime 目录权限');
            }
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException('导出任务目录不可写，请检查 runtime 目录权限');
        }
        return $dir;
    }

    private function getAdminOrderExportFileTarget(string $dateDir, string $jobId): array
    {
        $dateDir = preg_replace('/[^0-9]/', '', $dateDir);
        $jobId = preg_replace('/[^a-zA-Z0-9_]/', '', $jobId);
        return UploadPathService::buildPublicTarget('order_export', $dateDir . '/' . $jobId . '.xlsx');
    }

    private function getAdminOrderPhotoExportFileTarget(string $dateDir, string $jobId): array
    {
        $dateDir = preg_replace('/[^0-9]/', '', $dateDir);
        $jobId = preg_replace('/[^a-zA-Z0-9_]/', '', $jobId);
        return UploadPathService::buildPublicTarget('order_export', $dateDir . '/' . $jobId . '.zip');
    }

    private function createEmptyPhotoZip(string $filePath, string $message): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('照片压缩包创建失败');
        }
        $zip->addFromString('说明.txt', $message);
        $zip->close();
    }

    private function finishPhotoZipJob(\ZipArchive $zip, array &$job): void
    {
        if (intval($job['added_files'] ?? 0) <= 0) {
            $zip->addFromString('说明.txt', '没有可打包的订单照片');
        }
        $zip->close();
        $job['status'] = 'done';
        $job['updated_at'] = time();
    }

    private function addOrderPhotosToZip(\ZipArchive $zip, array $order): array
    {
        $folder = $this->buildOrderPhotoZipFolderName($order);
        $photoFields = [
            'id_card_front' => '身份证正面',
            'id_card_back' => '身份证背面',
            'id_card_face' => '人像照',
            'id_card_four' => '第四证'
        ];
        $files = 0;
        $skipped = 0;

        foreach ($photoFields as $field => $label) {
            $url = trim((string)($order[$field] ?? ''));
            if ($url === '') {
                continue;
            }
            $downloaded = $this->downloadOrderPhotoContent($url);
            if (empty($downloaded['content'])) {
                $skipped++;
                continue;
            }

            $extension = (string)($downloaded['extension'] ?? '');
            if ($extension === '') {
                $extension = 'jpg';
            }
            $zipName = $folder . '/' . $this->sanitizeZipPathPart($label) . '.' . $extension;
            if ($zip->addFromString($zipName, (string)$downloaded['content'])) {
                $files++;
            } else {
                $skipped++;
            }
        }

        return ['files' => $files, 'skipped' => $skipped];
    }

    private function buildOrderPhotoExportPreviewRow(array $order, bool $requiresFourPhoto = false): array
    {
        $photoFields = [
            'id_card_front' => '身份证正面',
            'id_card_back' => '身份证背面',
            'id_card_face' => '人像照'
        ];
        if ($requiresFourPhoto || trim((string)($order['id_card_four'] ?? '')) !== '') {
            $photoFields['id_card_four'] = '第四证';
        }
        $uploaded = [];
        $missing = [];

        foreach ($photoFields as $field => $label) {
            $url = trim((string)($order[$field] ?? ''));
            if ($url !== '') {
                $uploaded[] = $label;
            } else {
                $missing[] = $label;
            }
        }

        $photoCount = count($uploaded);
        return [
            'id' => intval($order['id'] ?? 0),
            'order_no' => (string)($order['order_no'] ?? ''),
            'customer_name' => (string)($order['customer_name'] ?? ''),
            'idcard' => (string)($order['idcard'] ?? ''),
            'photo_count' => $photoCount,
            'photo_text' => $photoCount > 0 ? $photoCount . '证' : '无照片',
            'has_photo' => $photoCount > 0 ? 1 : 0,
            'uploaded_photos' => $uploaded,
            'missing_photos' => $missing,
            'missing_text' => !empty($missing) ? implode('、', $missing) : '无'
        ];
    }

    private function buildOrderPhotoZipFolderName(array $order): string
    {
        $name = trim((string)($order['customer_name'] ?? '未填写姓名'));
        $idcard = trim((string)($order['idcard'] ?? '未填写证件'));
        $orderNo = trim((string)($order['order_no'] ?? ('订单' . intval($order['id'] ?? 0))));
        return $this->sanitizeZipPathPart($name . '_' . $idcard . '_' . $orderNo);
    }

    private function sanitizeZipPathPart(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/[\\\\\/:\*\?"<>\|\r\n\t]+/u', '_', $value);
        $value = preg_replace('/\s+/u', ' ', $value);
        $value = trim((string)$value, " .\t\n\r\0\x0B");
        return $value !== '' ? $value : '未命名';
    }

    private function downloadOrderPhotoContent(string $url): array
    {
        $localFile = $this->resolveLocalOrderPhotoPath($url);
        if ($localFile !== '') {
            $fileSize = filesize($localFile);
            if ($fileSize === false || $fileSize <= 0 || $fileSize > 15 * 1024 * 1024) {
                return [];
            }
            $content = @file_get_contents($localFile);
            if (!is_string($content) || $content === '') {
                return [];
            }
            return [
                'content' => $content,
                'extension' => $this->guessOrderPhotoExtension($localFile)
            ];
        }

        $downloadUrl = $this->normalizeOrderPhotoDownloadUrl($url);
        if ($downloadUrl === '') {
            return [];
        }

        $content = false;
        $contentType = '';
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $downloadUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
            $content = curl_exec($ch);
            $httpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);
            if ($httpCode < 200 || $httpCode >= 300) {
                $content = false;
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'timeout' => 8,
                    'follow_location' => 1,
                    'header' => "User-Agent: Mozilla/5.0\r\n"
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false
                ]
            ]);
            $content = @file_get_contents($downloadUrl, false, $context);
        }

        if (!is_string($content) || $content === '') {
            return [];
        }
        if (strlen($content) > 15 * 1024 * 1024) {
            return [];
        }

        return [
            'content' => $content,
            'extension' => $this->guessOrderPhotoExtension($downloadUrl, $contentType)
        ];
    }

    private function resolveLocalOrderPhotoPath(string $url): string
    {
        $path = parse_url(trim($url), PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return '';
        }

        $relativePath = ltrim(rawurldecode($path), '/\\');
        if (strpos(str_replace('\\', '/', $relativePath), 'uploads/') !== 0 || strpos($relativePath, '..') !== false) {
            return '';
        }

        $publicRoot = realpath(public_path());
        if ($publicRoot === false) {
            return '';
        }
        $candidate = realpath($publicRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
        if ($candidate === false || !is_file($candidate)) {
            return '';
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $publicRoot), '/') . '/';
        $normalizedCandidate = str_replace('\\', '/', $candidate);
        return strpos($normalizedCandidate, $normalizedRoot) === 0 ? $candidate : '';
    }

    private function normalizeOrderPhotoDownloadUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (strpos($url, '/') === 0) {
            return rtrim((string)request()->domain(), '/') . $url;
        }
        return rtrim((string)request()->domain(), '/') . '/' . ltrim($url, '/');
    }

    private function guessOrderPhotoExtension(string $url, string $contentType = ''): string
    {
        $contentType = strtolower(trim(explode(';', $contentType)[0] ?? ''));
        $contentTypeMap = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp' => 'bmp'
        ];
        if (isset($contentTypeMap[$contentType])) {
            return $contentTypeMap[$contentType];
        }

        $path = parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo(is_string($path) ? $path : '', PATHINFO_EXTENSION));
        return in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)
            ? ($extension === 'jpeg' ? 'jpg' : $extension)
            : 'jpg';
    }

    private function getAdminOrderExportJobPath(string $jobId): string
    {
        $jobId = preg_replace('/[^a-zA-Z0-9_]/', '', $jobId);
        if ($jobId === '') {
            return '';
        }
        return $this->getAdminOrderExportJobDir() . $jobId . '.json';
    }

    private function getAdminOrderExportLockPath(string $jobId): string
    {
        $jobId = preg_replace('/[^a-zA-Z0-9_]/', '', $jobId);
        if ($jobId === '') {
            return '';
        }
        return $this->getAdminOrderExportJobDir() . $jobId . '.lock';
    }

    private function loadAdminOrderExportJob(string $jobId): ?array
    {
        $path = $this->getAdminOrderExportJobPath($jobId);
        if ($path === '' || !is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        if ($content === false || $content === '') {
            return null;
        }
        $job = json_decode((string)$content, true);
        return is_array($job) ? $job : null;
    }

    private function saveAdminOrderExportJob(array $job): void
    {
        $jobId = (string)($job['job_id'] ?? '');
        $path = $this->getAdminOrderExportJobPath($jobId);
        if ($path === '') {
            throw new \RuntimeException('导出任务ID无效');
        }
        $payload = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new \RuntimeException('导出任务数据编码失败');
        }
        if (file_put_contents($path, $payload, LOCK_EX) === false) {
            throw new \RuntimeException('导出任务保存失败，请检查 runtime 目录权限');
        }
    }

    private function formatAdminOrderExportJobPayload(array $job): array
    {
        $total = max(0, intval($job['total'] ?? 0));
        $processed = max(0, intval($job['processed'] ?? 0));
        if (($job['status'] ?? '') === 'done' && $total > 0) {
            $processed = $total;
        }
        $percent = $total > 0 ? min(100, round($processed / $total * 100, 2)) : (($job['status'] ?? '') === 'done' ? 100 : 0);
        $filePath = (string)($job['file_path'] ?? '');
        $fileExists = $filePath !== '' && is_file($filePath);
        $fileSize = $fileExists ? filesize($filePath) : 0;
        $createdAt = intval($job['created_at'] ?? 0);
        $updatedAt = intval($job['updated_at'] ?? 0);
        $status = (string)($job['status'] ?? '');

        return [
            'job_id' => (string)($job['job_id'] ?? ''),
            'type' => (string)($job['type'] ?? 'order_export'),
            'source' => (string)($job['source'] ?? ''),
            'status' => $status,
            'status_text' => $this->getAdminOrderExportStatusText($status, $fileExists),
            'total' => $total,
            'processed' => $processed,
            'percent' => $percent,
            'total_unknown' => $total > 0 ? 0 : 1,
            'download_url' => '/admin/order/downloadExport?job_id=' . urlencode((string)($job['job_id'] ?? '')),
            'file_name' => (string)($job['file_name'] ?? ''),
            'file_exists' => $fileExists ? 1 : 0,
            'file_size' => $fileSize,
            'file_size_text' => $this->formatAdminOrderExportFileSize($fileSize),
            'created_at' => $createdAt,
            'created_at_text' => $createdAt > 0 ? date('Y-m-d H:i:s', $createdAt) : '',
            'updated_at' => $updatedAt,
            'updated_at_text' => $updatedAt > 0 ? date('Y-m-d H:i:s', $updatedAt) : '',
            'error' => (string)($job['error'] ?? '')
        ];
    }

    private function listAdminOrderExportJobs(): array
    {
        $jobDir = $this->getAdminOrderExportJobDir();
        $files = glob($jobDir . '*.json');
        if (!$files) {
            return [];
        }

        $jobs = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $job = json_decode((string)file_get_contents($file), true);
            if (!is_array($job)) {
                continue;
            }
            $jobs[] = $this->formatAdminOrderExportJobPayload($job);
        }

        usort($jobs, [$this, 'sortAdminOrderExportJobsDesc']);

        return $jobs;
    }

    private function sortAdminOrderExportJobsDesc(array $a, array $b): int
    {
        $aTime = intval($a['created_at'] ?? 0);
        $bTime = intval($b['created_at'] ?? 0);
        if ($aTime === $bTime) {
            return strcmp((string)($b['job_id'] ?? ''), (string)($a['job_id'] ?? ''));
        }
        return $bTime <=> $aTime;
    }

    private function getAllowedAdminOrderExportTypes(string $source = ''): array
    {
        $types = [];
        $source = strtolower(trim($source));
        $includeOrder = $source === '' || $source === 'order';
        $includeProduction = $source === '' || $source === 'production';

        if ($includeOrder && AuthService::checkPermission('order:export')) {
            $types[] = 'order_export';
        }
        if ($includeOrder && AuthService::checkPermission('order:photo_export')) {
            $types[] = 'photo_zip';
        }
        if ($includeProduction && AuthService::checkPermission('production:photo_export')) {
            $types[] = 'photo_zip';
        }
        if ($includeProduction && AuthService::checkPermission('production:export')) {
            $types[] = 'production_export';
        }
        return $types;
    }

    private function canAccessAdminOrderExportJob(array $job): bool
    {
        $type = (string)($job['type'] ?? 'order_export');
        if ($type === 'photo_zip') {
            $source = (string)($job['source'] ?? 'order');
            if ($source === 'production') {
                return AuthService::checkPermission('production:photo_export');
            }
            return AuthService::checkPermission('order:photo_export');
        }
        if ($type === 'production_export') {
            return AuthService::checkPermission('production:export');
        }
        return AuthService::checkPermission('order:export');
    }

    private function listAdminOrderExportJobsSimple($page, $limit, array $allowedTypes = [], string $source = '')
    {
        $jobDir = $this->getAdminOrderExportJobDir();
        if (!is_dir($jobDir) || empty($allowedTypes)) {
            return array('count' => 0, 'data' => array());
        }

        $items = scandir($jobDir, SCANDIR_SORT_DESCENDING);
        if (!$items) {
            return array('count' => 0, 'data' => array());
        }

        $files = array();
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if (substr($item, -5) !== '.json') {
                continue;
            }
            $files[] = $item;
        }

        $rows = array();

        foreach ($files as $file) {
            $path = $jobDir . $file;
            if (!is_file($path)) {
                continue;
            }

            $content = file_get_contents($path);
            $job = json_decode($content, true);
            if (!is_array($job)) {
                continue;
            }
            $type = isset($job['type']) ? (string)$job['type'] : 'order_export';
            if (!in_array($type, $allowedTypes, true)) {
                continue;
            }
            if ($source !== '') {
                $jobSource = isset($job['source']) ? (string)$job['source'] : ($type === 'production_export' ? 'production' : 'order');
                if ($jobSource !== $source) {
                    continue;
                }
            }

            $jobId = isset($job['job_id']) ? (string)$job['job_id'] : basename($file, '.json');
            $status = isset($job['status']) ? (string)$job['status'] : '';
            $filePath = isset($job['file_path']) ? (string)$job['file_path'] : '';
            $fileExists = ($filePath !== '' && is_file($filePath)) ? 1 : 0;
            $createdAt = isset($job['created_at']) ? intval($job['created_at']) : 0;
            $processed = isset($job['processed']) ? intval($job['processed']) : 0;
            $total = isset($job['total']) ? intval($job['total']) : 0;
            $percent = $total > 0 ? min(100, round($processed / $total * 100, 2)) : ($status === 'done' ? 100 : 0);

            $rows[] = array(
                'job_id' => $jobId,
                'type' => isset($job['type']) ? (string)$job['type'] : 'order_export',
                'source' => isset($job['source']) ? (string)$job['source'] : '',
                'status' => $status,
                'status_text' => $this->getAdminOrderExportStatusText($status, $fileExists === 1),
                'total' => $total,
                'processed' => $processed,
                'percent' => $percent,
                'total_unknown' => $total > 0 ? 0 : 1,
                'download_url' => '/admin/order/downloadExport?job_id=' . urlencode($jobId),
                'file_name' => isset($job['file_name']) ? (string)$job['file_name'] : '',
                'file_exists' => $fileExists,
                'file_size' => ($fileExists ? filesize($filePath) : 0),
                'file_size_text' => ($fileExists ? $this->formatAdminOrderExportFileSize(filesize($filePath)) : '-'),
                'created_at' => $createdAt,
                'created_at_text' => $createdAt > 0 ? date('Y-m-d H:i:s', $createdAt) : '',
                'updated_at' => isset($job['updated_at']) ? intval($job['updated_at']) : 0,
                'updated_at_text' => !empty($job['updated_at']) ? date('Y-m-d H:i:s', intval($job['updated_at'])) : '',
                'error' => isset($job['error']) ? (string)$job['error'] : ''
            );
        }

        $count = count($rows);
        $offset = max(0, ($page - 1) * $limit);
        return array('count' => $count, 'data' => array_slice($rows, $offset, $limit));
    }

    private function countActiveAdminOrderExportJobs(): int
    {
        $files = glob($this->getAdminOrderExportJobDir() . '*.json');
        if (!$files) {
            return 0;
        }

        $activeCount = 0;
        $staleBefore = time() - 1800;
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $job = json_decode((string)file_get_contents($file), true);
            if (!is_array($job) || ($job['status'] ?? '') !== 'processing') {
                continue;
            }
            if (intval($job['updated_at'] ?? 0) > 0 && intval($job['updated_at']) < $staleBefore) {
                continue;
            }
            $activeCount++;
            if ($activeCount >= 3) {
                return $activeCount;
            }
        }

        return $activeCount;
    }

    private function getAdminOrderExportStatusText(string $status, bool $fileExists): string
    {
        if ($status === 'done') {
            return $fileExists ? '已完成' : '文件缺失';
        }
        if ($status === 'processing') {
            return '生成中';
        }
        if ($status === 'failed') {
            return '失败';
        }
        if ($status === 'cancelled') {
            return '已取消';
        }
        return '未知';
    }

    private function formatAdminOrderExportFileSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '-';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = (float)$bytes;
        $index = 0;
        while ($size >= 1024 && $index < count($units) - 1) {
            $size /= 1024;
            $index++;
        }
        return round($size, $index === 0 ? 0 : 2) . $units[$index];
    }

    private function buildAdminOrderExportRow(
        array $order,
        array $agents,
        array $paymentRecords,
        array $selfChannelNames,
        array $productSettleTypes,
        array $productCustomFieldsConfigs,
        array $ipOrderCounts,
        array $selectedFields
    ): array {
        $productId = intval($order['product_id'] ?? 0);
        $agentId = intval($order['agent_id'] ?? 0);
        $selfChannelId = intval($order['self_channel_id'] ?? 0);
        $row = [];

        foreach ($selectedFields as $field) {
            switch ((string)$field) {
                case 'order_no':
                    $row[$field] = (string)($order['order_no'] ?? '');
                    break;
                case 'customer_name':
                    $row[$field] = (string)($order['customer_name'] ?? '');
                    break;
                case 'phone':
                    $row[$field] = (string)($order['phone'] ?? '');
                    break;
                case 'idcard':
                    $row[$field] = (string)($order['idcard'] ?? '');
                    break;
                case 'full_address':
                    $row[$field] = $this->formatOrderFullAddress($order);
                    break;
                case 'create_time':
                    $row[$field] = $this->formatOrderDateTime($order['create_time'] ?? '');
                    break;
                case 'up_order_no':
                    $row[$field] = (string)($order['up_order_no'] ?? '');
                    break;
                case 'partner_order_no':
                    $row[$field] = (string)($order['partner_order_no'] ?? '');
                    break;
                case 'api_name_display':
                    $row[$field] = $this->buildChannelDisplayName((string)($order['api_name'] ?? ''), $selfChannelId, $selfChannelNames);
                    break;
                case 'shop_code':
                    $row[$field] = (string)($order['shop_code'] ?? '');
                    break;
                case 'product_id':
                    $row[$field] = $productId > 0 ? (string)$productId : '';
                    break;
                case 'product_name':
                    $row[$field] = (string)($order['product_name'] ?? '');
                    break;
                case 'order_status_text':
                    $row[$field] = OrderStatusService::summaryText(OrderStatusService::normalizeOrder($order));
                    break;
                case 'agent_id':
                    $row[$field] = $agentId > 0 ? (string)$agentId : '';
                    break;
                case 'agent_real_name':
                    $row[$field] = (string)($agents[$agentId]['real_name'] ?? '');
                    break;
                case 'agent_username':
                    $row[$field] = (string)($agents[$agentId]['username'] ?? '');
                    break;
                case 'agent_mobile':
                    $row[$field] = (string)($agents[$agentId]['mobile'] ?? '');
                    break;
                case 'photo_status_text':
                    $hasUploadedPhotos = !empty($order['id_card_front']) || !empty($order['id_card_back']) || !empty($order['id_card_face']) || !empty($order['id_card_four']);
                    $normalizedPhotoStatus = $this->normalizePhotoStatus($order['photo_status'] ?? 0, $order['fulfillment_status'] ?? null, $hasUploadedPhotos);
                    $row[$field] = $this->getPhotoStatusText($normalizedPhotoStatus, $order['fulfillment_status'] ?? null, $hasUploadedPhotos);
                    break;
                case 'js_type_text':
                    $jsType = trim((string)($order['js_type'] ?? ''));
                    if (($jsType === '' || strtolower($jsType) === 'null') && isset($productSettleTypes[$productId])) {
                        $jsType = trim((string)$productSettleTypes[$productId]);
                    }
                    $row[$field] = $jsType === '' ? '' : (intval($jsType) === 1 ? '秒返' : '次月返');
                    break;
                case 'commission':
                    $row[$field] = $this->formatOrderMoney($order['commission'] ?? '');
                    break;
                case 'recharge_status_text':
                    $row[$field] = intval($order['recharge_status'] ?? 0) === 1 ? '已充值' : '待更新';
                    break;
                case 'recharge_amount':
                    $row[$field] = $this->formatOrderMoney($order['recharge_amount'] ?? '');
                    break;
                case 'express_company':
                    $row[$field] = (string)($order['express_company'] ?? '');
                    break;
                case 'tracking_number':
                    $row[$field] = (string)($order['tracking_number'] ?? '');
                    break;
                case 'production_number':
                    $this->applyProductionNumberFromCustomFields(
                        $order,
                        $productCustomFieldsConfigs[$productId] ?? ''
                    );
                    $row[$field] = (string)($order['production_number'] ?? '');
                    break;
                case 'iccid':
                    $row[$field] = (string)($order['iccid'] ?? '');
                    break;
                case 'puk':
                    $row[$field] = (string)($order['puk'] ?? '');
                    break;
                case 'jh_time':
                    $row[$field] = $this->formatOrderDateTime($order['jh_time'] ?? '');
                    break;
                case 'js_time':
                    $row[$field] = $this->formatOrderDateTime($order['js_time'] ?? '');
                    break;
                case 'update_time':
                    $row[$field] = $this->formatOrderDateTime($order['update_time'] ?? '');
                    break;
                case 'card_type_text':
                    $row[$field] = intval($order['card_type'] ?? 0) === 1 ? '付费卡' : '免费卡';
                    break;
                case 'card_price':
                    $row[$field] = $this->formatOrderMoney($order['card_price'] ?? '');
                    break;
                case 'total_price':
                    $row[$field] = $this->formatOrderMoney($order['total_price'] ?? '');
                    break;
                case 'payment_refund_amount':
                    $orderNo = trim((string)($order['order_no'] ?? ''));
                    $row[$field] = $this->formatOrderMoney($paymentRecords[$orderNo]['refund_amount'] ?? '');
                    break;
                case 'pay_status_text':
                    $payStatusText = '未支付';
                    if (intval($order['card_type'] ?? 0) === 0) {
                        $payStatusText = '无需支付';
                    } elseif (intval($order['pay_status'] ?? 0) === 1) {
                        $payStatusText = '已支付';
                    } elseif (intval($order['pay_status'] ?? 0) === 2) {
                        $payStatusText = '已退款';
                    } elseif (intval($order['pay_status'] ?? 0) === 3) {
                        $payStatusText = '部分退款';
                    }
                    $row[$field] = $payStatusText;
                    break;
                case 'pay_time':
                    $row[$field] = $this->formatOrderDateTime($order['pay_time'] ?? '');
                    break;
                case 'transaction_id':
                    $row[$field] = (string)($order['transaction_id'] ?? '');
                    break;
                case 'refund_time':
                    $row[$field] = $this->formatOrderDateTime($order['refund_time'] ?? '');
                    break;
                case 'refund_reason':
                    $row[$field] = (string)($order['refund_reason'] ?? '');
                    break;
                case 'refund_no':
                    $row[$field] = (string)($order['refund_no'] ?? '');
                    break;
                case 'id_card_front':
                case 'id_card_back':
                case 'id_card_face':
                case 'id_card_four':
                    $photoUrl = trim((string)($order[$field] ?? ''));
                    $row[$field] = $photoUrl !== '' ? $this->normalizeOrderPhotoDownloadUrl($photoUrl) : '';
                    break;
                case 'submit_ip_location':
                case 'idcard_native_place':
                case 'idcard_gender':
                case 'product_guishudi':
                    $row[$field] = (string)($order[$field] ?? '');
                    break;
                case 'submit_ip':
                    $row[$field] = trim((string)($order['submit_ip'] ?? ''));
                    break;
                case 'submit_ip_order_count':
                    $submitIp = trim((string)($order['submit_ip'] ?? ''));
                    $row[$field] = (string)($ipOrderCounts[$submitIp] ?? intval($order['submit_ip_order_count'] ?? 0));
                    break;
                case 'idcard_age':
                    $row[$field] = intval($order['idcard_age'] ?? 0) > 0 ? (intval($order['idcard_age']) . '岁') : '';
                    break;
                case 'security_check_text':
                    $security = OrderSecurityService::evaluateOrderSecurity(
                        $order['product_guishudi'] ?? '',
                        $order['idcard_native_place'] ?? '',
                        $order['submit_ip_location'] ?? ''
                    );
                    $row[$field] = $security['text'] ?? '待校验';
                    break;
                case 'flag_color_text':
                    $flagColorMap = [
                        'gray' => '灰旗',
                        'red' => '红旗',
                        'yellow' => '黄旗',
                        'green' => '绿旗',
                        'blue' => '蓝旗',
                        'cyan' => '青旗',
                        'purple' => '紫旗',
                        'black' => '黑旗'
                    ];
                    $flagColor = $this->normalizeOrderFlagColor($order['flag_color'] ?? '');
                    $row[$field] = $flagColorMap[$flagColor] ?? '';
                    break;
                case 'remark_all':
                    $row[$field] = $this->formatAdminOrderExportSingleLine(
                        \app\common\helper\OrderRemarkHelper::format((string)($order['remark'] ?? ''), 'text')
                    );
                    break;
                case 'remark_latest':
                    $latestRemark = '';
                    if (!empty($order['remark'])) {
                        $latestItem = \app\common\helper\OrderRemarkHelper::getLatest($order['remark']);
                        $latestRemark = $latestItem ? (string)($latestItem['content'] ?? '') : '';
                    }
                    $row[$field] = $this->formatAdminOrderExportSingleLine($latestRemark);
                    break;
                case 'custom_order_fields_text':
                    $customOrderFields = $this->buildCustomOrderFieldsDisplay(
                        $order['custom_order_fields'] ?? '',
                        $productCustomFieldsConfigs[$productId] ?? ''
                    );
                    $customOrderFieldsText = [];
                    foreach ($customOrderFields as $item) {
                        $label = trim((string)($item['label'] ?? $item['name'] ?? ''));
                        $value = trim((string)($item['value'] ?? ''));
                        if ($label !== '' && $value !== '') {
                            $customOrderFieldsText[] = $label . ':' . $value;
                        }
                    }
                    $row[$field] = implode('；', $customOrderFieldsText);
                    break;
                default:
                    $row[$field] = '';
                    break;
            }
        }

        return $row;
    }

    private function formatOrderFullAddress(array $order): string
    {
        $parts = [];
        foreach (['province', 'city', 'district', 'address'] as $field) {
            $value = trim((string)($order[$field] ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        return implode('', $parts);
    }

    private function formatOrderDateTime($value): string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === '0000-00-00 00:00:00') {
            return '';
        }

        if (is_numeric($value)) {
            $timestamp = intval($value);
            return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
        }

        $value = trim((string)$value);
        if ($value === '' || $value === '0000-00-00 00:00:00') {
            return '';
        }

        $timestamp = strtotime($value);
        return $timestamp ? date('Y-m-d H:i:s', $timestamp) : $value;
    }

    private function formatOrderMoney($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return number_format((float)$value, 2, '.', '');
    }

    private function formatAdminOrderExportSingleLine(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = preg_replace('/\s*\R+\s*/u', '；', $value);
        $value = preg_replace('/[ \t\x{00A0}]+/u', ' ', (string)$value);
        return trim((string)$value, " \t\n\r\0\x0B；");
    }

    private function createAdminOrderExportWorkbook(string $filePath, array $fields, array $headers, array $columnWidths): void
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();
        $worksheet->setTitle('订单导出');

        foreach ($headers as $index => $header) {
            $columnIndex = $index + 1;
            $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex) . '1';
            $worksheet->setCellValueExplicit(
                $coordinate,
                (string)$header,
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
        }

        $this->applyAdminOrderExportWorksheetStyle($worksheet, $fields, $columnWidths);

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
    }

    private function appendAdminOrderExportWorkbookRows(string $filePath, array $fields, array $rows, array $columnWidths): void
    {
        if ($filePath === '' || !is_file($filePath)) {
            throw new \RuntimeException('导出文件不存在，请重新创建导出任务');
        }

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
        $worksheet = $spreadsheet->getActiveSheet();
        $rowIndex = max(2, intval($worksheet->getHighestDataRow()) + 1);

        foreach ($rows as $row) {
            foreach ($fields as $fieldIndex => $field) {
                $value = $row[$fieldIndex] ?? '';
                $this->setAdminOrderExportCell($worksheet, $fieldIndex + 1, $rowIndex, (string)$field, $value);
            }
            $rowIndex++;
        }

        $this->applyAdminOrderExportWorksheetStyle($worksheet, $fields, $columnWidths);

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save($filePath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
    }

    private function setAdminOrderExportCell($worksheet, int $columnIndex, int $rowIndex, string $field, $value): void
    {
        $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex) . $rowIndex;
        if ($value === null || $value === '') {
            $worksheet->setCellValueExplicit($coordinate, '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            return;
        }

        if ($this->shouldExportFieldAsNumber($field)) {
            $worksheet->setCellValueExplicit($coordinate, (float)$value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
            return;
        }

        $text = (string)$value;
        $worksheet->setCellValueExplicit($coordinate, $text, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        if ($this->isAdminOrderExportUrlField($field) && $this->isHttpUrl($text)) {
            $worksheet->getCell($coordinate)->getHyperlink()->setUrl($text);
            $worksheet->getStyle($coordinate)->getFont()->getColor()->setRGB('0563C1');
            $worksheet->getStyle($coordinate)->getFont()->setUnderline(true);
        }
    }

    private function applyAdminOrderExportWorksheetStyle($worksheet, array $fields, array $columnWidths): void
    {
        $fieldCount = count($fields);
        if ($fieldCount <= 0) {
            return;
        }

        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($fieldCount);
        $highestRow = max(1, intval($worksheet->getHighestDataRow()));
        $worksheet->freezePane('A2');
        $worksheet->setAutoFilter('A1:' . $lastColumn . '1');
        $worksheet->getStyle('A1:' . $lastColumn . '1')->getFont()->setBold(true);
        $worksheet->getStyle('A1:' . $lastColumn . $highestRow)
            ->getAlignment()
            ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);

        foreach ($fields as $index => $field) {
            $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1);
            $width = $this->normalizeAdminOrderExportColumnWidth(
                (string)$field,
                isset($columnWidths[$field]) ? (float)$columnWidths[$field] : 12
            );
            $worksheet->getColumnDimension($column)->setWidth($width);

            if (!$this->shouldExportFieldAsNumber((string)$field)) {
                $worksheet->getStyle($column)->getNumberFormat()->setFormatCode('@');
            }
            if ($this->shouldWrapAdminOrderExportField((string)$field)) {
                $worksheet->getStyle($column)->getAlignment()->setWrapText(true);
            }
        }
    }

    private function buildAdminOrderExportInitialColumnWidths(array $fields, array $fieldDefinitions): array
    {
        $widths = [];
        foreach ($fields as $field) {
            $field = (string)$field;
            $label = (string)($fieldDefinitions[$field]['label'] ?? $field);
            $widths[$field] = $this->estimateExcelTextWidth($label);
        }
        return $widths;
    }

    private function updateAdminOrderExportColumnWidth(array &$widths, string $field, $value): void
    {
        $width = $this->estimateExcelTextWidth((string)$value);
        $current = isset($widths[$field]) ? (float)$widths[$field] : 0;
        if ($width > $current) {
            $widths[$field] = $width;
        }
    }

    private function estimateExcelTextWidth(string $value): int
    {
        if ($value === '') {
            return 0;
        }

        $max = 0;
        $lines = preg_split('/\R/u', $value);
        foreach ($lines ?: [$value] as $line) {
            $line = (string)$line;
            $length = function_exists('mb_strwidth') ? mb_strwidth($line, 'UTF-8') : strlen($line);
            if ($length > $max) {
                $max = $length;
            }
        }
        return $max;
    }

    private function normalizeAdminOrderExportColumnWidth(string $field, float $width): float
    {
        $maxWidth = 42;
        if (in_array($field, ['remark_all', 'remark_latest'], true)) {
            $maxWidth = 80;
        } elseif ($this->isAdminOrderExportUrlField($field) || $field === 'full_address') {
            $maxWidth = 64;
        } elseif (in_array($field, ['product_name', 'order_status_text'], true)) {
            $maxWidth = 48;
        }

        return min(max($width + 2, 10), $maxWidth);
    }

    private function shouldExportFieldAsNumber(string $field): bool
    {
        return in_array($field, [
            'commission',
            'recharge_amount',
            'card_price',
            'total_price',
            'payment_refund_amount',
            'submit_ip_order_count'
        ], true);
    }

    private function shouldWrapAdminOrderExportField(string $field): bool
    {
        return in_array($field, [
            'full_address',
            'id_card_front',
            'id_card_back',
            'id_card_face',
            'id_card_four'
        ], true);
    }

    private function isAdminOrderExportUrlField(string $field): bool
    {
        return in_array($field, ['id_card_front', 'id_card_back', 'id_card_face', 'id_card_four'], true);
    }

    private function isHttpUrl(string $value): bool
    {
        return preg_match('#^https?://#i', trim($value)) === 1;
    }

    private function formatCsvCellForExcel($value, string $field = ''): string
    {
        if ($value === null) {
            return '';
        }

        $value = (string)$value;
        if ($value === '') {
            return '';
        }

        if ($this->shouldProtectCsvTextField($field, $value)) {
            return "\t" . $value;
        }

        return $value;
    }

    private function shouldProtectCsvTextField(string $field, string $value): bool
    {
        $protectedFields = [
            'order_no',
            'up_order_no',
            'partner_order_no',
            'agent_mobile',
            'phone',
            'idcard',
            'production_number',
            'tracking_number',
            'iccid',
            'puk',
            'transaction_id',
            'refund_no'
        ];
        if (in_array($field, $protectedFields, true)) {
            return true;
        }

        return preg_match('/^\d{12,}$/', $value) === 1;
    }

    // 编辑订单页面
    public function edit()
    {
        $id = input('id', 0);

        if (request()->isPost()) {
            // 处理编辑提交
            $data = input('post.');
            $source = trim((string)($data['source'] ?? ''));
            if ($source === 'production'
                && (!AuthService::checkPermission('production:list')
                    || !AuthService::checkPermission('production:status'))) {
                return json(['code' => 403, 'msg' => '没有生产操作权限']);
            }

            try {
                // 获取原订单信息
                $originalOrder = Db::table('order')->where('id', $id)->find();
                if (!$originalOrder) {
                    return json(['code' => 0, 'msg' => '订单不存在']);
                }
                if (!$this->canCurrentAdminAccessOrder($originalOrder)) {
                    return $this->employeeOrderScopeDeniedResponse();
                }

                $updateData = [
                    'customer_name' => trim(isset($data['customer_name']) ? $data['customer_name'] : $originalOrder['customer_name']),
                    'phone' => trim(isset($data['phone']) ? $data['phone'] : $originalOrder['phone']),
                    'idcard' => trim(isset($data['idcard']) ? $data['idcard'] : $originalOrder['idcard']),
                    'province' => trim(isset($data['province']) ? $data['province'] : ($originalOrder['province'] ?? '')),
                    'city' => trim(isset($data['city']) ? $data['city'] : ($originalOrder['city'] ?? '')),
                    'district' => trim(isset($data['district']) ? $data['district'] : ($originalOrder['district'] ?? '')),
                    'address' => trim(isset($data['address']) ? $data['address'] : ($originalOrder['address'] ?? '')),
                    'express_company' => trim(isset($data['express_company']) ? $data['express_company'] : ($originalOrder['express_company'] ?? '')),
                    'tracking_number' => trim(isset($data['tracking_number']) ? $data['tracking_number'] : ($originalOrder['tracking_number'] ?? '')),
                    'production_number' => trim(isset($data['production_number']) ? $data['production_number'] : ($originalOrder['production_number'] ?? '')),
                    'iccid' => trim(isset($data['iccid']) ? $data['iccid'] : ($originalOrder['iccid'] ?? '')),
                    'puk' => trim(isset($data['puk']) ? $data['puk'] : ($originalOrder['puk'] ?? '')),
                    'recharge_status' => isset($data['recharge_status']) ? $data['recharge_status'] : ($originalOrder['recharge_status'] ?? '0'),
                    'recharge_amount' => floatval(isset($data['recharge_amount']) ? $data['recharge_amount'] : ($originalOrder['recharge_amount'] ?? 0)),
                    'js_type' => isset($data['js_type']) ? $data['js_type'] : $originalOrder['js_type'],
                    'remark' => trim(isset($data['remark']) ? $data['remark'] : ($originalOrder['remark'] ?? '')),
                    'update_time' => date('Y-m-d H:i:s')
                ];
                $productionLog = trim((string)($data['production_log'] ?? ''));
                if ((string)($data['source'] ?? '') === 'production' && (int)($data['production_log_manual'] ?? 0) !== 1) {
                    $productionLog = '';
                }
                $failureReason = trim((string)($data['failure_reason'] ?? ''));
                if ($productionLog !== '' || $failureReason !== '') {
                    $adminInfo = $this->getAdminInfo() ?: [];
                    $operatorName = (string)($adminInfo['nickname'] ?? $adminInfo['username'] ?? '管理员');
                    $operatorId = (int)($adminInfo['id'] ?? 0);
                    $logTime = date('Y-m-d H:i:s');
                    $timeline = \app\common\helper\OrderRemarkHelper::parse((string)($originalOrder['remark'] ?? ''));

                    if ($failureReason !== '') {
                        $timeline[] = [
                            'time' => $logTime,
                            'source' => '生产失败',
                            'type' => 'failure',
                            'failure_type' => 'production',
                            'content' => $failureReason,
                            'operator' => $operatorName,
                            'operator_id' => $operatorId
                        ];
                    }

                    if ($productionLog !== '') {
                        $timeline[] = [
                            'time' => $logTime,
                            'source' => '生产发货',
                            'type' => 'production',
                            'content' => $productionLog,
                            'operator' => $operatorName,
                            'operator_id' => $operatorId
                        ];
                    }

                    $updateData['remark'] = \app\common\helper\OrderRemarkHelper::encode($timeline);
                }

                $idcardAnalysis = OrderSecurityService::analyzeIdCard($updateData['idcard']);
                $updateData['idcard_native_place'] = $idcardAnalysis['native_place'] ?? '';
                $updateData['idcard_gender'] = $idcardAnalysis['gender'] ?? '';
                $updateData['idcard_age'] = intval($idcardAnalysis['age'] ?? 0);
                $updateData['name_count'] = $updateData['customer_name'] !== ''
                    ? intval(Db::table('order')->where('customer_name', $updateData['customer_name'])->where('id', '<>', $id)->count()) + 1
                    : 0;
                $updateData['phone_count'] = $updateData['phone'] !== ''
                    ? intval(Db::table('order')->where('phone', $updateData['phone'])->where('id', '<>', $id)->count()) + 1
                    : 0;
                $updateData['id_card_count'] = $updateData['idcard'] !== ''
                    ? intval(Db::table('order')->where('idcard', $updateData['idcard'])->where('id', '<>', $id)->count()) + 1
                    : 0;

                if (!empty($data['sync_product_channel'])) {
                    $channelError = '';
                    $channelUpdate = $this->buildOrderChannelUpdateFromProduct($originalOrder, $channelError);
                    if ($channelUpdate === null) {
                        return json(['code' => 0, 'msg' => $channelError ?: '商品渠道信息无效，请先在产品里配置渠道']);
                    }
                    $updateData['api_name'] = $channelUpdate['api_name'];
                    $updateData['self_channel_id'] = $channelUpdate['self_channel_id'];
                    $updateData['api_config_id'] = $channelUpdate['api_config_id'];
                }

                // 开启事务
                Db::startTrans();

                $result = Db::table('order')->where('id', $id)->update($updateData);

                if ($result !== false) {
                    Db::commit();

                    if ((string)($data['source'] ?? '') === 'production') {
                        $historyContent = $this->buildProductionEditHistoryContent((array)$originalOrder, $updateData);
                        if ($productionLog !== '') {
                            $historyContent .= ($historyContent === '' ? '' : '，') . '添加生产备注';
                        }
                        if ($historyContent !== '') {
                            $this->recordProductionHistory($id, 'order_production_edit', $historyContent, (array)$originalOrder, $updateData);
                        }
                    }

                    
                    // 清除订单列表缓存，确保编辑后列表立即刷新
                    try {
                        $this->touchOrderListCacheVersion();
                    } catch (\Exception $e) {
                        // 缓存清除失败不影响主流程
                    }

                    return json(['code' => 1, 'msg' => '编辑成功']);
                } else {
                    Db::rollback();
                    return json(['code' => 0, 'msg' => '编辑失败']);
                }

            } catch (\Exception $e) {
                Db::rollback();
                return json(['code' => 0, 'msg' => '编辑失败：' . $e->getMessage()]);
            }
        }

        // 显示编辑页面
        try {
            $order = Db::table('order')->where('id', $id)->find();
            if (!$order) {
                return $this->error('订单不存在');
            }
            if (!$this->canCurrentAdminAccessOrder($order)) {
                return $this->error('只能查看和操作自己团队的订单');
            }

            View::assign('order', $order);
            return View::fetch();

        } catch (\Exception $e) {
            return $this->error('获取订单信息失败：' . $e->getMessage());
        }
    }

    /**
     * 获取可换卡下单商品列表（总后台）
     */
    public function getResubmitProducts()
    {
        $resubmitController = new \app\common\controller\Orderresubmit();
        return $resubmitController->getResubmitProducts('admin', 0);
    }

    /**
     * 执行换卡下单（总后台）
     */
    public function executeResubmit()
    {
        $resubmitController = new \app\common\controller\Orderresubmit();
        return $resubmitController->executeResubmit();
    }

    /**
     * 重新审核订单（91敢探号）
     */
    public function reReview()
    {
        if (!request()->isPost()) {
            return json(['code' => 0, 'msg' => '请求方式错误']);
        }

        $orderId = intval(input('id', 0));
        if ($orderId <= 0) {
            return json(['code' => 0, 'msg' => '订单ID不能为空']);
        }

        $source = trim((string)input('source', ''));
        if ($source === 'production'
            && (!AuthService::checkPermission('production:list')
                || !AuthService::checkPermission('production:status')
                || !AuthService::checkPermission('production:re_review'))) {
            return json(['code' => 403, 'msg' => '没有生产重新审核权限']);
        }

        $submitToNewChannel = intval(input('submit_to_new_channel', 0)) === 1;

        try {
            $service = new \app\api\controller\kapi\gth91\Order();
            $result = $service->reReviewExistingOrder($orderId, $submitToNewChannel);

            if (isset($result['code']) && intval($result['code']) === 1) {
                try {
                    $this->touchOrderListCacheVersion();
                } catch (\Exception $e) {
                }
            }

            return json($result);
        } catch (\Throwable $e) {
            \think\facade\Log::error([
                'channel' => 'admin_order_re_review',
                'message' => '重新审核异常',
                'order_id' => $orderId,
                'submit_to_new_channel' => $submitToNewChannel ? 1 : 0,
                'error' => $e->getMessage(),
            ]);
            return json(['code' => 0, 'msg' => '重新审核失败，请稍后重试']);
        }
    }

    /**
     * 提交订单已有照片到91敢探号
     */
    public function submitReviewPhoto()
    {
        if (!request()->isPost()) {
            return json(['code' => 0, 'msg' => '请求方式错误']);
        }

        $orderId = intval(input('id', input('post.id', 0)));
        if ($orderId <= 0) {
            return json(['code' => 0, 'msg' => '订单ID不能为空']);
        }

        try {
            $order = Db::name('order')
                ->where('id', $orderId)
                ->field('id, api_name, id_card_front, id_card_back, id_card_face, id_card_four')
                ->find();
            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }
            if (strpos((string)($order['api_name'] ?? ''), '91敢探号') === false) {
                return json(['code' => 0, 'msg' => '该订单不支持提交照片']);
            }
            if (
                empty($order['id_card_front'])
                && empty($order['id_card_back'])
                && empty($order['id_card_face'])
                && empty($order['id_card_four'])
            ) {
                return json(['code' => 0, 'msg' => '订单暂无可提交的照片']);
            }

            $this->mergeRequestPostData(['order_id' => $orderId]);
            $uploadController = new \app\api\controller\kapi\gth91\Upload();
            $result = $uploadController->uploadPhotos();
            $resultData = is_object($result) && method_exists($result, 'getData') ? $result->getData() : $result;
            if (!is_array($resultData)) {
                return json(['code' => 0, 'msg' => '提交照片失败']);
            }
            if (intval($resultData['code'] ?? 1) === 0) {
                try {
                    $this->touchOrderListCacheVersion();
                } catch (\Exception $e) {
                }
                return json(['code' => 1, 'msg' => $resultData['msg'] ?? '照片已提交到敢探号']);
            }

            return json(['code' => 0, 'msg' => $resultData['msg'] ?? '提交照片失败']);
        } catch (\Throwable $e) {
            \think\facade\Log::error([
                'channel' => 'admin_order_submit_review_photo',
                'message' => '提交91照片异常',
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
            return json(['code' => 0, 'msg' => '提交照片失败，请稍后重试']);
        }
    }

    private function mergeRequestPostData(array $data)
    {
        foreach ($data as $key => $value) {
            $_POST[$key] = $value;
            $_REQUEST[$key] = $value;
        }

        try {
            request()->withPost(array_merge(request()->post(), $data));
        } catch (\Throwable $e) {
        }
    }

    /**
     * 获取选号列表（总后台）
     */
    public function getResubmitNumbers()
    {
        $resubmitController = new \app\common\controller\Orderresubmit();
        return $resubmitController->getNumbers();
    }

    /**
     * 获取换卡下单数据（带token验证）
     * 用于前端自动填充，防止信息泄露
     */
    public function getResubmitOrderData()
    {
        $orderId = input('order_id', 0);
        $token = input('token', '');
        
        if (empty($orderId) || empty($token)) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        try {
            // 验证token（token = md5(订单ID + 当前日期 + 系统密钥)）
            $securityKey = Db::name('system_config')->where('config_key', 'security_key')->value('config_value');
            $securityKey = $securityKey ? $securityKey : '';
            $expectedToken = md5($orderId . date('Y-m-d') . $securityKey);
            
            if ($token !== $expectedToken) {
                return json(['code' => 0, 'msg' => '无权访问']);
            }

            // 获取订单信息
            $order = Db::name('order')->where('id', $orderId)->find();
            
            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }

            return json([
                'code' => 1,
                'msg' => '获取成功',
                'data' => [
                    'customer_name' => $order['customer_name'],
                    'phone' => $order['phone'],
                    'idcard' => $order['idcard'],
                    'province' => $order['province'],
                    'city' => $order['city'],
                    'district' => $order['district'],
                    'address' => $order['address'],
                    'province_code' => isset($order['province_code']) ? $order['province_code'] : '',
                    'city_code' => isset($order['city_code']) ? $order['city_code'] : '',
                    'district_code' => isset($order['district_code']) ? $order['district_code'] : ''
                ]
            ]);

        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '获取失败：' . $e->getMessage()]);
        }
    }

    /**
     * 生成换卡下单token
     */
    public function generateResubmitToken()
    {
        $orderId = input('order_id', 0);
        
        if (empty($orderId)) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        $securityKey = Db::name('system_config')->where('config_key', 'security_key')->value('config_value');
        $securityKey = $securityKey ? $securityKey : '';
        $token = md5($orderId . date('Y-m-d') . $securityKey);
        
        return json(['code' => 1, 'data' => ['token' => $token]]);
    }

    public function productionOverdueStats()
    {
        if (!AuthService::checkPermission('production:list')) {
            return json(['code' => 403, 'msg' => '没有查看生产逾期统计权限']);
        }
        return json([
            'code' => 1,
            'msg' => '获取成功',
            'data' => ProductionOverdueService::getStats(),
        ]);
    }

    public function productionOverdueConfig()
    {
        if (!AuthService::checkPermission('production:list')
            || !AuthService::checkPermission('production:overdue_config')) {
            return json(['code' => 403, 'msg' => '没有配置生产逾期规则权限']);
        }
        return json([
            'code' => 1,
            'msg' => '获取成功',
            'data' => ProductionOverdueService::getConfigResponse(),
        ]);
    }

    public function previewProductionOverdue()
    {
        if (!AuthService::checkPermission('production:list')
            || !AuthService::checkPermission('production:overdue_config')) {
            return json(['code' => 403, 'msg' => '没有配置生产逾期规则权限']);
        }
        $config = ProductionOverdueService::normalizeConfig((array)input('post.'));
        $error = ProductionOverdueService::validateConfig($config);
        if ($error !== '' && empty($config['fields'])) {
            return json(['code' => 0, 'msg' => $error]);
        }
        return json([
            'code' => 1,
            'msg' => '统计成功',
            'data' => ProductionOverdueService::getStats($config),
        ]);
    }

    public function saveProductionOverdueConfig()
    {
        if (!request()->isPost()) {
            return json(['code' => 0, 'msg' => '请求方式错误']);
        }
        if (!AuthService::checkPermission('production:list')
            || !AuthService::checkPermission('production:overdue_config')) {
            return json(['code' => 403, 'msg' => '没有配置生产逾期规则权限']);
        }
        $result = ProductionOverdueService::saveConfig((array)input('post.'));
        if (!$result['success']) {
            return json(['code' => 0, 'msg' => $result['message']]);
        }
        $this->touchOrderListCacheVersion();
        return json([
            'code' => 1,
            'msg' => $result['message'],
            'data' => ProductionOverdueService::getConfigResponse(),
        ]);
    }

    public function pushProductionOverdue()
    {
        if (!request()->isPost()) {
            return json(['code' => 0, 'msg' => '请求方式错误']);
        }
        if (!AuthService::checkPermission('production:list')
            || !AuthService::checkPermission('production:overdue_config')) {
            return json(['code' => 403, 'msg' => '没有推送生产逾期提醒权限']);
        }
        $result = ProductionOverdueService::pushConfigured(true);
        return json([
            'code' => !empty($result['success']) ? 1 : 0,
            'msg' => (string)($result['message'] ?? ''),
            'data' => $result,
        ]);
    }
    public function productionHistory()
    {
        $id = (int)input('id/d', 0);
        if ($id <= 0) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        $order = Db::table('order')->where('id', $id)->field('id, agent_id')->find();
        if (!$order) {
            return json(['code' => 0, 'msg' => '订单不存在']);
        }
        if (!$this->canCurrentAdminAccessOrder($order)) {
            return $this->employeeOrderScopeDeniedResponse();
        }

        SystemEventLogService::ensureTable();
        $rows = Db::name('system_event_logs')
            ->where('target_type', 'order')
            ->where('target_id', (string)$id)
            ->where(function ($query) {
                $query->whereLike('action', 'order_production_%')
                    ->whereOr('action', 'order_batch_production_update');
            })
            ->order('id', 'desc')
            ->select()
            ->toArray();

        $history = array_map(function ($row) {
            $createTime = $row['create_time'] ?? 0;
            return [
                'time' => is_numeric($createTime) ? date('Y-m-d H:i:s', (int)$createTime) : (string)$createTime,
                'content' => (string)($row['content'] ?? ''),
                'operator' => (string)($row['actor_name'] ?? ''),
                'action' => (string)($row['action'] ?? ''),
            ];
        }, $rows);

        return json(['code' => 1, 'msg' => '获取成功', 'data' => $history]);
    }

    private function recordProductionHistory(int $orderId, string $action, string $content, array $before = [], array $after = []): void
    {
        if ($content === '') {
            return;
        }
        $adminInfo = $this->getAdminInfo() ?: [];
        SystemEventLogService::record([
            'category' => 'operation',
            'level' => 'info',
            'actor_type' => 'admin',
            'actor_id' => (int)($adminInfo['id'] ?? 0),
            'actor_name' => (string)($adminInfo['nickname'] ?? $adminInfo['username'] ?? '管理员'),
            'action' => $action,
            'target_type' => 'order',
            'target_id' => (string)$orderId,
            'title' => '生产发货操作',
            'content' => $content,
            'before_data' => $before,
            'after_data' => $after,
        ]);
    }

    private function buildProductionEditHistoryContent(array $before, array $after): string
    {
        $labels = [
            'production_number' => '生产号码',
            'express_company' => '物流公司',
            'tracking_number' => '快递单号',
            'iccid' => 'ICCID',
            'puk' => 'PUK',
            'customer_name' => '客户姓名',
            'phone' => '联系电话',
            'idcard' => '身份证号',
            'province' => '省份',
            'city' => '城市',
            'district' => '区县',
            'address' => '详细地址',
        ];
        $changes = [];
        foreach ($labels as $field => $label) {
            if (array_key_exists($field, $after) && (string)($before[$field] ?? '') !== (string)$after[$field]) {
                $changes[] = $label . '：' . (string)($before[$field] ?? '-') . ' → ' . (string)$after[$field];
            }
        }
        if (
            array_key_exists('recharge_amount', $after)
            && abs((float)($before['recharge_amount'] ?? 0) - (float)$after['recharge_amount']) > 0.001
        ) {
            $changes[] = '充值金额：'
                . number_format((float)($before['recharge_amount'] ?? 0), 2, '.', '')
                . ' → '
                . number_format((float)$after['recharge_amount'], 2, '.', '');
        }
        return implode('，', $changes);
    }

    private function buildProductionStatusHistoryContent(array $before, array $after, string $failureReason = ''): string
    {
        $changes = [];
        $statusFields = [
            'fulfillment_status' => ['订单状态', [OrderStatusService::class, 'fulfillmentText']],
            'activation_status' => ['激活状态', [OrderStatusService::class, 'activationText']],
            'settlement_status' => ['结算状态', [OrderStatusService::class, 'settlementText']],
            'refund_status' => ['退款状态', [OrderStatusService::class, 'refundText']],
        ];
        foreach ($statusFields as $field => [$label, $formatter]) {
            if (array_key_exists($field, $after) && (int)($before[$field] ?? 0) !== (int)$after[$field]) {
                $changes[] = $label . '：' . call_user_func($formatter, $before[$field] ?? 0) . ' → ' . call_user_func($formatter, $after[$field]);
            }
        }
        if ($failureReason !== '') {
            $changes[] = '失败原因：' . $failureReason;
        }
        return implode('，', $changes);
    }
    public function appendProductionLog()
    {
        $id = input('id', 0);
        $content = trim((string)input('content', ''));
        $historyOnly = (int)input('history_only/d', 0) === 1;
        $source = trim((string)input('source', ''));
        if ($source === 'production'
            && (!AuthService::checkPermission('production:list')
                || !AuthService::checkPermission('production:status'))) {
            return json(['code' => 403, 'msg' => '没有生产操作权限']);
        }

        if (empty($id) || $content === '') {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        try {
            $order = Db::table('order')->where('id', $id)->field('id, agent_id, remark')->find();
            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrder($order)) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            if ($historyOnly) {
                $this->recordProductionHistory((int)$id, 'order_production_photo', $content);
                return json(['code' => 1, 'msg' => '记录成功']);
            }

            $adminInfo = $this->getAdminInfo() ?: [];
            $operatorName = (string)($adminInfo['nickname'] ?? $adminInfo['username'] ?? '管理员');
            $operatorId = (int)($adminInfo['id'] ?? 0);
            $timeline = \app\common\helper\OrderRemarkHelper::parse((string)($order['remark'] ?? ''));
            $timeline[] = [
                'time' => date('Y-m-d H:i:s'),
                'source' => '生产发货',
                'type' => 'production',
                'content' => $content,
                'operator' => $operatorName,
                'operator_id' => $operatorId
            ];

            Db::table('order')->where('id', $id)->update([
                'remark' => \app\common\helper\OrderRemarkHelper::encode($timeline),
                'update_time' => date('Y-m-d H:i:s')
            ]);
            $this->recordProductionHistory((int)$id, 'order_production_remark', '添加生产备注');

            return json(['code' => 1, 'msg' => '记录成功']);
        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '记录失败：' . $e->getMessage()]);
        }
    }

    // 订单状态更新
    public function status()
    {
        $id = (int)input('id/d', 0);
        $status = input('status', '');
        $statusType = trim((string)input('status_type', 'compat'));
        $source = trim((string)input('source', ''));

        \think\facade\Log::info("总后台订单状态更新请求: ID={$id}, Type={$statusType}, Status={$status}");

        if ($id <= 0 || $status === '' || $status === null) {
            \think\facade\Log::error("总后台订单状态更新参数错误: ID={$id}, Type={$statusType}, Status={$status}");
            return json(['code' => 0, 'msg' => '参数错误']);
        }
        $requiredPermission = $source === 'production' ? 'production:status' : 'order:status';
        if (!AuthService::checkPermission($requiredPermission)) {
            return json(['code' => 403, 'msg' => '没有修改订单状态权限']);
        }
        if ($statusType === 'settlement') {
            return json(['code' => 0, 'msg' => '结算状态只能在佣金结算中修改']);
        }
        if ($source === 'production'
            && $statusType === 'fulfillment'
            && in_array((int)$status, [
                OrderStatusService::FULFILLMENT_PENDING_PAYMENT,
                OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED,
            ], true)) {
            return json(['code' => 0, 'msg' => '生产发货不能修改为待支付或支付超时']);
        }

        $manualProductionLog = ($source === 'production' && (int)input('production_log_manual/d', 0) !== 1)
            ? ''
            : trim((string)input('production_log', ''));
        $failureReason = trim((string)input('failure_reason', ''));
        $transactionResult = $this->updateAdminOrderStatusInTransaction(
            $id,
            $statusType,
            $status,
            $manualProductionLog,
            $failureReason,
            $source === 'production'
        );
        if (!$transactionResult['success']) {
            if (!empty($transactionResult['scope_denied'])) {
                return $this->employeeOrderScopeDeniedResponse();
            }
            return json(['code' => 0, 'msg' => $transactionResult['message']]);
        }

        $orderInfo = $transactionResult['order_before'];
        $updateData = $transactionResult['update'];
        if ($source === 'production') {
            $historyContent = $this->buildProductionStatusHistoryContent((array)$orderInfo, $updateData, $failureReason);
            $this->recordProductionHistory($id, 'order_production_status', $historyContent, (array)$orderInfo, $updateData);
        }
        if (($updateData['fulfillment_status'] ?? null) === OrderStatusService::FULFILLMENT_REVIEW_FAILED
            && ($orderInfo['api_name'] ?? '') === '自营'
            && !empty($orderInfo['production_number'])) {
            $this->recoverNumberStatus($orderInfo['production_number'], $id);
        }

        try {
            $callbackService = new OrderCallbackService();
            $callbackResult = $callbackService->triggerCallback($id, null, '总后台手动更新订单状态');
            \think\facade\Log::info("总后台回调触发结果: " . ($callbackResult ? 'true' : 'false'));
        } catch (\Throwable $e) {
            \think\facade\Log::error("总后台订单状态更新回调失败: " . $e->getMessage());
        }

        $this->touchOrderListCacheVersion();
        return json(['code' => 1, 'msg' => '状态更新成功']);
    }

    // 批量状态更新
    public function batchStatus()
    {
        $ids = input('ids', '');
        $status = input('status', '');
        $statusType = trim((string)input('status_type', 'compat'));
        $source = trim((string)input('source', ''));
        $failureReason = trim((string)input('failure_reason', ''));

        if (empty($ids) || $status === '' || $status === null) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }
        $requiredPermission = $source === 'production' ? 'production:status' : 'order:status';
        if (!AuthService::checkPermission($requiredPermission)) {
            return json(['code' => 403, 'msg' => '没有修改订单状态权限']);
        }
        if ($statusType === 'settlement') {
            return json(['code' => 0, 'msg' => '结算状态只能在佣金结算中修改']);
        }
        if ($source === 'production'
            && $statusType === 'fulfillment'
            && in_array((int)$status, [
                OrderStatusService::FULFILLMENT_PENDING_PAYMENT,
                OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED,
            ], true)) {
            return json(['code' => 0, 'msg' => '生产发货不能修改为待支付或支付超时']);
        }
        if ($source === 'production'
            && $statusType === 'fulfillment'
            && (int)$status === OrderStatusService::FULFILLMENT_REVIEW_FAILED
            && $failureReason === '') {
            return json(['code' => 0, 'msg' => '请填写失败原因']);
        }

        $idArray = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$ids)))));
        if (empty($idArray)) {
            return json(['code' => 0, 'msg' => '订单ID不能为空']);
        }
        if (!$this->canCurrentAdminAccessOrderIds($idArray)) {
            return $this->employeeOrderScopeDeniedResponse();
        }

        $validation = $this->buildAdminOrderStatusUpdate(
            $statusType,
            $status,
            OrderStatusService::defaultStatuses(),
            $source === 'production'
        );
        if (!$validation['success']) {
            return json(['code' => 0, 'msg' => $validation['message']]);
        }

        $updatedCount = 0;
        $failedCount = 0;
        $commissionSuccessCount = 0;
        $commissionFailCount = 0;
        $callbackService = new OrderCallbackService();

        foreach ($idArray as $orderId) {
            $transactionResult = $this->updateAdminOrderStatusInTransaction(
                $orderId,
                $statusType,
                $status,
                '',
                $failureReason,
                $source === 'production'
            );
            if (!$transactionResult['success']) {
                $failedCount++;
                if (!empty($transactionResult['settlement_failed'])) {
                    $commissionFailCount++;
                }
                \think\facade\Log::warning("总后台批量订单状态更新失败: ID={$orderId}, 错误: " . $transactionResult['message']);
                continue;
            }

            $updatedCount++;
            if (!empty($transactionResult['activation_triggered_settlement'])) {
                $commissionSuccessCount++;
            }

            $orderInfo = $transactionResult['order_before'];
            $updateData = $transactionResult['update'];
            if ($source === 'production') {
                $historyContent = $this->buildProductionStatusHistoryContent((array)$orderInfo, $updateData, $failureReason);
                $this->recordProductionHistory($orderId, 'order_production_status', $historyContent, (array)$orderInfo, $updateData);
            }
            if (($updateData['fulfillment_status'] ?? null) === OrderStatusService::FULFILLMENT_REVIEW_FAILED
                && ($orderInfo['api_name'] ?? '') === '自营'
                && !empty($orderInfo['production_number'])) {
                $this->recoverNumberStatus($orderInfo['production_number'], $orderId);
            }

            try {
                $callbackService->triggerCallback($orderId, null, '总后台批量更新订单状态');
            } catch (\Throwable $e) {
                \think\facade\Log::error("总后台批量订单状态更新回调失败: " . $e->getMessage());
            }
        }

        if ($updatedCount > 0) {
            $this->touchOrderListCacheVersion();
        }
        $msg = "批量更新完成，成功 {$updatedCount} 条，失败 {$failedCount} 条";
        if ($commissionSuccessCount > 0 || $commissionFailCount > 0) {
            $msg .= "，待结算记录成功 {$commissionSuccessCount} 条，失败 {$commissionFailCount} 条";
        }
        return json(['code' => $updatedCount > 0 ? 1 : 0, 'msg' => $msg]);
    }

    private function updateAdminOrderStatusInTransaction(
        int $orderId,
        string $statusType,
        $status,
        string $productionLog = '',
        string $failureReason = '',
        bool $allowCancelledOverride = false
    ): array {
        $settlementFailed = false;
        Db::startTrans();

        try {
            $orderInfo = Db::table('order')->where('id', $orderId)->lock(true)->find();
            if (!$orderInfo) {
                Db::rollback();
                return ['success' => false, 'message' => '订单不存在'];
            }
            if (!$this->canCurrentAdminAccessOrder($orderInfo)) {
                Db::rollback();
                return ['success' => false, 'message' => '只能操作自己团队的订单', 'scope_denied' => true];
            }

            $normalizedBefore = OrderStatusService::normalizeOrder($orderInfo);
            $updateMeta = $this->buildAdminOrderStatusUpdate($statusType, $status, $normalizedBefore, $allowCancelledOverride);
            if (!$updateMeta['success']) {
                Db::rollback();
                return ['success' => false, 'message' => $updateMeta['message']];
            }

            $now = date('Y-m-d H:i:s');
            $updateData = $updateMeta['update'];
            $updateData['update_time'] = $now;

            if ($productionLog !== '' || $failureReason !== '') {
                $adminInfo = $this->getAdminInfo() ?: [];
                $operatorName = (string)($adminInfo['nickname'] ?? $adminInfo['username'] ?? '管理员');
                $operatorId = (int)($adminInfo['id'] ?? 0);
                $timeline = \app\common\helper\OrderRemarkHelper::parse((string)($orderInfo['remark'] ?? ''));

                if ($failureReason !== '') {
                    $timeline[] = [
                        'time' => $now,
                        'source' => '生产失败',
                        'type' => 'failure',
                        'failure_type' => 'production',
                        'content' => $failureReason,
                        'operator' => $operatorName,
                        'operator_id' => $operatorId,
                    ];
                }
                if ($productionLog !== '') {
                    $timeline[] = [
                        'time' => $now,
                        'source' => '生产发货',
                        'type' => 'production',
                        'content' => $productionLog,
                        'operator' => $operatorName,
                        'operator_id' => $operatorId,
                    ];
                }

                $updateData['remark'] = \app\common\helper\OrderRemarkHelper::encode($timeline);
            }

            if (($updateData['fulfillment_status'] ?? null) === OrderStatusService::FULFILLMENT_PENDING_PHOTO) {
                $updateData['photo_status'] = '3';
            }
            if ($statusType === 'activation') {
                $activationAfter = (int)($updateData['activation_status'] ?? $normalizedBefore['activation_status']);
                if ($activationAfter > OrderStatusService::ACTIVATION_NONE
                    && (int)$normalizedBefore['activation_status'] === OrderStatusService::ACTIVATION_NONE
                    && empty($orderInfo['jh_time'])) {
                    $updateData['jh_time'] = $now;
                } elseif ($activationAfter === OrderStatusService::ACTIVATION_NONE
                    && (int)$normalizedBefore['activation_status'] > OrderStatusService::ACTIVATION_NONE) {
                    $updateData['jh_time'] = null;
                }
            }

            $activationTriggeredSettlement = $statusType === 'activation'
                && (int)$normalizedBefore['activation_status'] === OrderStatusService::ACTIVATION_NONE
                && (int)($updateData['activation_status'] ?? OrderStatusService::ACTIVATION_NONE) > OrderStatusService::ACTIVATION_NONE
                && (int)($updateData['settlement_status'] ?? $normalizedBefore['settlement_status']) === OrderStatusService::SETTLEMENT_PENDING
                && (int)$normalizedBefore['settlement_status'] !== OrderStatusService::SETTLEMENT_PENDING;

            $updateResult = Db::table('order')->where('id', $orderId)->update($updateData);
            if ($updateResult === false) {
                throw new \RuntimeException('订单状态写入失败');
            }

            if ($activationTriggeredSettlement) {
                // 内部分佣事务只结束嵌套层级，最终由当前外层事务统一提交或回滚。
                $settlementResult = \app\common\helper\OrderSettlementHelper::processOrderActivation($orderId);
                if (!$settlementResult['success']) {
                    $settlementFailed = true;
                    throw new \RuntimeException('待结算记录创建失败：' . $settlementResult['message']);
                }
            }

            Db::commit();
            return [
                'success' => true,
                'message' => '状态更新成功',
                'order_before' => $orderInfo,
                'update' => $updateData,
                'activation_triggered_settlement' => $activationTriggeredSettlement,
            ];
        } catch (\Throwable $e) {
            Db::rollback();
            \think\facade\Log::error("总后台订单状态事务更新失败: ID={$orderId}, 错误: " . $e->getMessage());
            return [
                'success' => false,
                'message' => '状态更新失败：' . $e->getMessage(),
                'settlement_failed' => $settlementFailed,
            ];
        }
    }

    private function buildAdminOrderStatusUpdate(string $statusType, $status, array $order, bool $allowCancelledOverride = false): array
    {
        $status = trim((string)$status);
        $statusType = $statusType !== '' ? $statusType : 'fulfillment';
        $updates = [];

        if ($statusType === 'fulfillment') {
            if (!OrderStatusService::isValidFulfillmentStatus($status)) {
                return ['success' => false, 'message' => '订单状态值不正确'];
            }
            $updates['fulfillment_status'] = (int)$status;
        } elseif ($statusType === 'activation') {
            if (!OrderStatusService::isValidActivationStatus($status)) {
                return ['success' => false, 'message' => '激活状态值不正确'];
            }
            $updates['activation_status'] = (int)$status;
        } elseif ($statusType === 'settlement') {
            return ['success' => false, 'message' => '结算状态只能在佣金结算中修改'];
        } elseif ($statusType === 'refund') {
            if (!OrderStatusService::isValidRefundStatus($status)) {
                return ['success' => false, 'message' => '退款状态值不正确'];
            }
            $updates['refund_status'] = (int)$status;
        } else {
            return ['success' => false, 'message' => '状态类型错误'];
        }

        return ['success' => true, 'message' => '', 'update' => OrderStatusService::buildUpdate($updates, $order, $allowCancelledOverride)];
    }

    // 获取订单状态文本
    private function getOrderStatusText($status)
    {
        return OrderStatusService::summaryText(OrderStatusService::normalizeOrder((array)$status));
    }

    // 获取证件照片上传状态文本
    private function getPhotoStatusText($photoStatus, $orderStatus = null, $hasUploadedPhotos = false)
    {
        // 待传照片优先显示“待上传照片”
        if ((int)$orderStatus === OrderStatusService::FULFILLMENT_PENDING_PHOTO) {
            return '待上传照片';
        }

        // 只要订单里有照片字段，优先按“已上传”显示
        if ($hasUploadedPhotos) {
            return ((string)$photoStatus === '4' || (int)$photoStatus === 4) ? '已重新上传' : '已上传';
        }
        
        $statusMap = [
            '0' => '无需上传',
            '1' => '未上传',
            '2' => '已上传',
            '3' => '待上传照片',
            '4' => '已重新上传',
            0 => '无需上传',
            1 => '未上传',
            2 => '已上传',
            3 => '待上传照片',
            4 => '已重新上传'
        ];

        return isset($statusMap[$photoStatus]) ? $statusMap[$photoStatus] : '未知状态';
    }

    /**
     * 归一化证件照片状态
     * 0: 无需上传
     * 1: 未上传
     * 2: 已上传
     * 4: 已重新上传
     */
    private function normalizePhotoStatus($photoStatus, $orderStatus = null, $hasUploadedPhotos = false)
    {
        $status = intval($photoStatus);

        // 待传照片优先归一化为待上传(3)
        if ((int)$orderStatus === OrderStatusService::FULFILLMENT_PENDING_PHOTO) {
            return 3;
        }

        // 无需上传优先级最高
        if ($status === 0) {
            return 0;
        }

        // 已有照片，直接按已上传处理
        if ($hasUploadedPhotos) {
            return $status === 4 ? 4 : 2;
        }

        return $status > 0 ? $status : 1;
    }

    /**
     * 获取订单证件照片
     */
    public function getIdCardPhotos()
    {
        $id = input('id');

        if (empty($id)) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        try {
            $order = Db::name('order')
                ->alias('o')
                ->leftJoin('product p', 'o.product_id = p.id')
                ->field('o.order_no,o.customer_name,o.idcard,o.id_card_front,o.id_card_back,o.id_card_face,o.id_card_four,p.is_four_photo,p.four_photo_title')
                ->where('o.id', $id)
                ->find();

            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrderIds([(int)$id])) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            $order['four_photo_title'] = !empty(trim((string)($order['four_photo_title'] ?? '')))
                ? trim((string)$order['four_photo_title'])
                : '一证通查';

            return json([
                'code' => 1,
                'msg' => '获取成功',
                'data' => $order
            ]);

        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '获取失败：' . $e->getMessage()]);
        }
    }

    /**
     * 获取订单证件照片历史记录
     */
    public function getPhotoHistory()
    {
        $id = input('id/d', 0);
        if ($id <= 0) {
            return json(['code' => 0, 'msg' => '参数错误']);
        }

        try {
            $order = Db::table('order')->where('id', $id)->field('id, agent_id')->find();
            if (!$order) {
                return json(['code' => 0, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrder($order)) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            $tableExists = Db::query("SHOW TABLES LIKE 'order_photo_history'");
            if (empty($tableExists)) {
                return json(['code' => 1, 'msg' => '获取成功', 'data' => []]);
            }

            $rows = Db::name('order_photo_history')
                ->where('order_id', $id)
                ->order('id', 'desc')
                ->limit(30)
                ->select()
                ->toArray();

            foreach ($rows as &$row) {
                $photoPaths = [];
                if (!empty($row['photo_paths'])) {
                    $decoded = json_decode($row['photo_paths'], true);
                    if (is_array($decoded)) {
                        $photoPaths = $decoded;
                    }
                }
                $row['photo_paths_parsed'] = $photoPaths;
                $historyTime = $row['created_time'] ?? ($row['create_time'] ?? ($row['created_at'] ?? ''));
                $row['create_time_text'] = $this->formatOrderDateTime($historyTime);
            }
            unset($row);

            return json([
                'code' => 1,
                'msg' => '获取成功',
                'data' => $rows
            ]);
        } catch (\Exception $e) {
            return json(['code' => 0, 'msg' => '获取失败：' . $e->getMessage()]);
        }
    }

    /**
     * 重传三照接口
     */
    public function resendThreePhotos()
    {
        $params = request()->post();

        // 验证必需参数
        $requiredParams = ['orderNumber', 'picFaceUrl', 'picBackUrl', 'picHandUrl'];
        foreach ($requiredParams as $param) {
            if (empty($params[$param])) {
                return json(['code' => 1, 'msg' => "参数 {$param} 不能为空"]);
            }
        }

        try {
            // 查找订单，确定API类型
            $order = Db::name('order')
                ->where('order_no', $params['orderNumber'])
                ->whereOr('up_order_no', $params['orderNumber'])
                ->find();

            if (!$order) {
                return json(['code' => 1, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrder($order)) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            // 根据API名称调用对应的重传三照接口
            switch ($order['api_name']) {
                case '卡业联盟':
                    // 创建卡业联盟订单实例
                    $haokyOrder = new \app\api\controller\kapi\haoky\Order();

                    // 调用重传三照方法
                    $result = $haokyOrder->resendThreePhotos($params);

                    // 如果返回的是Response对象，获取其数据
                    if (method_exists($result, 'getData')) {
                        return $result;
                    } else {
                        return json($result);
                    }

                default:
                    return json(['code' => 1, 'msg' => '该订单的API类型不支持重传三照功能']);
            }

        } catch (\Exception $e) {
            return json(['code' => 1, 'msg' => '重传三照异常：' . $e->getMessage()]);
        }
    }

    /**
     * 设置订单标旗
     */
    public function setFlag()
    {
        try {
            $orderId = input('post.order_id', 0);
            $flagColor = $this->normalizeOrderFlagColor(input('post.flag_color', ''));
            $internalNote = input('post.internal_note', '');

            if (empty($orderId)) {
                return json(['code' => 1, 'msg' => '订单ID不能为空']);
            }
            if (!$this->canCurrentAdminAccessOrderIds([(int)$orderId])) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            // 验证旗帜颜色
            if (!in_array($flagColor, $this->getAllowedOrderFlagColors(), true)) {
                return json(['code' => 1, 'msg' => '无效的旗帜颜色']);
            }

            // 更新订单
            $updateData = [
                'flag_color' => $flagColor ?: null,
                'internal_note' => $internalNote
            ];

            $result = Db::name('order')
                ->where('id', $orderId)
                ->update($updateData);

            if ($result !== false) {
                // 刷新订单列表缓存版本
                $this->touchOrderListCacheVersion();
                
                return json(['code' => 0, 'msg' => '设置成功']);
            } else {
                return json(['code' => 1, 'msg' => '设置失败']);
            }

        } catch (\Exception $e) {
            return json(['code' => 1, 'msg' => '设置异常：' . $e->getMessage()]);
        }
    }

    /**
     * 获取订单标旗信息
     */
    public function getFlag()
    {
        try {
            $orderId = input('get.order_id', 0);

            if (empty($orderId)) {
                return json(['code' => 1, 'msg' => '订单ID不能为空']);
            }

            $order = Db::name('order')
                ->field('id, order_no, remark, flag_color, internal_note')
                ->where('id', $orderId)
                ->find();

            if (!$order) {
                return json(['code' => 1, 'msg' => '订单不存在']);
            }
            if (!$this->canCurrentAdminAccessOrderIds([(int)$orderId])) {
                return $this->employeeOrderScopeDeniedResponse();
            }

            // 清理非UTF-8字符
            $order = $this->cleanUtf8($order);
            $order['flag_color'] = $this->normalizeOrderFlagColor($order['flag_color'] ?? '');

            return json([
                'code' => 0,
                'msg' => '获取成功',
                'data' => $order
            ]);

        } catch (\Exception $e) {
            return json(['code' => 1, 'msg' => '获取异常：' . $e->getMessage()]);
        }
    }

    /**
     * 订单页渠道下拉：基于订单真实数据构建（包含自营子渠道）
     */
    public function getChannelOptions()
    {
        try {
            $cacheKey = 'order_channel_options_v1';
            $cached = $this->safeCacheGet($cacheKey, false);
            if ($cached !== false && is_array($cached) && isset($cached['code'])) {
                return json($cached);
            }

            $rows = Db::table('order')
                ->field('api_name,self_channel_id')
                ->group('api_name,self_channel_id')
                ->select()
                ->toArray();

            $selfChannelIds = [];
            foreach ($rows as $row) {
                $sid = intval($row['self_channel_id'] ?? 0);
                if ($sid > 0) {
                    $selfChannelIds[] = $sid;
                }
            }
            $selfChannelIds = array_values(array_unique($selfChannelIds));

            $selfChannelNames = [];
            if (!empty($selfChannelIds)) {
                try {
                    $selfChannelNames = Db::name('self_channel')
                        ->whereIn('id', $selfChannelIds)
                        ->column('name', 'id');
                } catch (\Throwable $e) {
                    $selfChannelNames = [];
                }
            }

            $options = [];
            $exists = [];
            foreach ($rows as $row) {
                $api = trim((string)($row['api_name'] ?? ''));
                $sid = intval($row['self_channel_id'] ?? 0);

                if ($sid > 0) {
                    $value = 'self:' . $sid;
                    $name = trim((string)($selfChannelNames[$sid] ?? ''));
                    $label = '自营/' . ($name !== '' ? $name : ('渠道#' . $sid));
                } else {
                    if ($api === '') {
                        continue;
                    }
                    $value = 'api:' . $api;
                    $label = $api;
                }

                if (isset($exists[$value])) {
                    continue;
                }
                $options[] = ['value' => $value, 'label' => $label];
                $exists[$value] = true;
            }

            usort($options, function ($a, $b) {
                return strcmp((string)$a['label'], (string)$b['label']);
            });

            $result = ['code' => 0, 'msg' => '获取成功', 'data' => $options];
            $this->safeCacheSet($cacheKey, $result, 300);

            return json($result);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => '获取失败：' . $e->getMessage(), 'data' => []]);
        }
    }

    /**
     * 解析渠道筛选值并写入 where
     * 支持：api_name（旧值） / api:名称 / self:ID
     */
    private function appendChannelWhere(array &$where, string $channelInput): void
    {
        $channelInput = trim((string)$channelInput);
        if ($channelInput === '') {
            return;
        }

        if (strpos($channelInput, 'self:') === 0) {
            $sid = intval(substr($channelInput, 5));
            if ($sid > 0) {
                $where[] = ['api_name', '=', '自营'];
                $where[] = ['self_channel_id', '=', $sid];
            }
            return;
        }

        if (strpos($channelInput, 'api:') === 0) {
            $apiName = trim((string)substr($channelInput, 4));
            if ($apiName !== '') {
                $where[] = ['api_name', '=', $apiName];
            }
            return;
        }

        // 兼容旧参数
        $where[] = ['api_name', '=', $channelInput];
    }

    private function buildOrderChannelUpdateFromProduct(array $order, string &$error = ''): ?array
    {
        $productId = intval($order['product_id'] ?? 0);
        if ($productId <= 0) {
            $error = '订单未绑定商品，无法同步商品渠道';
            return null;
        }

        try {
            $product = Db::name('product')
                ->where('id', $productId)
                ->field('api_name,self_channel_id,number,api_config_id')
                ->find();
        } catch (\Throwable $e) {
            $error = '读取商品渠道失败：' . $e->getMessage();
            return null;
        }

        if (!$product) {
            $error = '商品不存在，无法同步渠道';
            return null;
        }

        $apiName = trim((string)($product['api_name'] ?? ''));
        $selfChannelId = intval($product['self_channel_id'] ?? 0);
        if ($this->isSelfChannelName($apiName, $selfChannelId)) {
            return [
                'api_name' => '自营',
                'self_channel_id' => $selfChannelId,
                'api_config_id' => 0
            ];
        }

        if (trim((string)($product['number'] ?? '')) === '') {
            $error = '非自营商品缺少上游产品编码，请先在产品里配置';
            return null;
        }

        return [
            'api_name' => $apiName,
            'self_channel_id' => 0,
            'api_config_id' => intval($product['api_config_id'] ?? 0)
        ];
    }

    private function isSelfChannelName(string $apiName, int $selfChannelId = 0): bool
    {
        $apiName = trim($apiName);
        return $selfChannelId > 0 || $apiName === '' || $apiName === '自营' || strpos($apiName, '自营/') === 0;
    }

    /**
     * 渠道展示名：自营渠道显示“自营/渠道名”
     */
    private function buildChannelDisplayName(string $apiName, int $selfChannelId, array $selfChannelNames): string
    {
        $apiName = trim($apiName);
        if ($selfChannelId > 0) {
            $name = trim((string)($selfChannelNames[$selfChannelId] ?? ''));
            return '自营/' . ($name !== '' ? $name : ('渠道#' . $selfChannelId));
        }
        return $apiName !== '' ? $apiName : '未知渠道';
    }

    private function getOrderFlagColorHex($flagColor): string
    {
        $map = [
            'gray' => '#E3E0DB',
            'red' => '#F03F49',
            'yellow' => '#EBB10F',
            'green' => '#1F9750',
            'blue' => '#2873B6',
            'cyan' => '#13C2C2',
            'purple' => '#7F78A4',
            'black' => '#000000'
        ];

        $flagColor = $this->normalizeOrderFlagColor($flagColor);
        return $map[$flagColor] ?? '#d9d9d9';
    }

    private function getAllowedOrderFlagColors(): array
    {
        return ['', 'gray', 'red', 'yellow', 'green', 'blue', 'cyan', 'purple', 'black'];
    }

    private function normalizeOrderFlagColor($flagColor): string
    {
        $flagColor = strtolower(trim((string)$flagColor));
        if ($flagColor === '') {
            return '';
        }

        $aliasMap = [
            'grey' => 'gray',
            'color-gray' => 'gray',
            'color-red' => 'red',
            'color-yellow' => 'yellow',
            'color-green' => 'green',
            'color-blue' => 'blue',
            'color-cyan' => 'cyan',
            'color-purple' => 'purple',
            'color-black' => 'black',
            '#e3e0db' => 'gray',
            '#f03f49' => 'red',
            '#ebb10f' => 'yellow',
            '#1f9750' => 'green',
            '#2873b6' => 'blue',
            '#13c2c2' => 'cyan',
            '#7f78a4' => 'purple',
            '#000000' => 'black'
        ];

        return $aliasMap[$flagColor] ?? $flagColor;
    }

    private function buildBlacklistLookup(array $orders): array
    {
        $lookup = [
            'enabled' => false,
            'phones' => [],
            'idcards' => []
        ];

        try {
            $config = BlacklistService::getConfig();
            if (empty($config['is_enabled'])) {
                return $lookup;
            }

            $phones = [];
            $idcards = [];
            foreach ($orders as $order) {
                $phone = trim((string)($order['phone'] ?? ''));
                $idcard = trim((string)($order['idcard'] ?? ''));

                if (!empty($config['check_mobile']) && $phone !== '') {
                    $phones[$phone] = true;
                }
                if (!empty($config['check_id_card']) && $idcard !== '') {
                    $idcards[$idcard] = true;
                }
            }

            $phones = array_keys($phones);
            $idcards = array_keys($idcards);
            if (empty($phones) && empty($idcards)) {
                return $lookup;
            }

            $rows = Db::name('blacklist')
                ->field('mobile,id_card')
                ->where('status', 1)
                ->where(function ($query) use ($phones, $idcards) {
                    $hasCondition = false;
                    if (!empty($phones)) {
                        $query->whereIn('mobile', $phones);
                        $hasCondition = true;
                    }
                    if (!empty($idcards)) {
                        if ($hasCondition) {
                            $query->whereOr('id_card', 'in', $idcards);
                        } else {
                            $query->whereIn('id_card', $idcards);
                        }
                    }
                })
                ->select()
                ->toArray();

            foreach ($rows as $row) {
                $phone = trim((string)($row['mobile'] ?? ''));
                $idcard = trim((string)($row['id_card'] ?? ''));
                if ($phone !== '') {
                    $lookup['phones'][$phone] = true;
                }
                if ($idcard !== '') {
                    $lookup['idcards'][$idcard] = true;
                }
            }

            $lookup['enabled'] = true;
        } catch (\Throwable $e) {
            $lookup['enabled'] = false;
        }

        return $lookup;
    }

    private function isOrderBlacklisted(array $order, array $lookup): bool
    {
        if (empty($lookup['enabled'])) {
            return false;
        }

        $phone = trim((string)($order['phone'] ?? ''));
        if ($phone !== '' && isset($lookup['phones'][$phone])) {
            return true;
        }

        $idcard = trim((string)($order['idcard'] ?? ''));
        return $idcard !== '' && isset($lookup['idcards'][$idcard]);
    }

    private function formatIdcardProfileDisplay($gender, $age): string
    {
        $gender = trim((string)$gender);
        $age = intval($age);

        $parts = [];
        if ($gender !== '') {
            $parts[] = $gender;
        }
        if ($age > 0) {
            $parts[] = $age . '岁';
        }

        return empty($parts) ? '-' : implode(' ', $parts);
    }

    private function formatAgentMobileForDisplay($mobile): string
    {
        $mobile = trim((string)$mobile);
        if ($mobile === '' || strpos($mobile, 'U') === 0) {
            return '';
        }
        return $mobile;
    }

    private function buildOrderAgentEmployeeOwnerMap(array $agentIds): array
    {
        $agentIds = array_values(array_unique(array_filter(array_map('intval', $agentIds))));
        if (empty($agentIds)) {
            return [];
        }

        try {
            $adminEmployeeService = new AdminEmployeeService();
            $ownerMap = [];
            foreach ($agentIds as $agentId) {
                $owner = $adminEmployeeService->getOwnerContextByAgentId($agentId);
                if (!empty($owner)) {
                    $ownerMap[$agentId] = $owner;
                }
            }

            return $ownerMap;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getCachedAdminOrderListCount(array $where, $cacheVersion, $forceRefresh = false, bool $selfOnly = false, bool $strictPaymentScope = false, string $paymentScope = 'normal'): int
    {
        $countCacheKey = 'order_list_count_v1_' . intval($cacheVersion) . '_' . ($selfOnly ? 'self_' : '') . ($strictPaymentScope ? 'strict_' : '') . md5(json_encode($where, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '|' . $paymentScope);
        if (!$forceRefresh) {
            $cached = $this->safeCacheGet($countCacheKey, null);
            if ($cached !== null && $cached !== false) {
                return intval($cached);
            }
        }

        $countQuery = Db::table('order')->where($where);
        if ($selfOnly) {
            $this->applySelfOrderWhere($countQuery);
        }
        if ($strictPaymentScope && $paymentScope === 'normal') {
            $this->applyAdminOrderProductionPaymentScopeWhere($countQuery);
        }
        if ($paymentScope === 'settlement_payable') {
            $this->applyAdminOrderSettlementPayableScopeWhere($countQuery);
        }
        if ($paymentScope === 'settlement_preview') {
            $this->applyAdminOrderSettlementPreviewScopeWhere($countQuery);
        }
        $count = intval($countQuery->count());
        $this->safeCacheSet($countCacheKey, $count, 60);
        return $count;
    }

    private function getAdminOrderStatusCounts(array $where, $cacheVersion, $forceRefresh = false, bool $selfOnly = false, bool $strictPaymentScope = false, string $paymentScope = 'normal', string $currentOrderStatus = ''): array
    {
        $countWhere = $where;
        $cacheKey = 'photo_status_counts_v1_' . intval($cacheVersion) . '_' . ($selfOnly ? 'self_' : '') . ($strictPaymentScope ? 'strict_' : '') . md5(json_encode($countWhere, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '|' . $paymentScope);
        if (!$forceRefresh) {
            $cached = $this->safeCacheGet($cacheKey, null);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $query = Db::table('order')->where($countWhere);
        if ($selfOnly) {
            $this->applySelfOrderWhere($query);
        }
        if ($strictPaymentScope && $paymentScope === 'normal') {
            $this->applyAdminOrderProductionPaymentScopeWhere($query);
        }
        if ($paymentScope === 'settlement_payable') {
            $this->applyAdminOrderSettlementPayableScopeWhere($query);
        }
        if ($paymentScope === 'settlement_preview') {
            $this->applyAdminOrderSettlementPreviewScopeWhere($query);
        }

        $rows = $query
            ->where('fulfillment_status', 'in', [
                OrderStatusService::FULFILLMENT_PENDING_PHOTO,
                OrderStatusService::FULFILLMENT_PHOTO_REVIEW
            ])
            ->field('fulfillment_status, COUNT(*) as total')
            ->group('fulfillment_status')
            ->select()
            ->toArray();

        $counts = [
            'pending_photo' => 0,
            'new_photo_review' => 0
        ];
        foreach ($rows as $row) {
            $total = intval($row['total'] ?? 0);
            if ((int)($row['fulfillment_status'] ?? -1) === OrderStatusService::FULFILLMENT_PENDING_PHOTO) {
                $counts['pending_photo'] += $total;
            }
            if ((int)($row['fulfillment_status'] ?? -1) === OrderStatusService::FULFILLMENT_PHOTO_REVIEW) {
                $counts['new_photo_review'] += $total;
            }
        }

        $this->safeCacheSet($cacheKey, $counts, 60);
        return $counts;
    }

    private function removeWhereCondition(array $where, string $field, string $operator = '='): array
    {
        return array_values(array_filter($where, function ($condition) use ($field, $operator) {
            if (!is_array($condition) || count($condition) < 2) {
                return true;
            }
            return !((string)$condition[0] === $field && strtolower((string)$condition[1]) === strtolower($operator));
        }));
    }

    private function applySelfOrderWhere($query): void
    {
        $query->where(function ($subQuery) {
            $subQuery->where('api_name', '=', '自营')->whereOr('self_channel_id', '>', 0);
        });
    }

    private function applyAdminOrderProductionPaymentScopeWhere($query): void
    {
        $query->where(function ($subQuery) {
            $subQuery->whereNull('card_type')
                ->whereOr('card_type', '=', '')
                ->whereOr('card_type', '=', 0)
                ->whereOr(function ($payQuery) {
                    $payQuery->where('card_type', '=', 1)
                        ->where('pay_status', 'in', [1, 2, 3]);
                });
        });
    }

    private function applyAdminOrderSettlementPayableScopeWhere($query): void
    {
        $query->where(function ($subQuery) {
            $subQuery->whereNull('card_type')
                ->whereOr('card_type', '=', '')
                ->whereOr('card_type', '=', 0)
                ->whereOr(function ($payQuery) {
                    $payQuery->where('card_type', '=', 1)
                        ->where('pay_status', '=', 1);
                });
        });
    }

    private function applyAdminOrderSettlementPreviewScopeWhere($query): void
    {
        $query->where(function ($subQuery) {
            $subQuery->whereNull('card_type')
                ->whereOr('card_type', '=', '')
                ->whereOr('card_type', '=', 0)
                ->whereOr(function ($payQuery) {
                    $payQuery->where('card_type', '=', 1)
                        ->where('pay_status', 'in', [1, 2, 3]);
                });
        });
    }

    private function getCurrentEmployeeScopedAgentIds(): ?array
    {
        $adminId = (int)$this->getAdminId();
        if ($adminId <= 0) {
            return [];
        }
        if (AuthService::isSuperAdmin($adminId) || $this->isAuthorizedProductionPageRequest()) {
            return null;
        }

        $adminEmployeeService = new AdminEmployeeService();
        return $adminEmployeeService->getScopedAgentIdsForAdmin($adminId, false);
    }

    private function isProductionPageRequest(): bool
    {
        return trim((string)input('source', '')) === 'production';
    }
    private function isAuthorizedProductionPageRequest(): bool
    {
        return $this->isProductionPageRequest()
            && AuthService::checkPermission('production:list');
    }

    private function appendCurrentEmployeeOrderScopeWhere(array &$where): ?array
    {
        $scopedAgentIds = $this->getCurrentEmployeeScopedAgentIds();
        if ($scopedAgentIds === null) {
            return null;
        }
        if (empty($scopedAgentIds)) {
            $where[] = ['agent_id', '=', -1];
            return [
                'code' => 0,
                'msg' => '',
                'count' => 0,
                'status_counts' => [],
                'data' => [],
                'from_cache' => false,
            ];
        }
        $where[] = ['agent_id', 'in', $scopedAgentIds];
        return null;
    }

    private function canCurrentAdminAccessOrderAgent(int $agentId): bool
    {
        if ($agentId <= 0) {
            return false;
        }
        $scopedAgentIds = $this->getCurrentEmployeeScopedAgentIds();
        if ($scopedAgentIds === null) {
            return true;
        }
        return in_array($agentId, $scopedAgentIds, true);
    }

    private function canCurrentAdminAccessOrder(array $order): bool
    {
        return $this->canCurrentAdminAccessOrderAgent((int)($order['agent_id'] ?? 0));
    }

    private function canCurrentAdminAccessOrderIds(array $orderIds): bool
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (empty($orderIds)) {
            return false;
        }
        $scopedAgentIds = $this->getCurrentEmployeeScopedAgentIds();
        if ($scopedAgentIds === null) {
            return true;
        }
        if (empty($scopedAgentIds)) {
            return false;
        }

        $count = (int)Db::table('order')
            ->whereIn('id', $orderIds)
            ->whereIn('agent_id', $scopedAgentIds)
            ->count();
        return $count === count($orderIds);
    }

    private function employeeOrderScopeDeniedResponse()
    {
        return json(['code' => 0, 'msg' => '只能查看和操作自己团队的订单']);
    }

    private function appendProductKeywordWhere(array &$where, string $productKeyword): void
    {
        $productKeyword = trim((string)$productKeyword);
        if ($productKeyword === '') {
            return;
        }

        $productIds = [];
        try {
            $numberProductIds = Db::name('product')
                ->whereLike('number', '%' . $productKeyword . '%')
                ->column('id');
            $nameProductIds = Db::name('product')
                ->whereLike('name', '%' . $productKeyword . '%')
                ->column('id');
            $productIds = array_merge((array)$numberProductIds, (array)$nameProductIds);
            if (is_numeric($productKeyword)) {
                $idProductIds = Db::name('product')
                    ->whereLike('id', '%' . $productKeyword . '%')
                    ->column('id');
                $productIds = array_merge($productIds, (array)$idProductIds);
            }
        } catch (\Throwable $e) {
            $productIds = [];
        }

        $productIds = array_values(array_unique(array_filter(array_map('intval', (array)$productIds))));
        if (empty($productIds)) {
            $where[] = ['product_name|product_id', 'like', '%' . $productKeyword . '%'];
            return;
        }

        $where[] = ['product_id', 'in', $productIds];
    }

    private function appendProductCodeWhere(array &$where, string $productCode): void
    {
        $productCode = trim((string)$productCode);
        if ($productCode === '') {
            return;
        }

        try {
            $productIds = Db::name('product')
                ->whereLike('number', '%' . $productCode . '%')
                ->column('id');
            $productIds = array_values(array_unique(array_filter(array_map('intval', (array)$productIds))));
            if (empty($productIds)) {
                $where[] = ['product_id', '=', -1];
                return;
            }
            $where[] = ['product_id', 'in', $productIds];
        } catch (\Throwable $e) {
            $where[] = ['product_id', '=', -1];
        }
    }

    private function appendProductionStatusWhere(array &$where, string $shippingStatus, string $activationStatus): void
    {
        if ($shippingStatus === 'shipped') {
            $where[] = ['fulfillment_status', '=', OrderStatusService::FULFILLMENT_SHIPPED];
        } elseif ($shippingStatus === 'unshipped') {
            $where[] = ['fulfillment_status', '<>', OrderStatusService::FULFILLMENT_SHIPPED];
        }

        if ($activationStatus === 'activated_recharged') {
            $where[] = ['activation_status', '=', OrderStatusService::ACTIVATION_ACTIVATED_RECHARGED];
        } elseif ($activationStatus === 'activated') {
            $where[] = ['activation_status', 'in', [OrderStatusService::ACTIVATION_ACTIVATED, OrderStatusService::ACTIVATION_ACTIVATED_RECHARGED]];
        } elseif ($activationStatus === 'not_activated') {
            $where[] = ['activation_status', '=', OrderStatusService::ACTIVATION_NONE];
        }
    }

    private function appendNewOrderStatusWhere(array &$where, string $fulfillmentStatus, string $activationStatus, string $settlementStatus, string $refundStatus): void
    {
        if ($fulfillmentStatus !== '') {
            $where[] = ['fulfillment_status', '=', (int)$fulfillmentStatus];
        }
        if ($this->isProductionPageRequest()) {
            $where[] = ['fulfillment_status', 'not in', [
                OrderStatusService::FULFILLMENT_PENDING_PAYMENT,
                OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED,
            ]];
        }
        if ($activationStatus !== '') {
            $where[] = ['activation_status', '=', (int)$activationStatus];
        }
        if ($settlementStatus !== '') {
            $where[] = ['settlement_status', '=', (int)$settlementStatus];
        }
        if ($refundStatus !== '') {
            $where[] = ['refund_status', '=', (int)$refundStatus];
        }
    }

    private function appendAgentInfoWhere(array &$where, string $agentInfo): void
    {
        $agentInfo = trim((string)$agentInfo);
        if ($agentInfo === '') {
            return;
        }

        $agentIds = [];
        if (ctype_digit($agentInfo)) {
            $agentIds[] = intval($agentInfo);
        }

        try {
            $matchedIds = Db::name('agents')
                ->whereLike('username|real_name|mobile', '%' . $agentInfo . '%')
                ->column('id');
            $agentIds = array_merge($agentIds, array_map('intval', (array)$matchedIds));
        } catch (\Throwable $e) {
            // 代理表查询失败时，仍保留按订单代理ID查询。
        }

        $agentIds = array_values(array_unique(array_filter($agentIds)));
        if (empty($agentIds)) {
            $where[] = ['agent_id', '=', -1];
            return;
        }

        $where[] = ['agent_id', 'in', $agentIds];
    }

    private function appendTopAgentTeamWhere(array &$where, string $topAgentId): void
    {
        $topAgentId = trim((string)$topAgentId);
        if ($topAgentId === '') {
            return;
        }

        if (!ctype_digit($topAgentId) || (int)$topAgentId <= 0) {
            $where[] = ['agent_id', '=', -1];
            return;
        }

        $rootId = (int)$topAgentId;
        $agentIds = [$rootId];
        $visited = [$rootId => true];
        $pending = [$rootId];

        try {
            while (!empty($pending)) {
                $children = Db::name('agents')->whereIn('parent_id', $pending)->column('id') ?: [];
                $next = [];
                foreach ((array)$children as $childId) {
                    $childId = (int)$childId;
                    if ($childId <= 0 || isset($visited[$childId])) {
                        continue;
                    }
                    $visited[$childId] = true;
                    $agentIds[] = $childId;
                    $next[] = $childId;
                }
                $pending = $next;
            }
        } catch (\Throwable $e) {
            $where[] = ['agent_id', '=', -1];
            return;
        }

        $where[] = ['agent_id', 'in', array_values(array_unique($agentIds))];
    }

    private function buildOrderTopAgentMap(array $agents): array
    {
        if (empty($agents)) {
            return [];
        }

        $agentMap = [];
        foreach ($agents as $agent) {
            $agentId = (int)($agent['id'] ?? 0);
            if ($agentId > 0) {
                $agentMap[$agentId] = $agent;
            }
        }

        $pendingParentIds = array_values(array_unique(array_filter(array_map(function ($agent) {
            return (int)($agent['parent_id'] ?? 0);
        }, $agentMap))));

        try {
            while (!empty($pendingParentIds)) {
                $missingParentIds = array_values(array_filter($pendingParentIds, function ($parentId) use ($agentMap) {
                    return $parentId > 0 && !isset($agentMap[$parentId]);
                }));
                if (empty($missingParentIds)) {
                    break;
                }

                $parentRows = Db::name('agents')
                    ->field('id,parent_id,real_name,username,mobile')
                    ->whereIn('id', $missingParentIds)
                    ->select()
                    ->toArray();
                if (empty($parentRows)) {
                    break;
                }

                $pendingParentIds = [];
                foreach ($parentRows as $parent) {
                    $parentId = (int)($parent['id'] ?? 0);
                    if ($parentId <= 0) {
                        continue;
                    }
                    $agentMap[$parentId] = $parent;
                    $nextParentId = (int)($parent['parent_id'] ?? 0);
                    if ($nextParentId > 0 && !isset($agentMap[$nextParentId])) {
                        $pendingParentIds[] = $nextParentId;
                    }
                }
                $pendingParentIds = array_values(array_unique($pendingParentIds));
            }
        } catch (\Throwable $e) {
            return [];
        }

        $topAgentMap = [];
        foreach ($agents as $agent) {
            $agentId = (int)($agent['id'] ?? 0);
            if ($agentId <= 0) {
                continue;
            }

            $current = $agent;
            $visited = [];
            while (!empty($current)) {
                $currentId = (int)($current['id'] ?? 0);
                if ($currentId <= 0 || isset($visited[$currentId])) {
                    break;
                }
                $visited[$currentId] = true;
                $parentId = (int)($current['parent_id'] ?? 0);
                if ($parentId <= 0 || !isset($agentMap[$parentId])) {
                    break;
                }
                $current = $agentMap[$parentId];
            }

            $topAgentMap[$agentId] = $current;
        }

        return $topAgentMap;
    }

    private function hasAdminOrderExplicitSearch(
        string $orderNo,
        string $batchOrderNos,
        string $customerInfo,
        string $productionInfo,
        string $productName,
        string $partnerOrderNo = '',
        string $fulfillmentStatus = '',
        string $activationStatus = '',
        string $settlementStatus = '',
        string $refundStatus = ''
    ): bool
    {
        return $orderNo !== ''
            || $batchOrderNos !== ''
            || $customerInfo !== ''
            || $productionInfo !== ''
            || $productName !== ''
            || $partnerOrderNo !== ''
            || $fulfillmentStatus !== ''
            || $activationStatus !== ''
            || $settlementStatus !== ''
            || $refundStatus !== '';
    }

    private function appendAdminPayStatusWhere(array &$where, $payStatus): void
    {
        $payStatus = trim((string)$payStatus);
        if ($payStatus === '') {
            return;
        }

        if (strpos($payStatus, ',') !== false) {
            $values = array_values(array_filter(array_map('trim', explode(',', $payStatus)), function ($value) {
                return $value !== '';
            }));
            if (!empty($values)) {
                $where[] = ['pay_status', 'in', $values];
            }
            return;
        }

        $where[] = ['pay_status', '=', $payStatus];
    }

    private function appendAdminOrderPaymentScopeWhere(array &$where, string $paymentScope, $payStatus = '', bool $hasExplicitSearch = false, bool $strictPaymentScope = false): void
    {
        if ($paymentScope === '' || $payStatus !== '') {
            return;
        }

        if ($paymentScope === 'settlement_payable' || $paymentScope === 'settlement_preview') {
            $where[] = ['fulfillment_status', 'not in', [OrderStatusService::FULFILLMENT_PENDING_PAYMENT, OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED]];
            return;
        }

        if ($paymentScope === 'normal' && $hasExplicitSearch && !$strictPaymentScope) {
            return;
        }

        if ($paymentScope === 'pending_payment') {
            $where[] = ['card_type', '=', 1];
            $where[] = ['pay_status', '=', 0];
            $where[] = ['fulfillment_status', '=', OrderStatusService::FULFILLMENT_PENDING_PAYMENT];
            return;
        }

        if ($paymentScope === 'payment_expired') {
            $where[] = ['card_type', '=', 1];
            $where[] = ['pay_status', '=', 0];
            $where[] = ['fulfillment_status', '=', OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED];
            return;
        }

        if ($paymentScope === 'free') {
            $where[] = ['card_type', 'in', [0, '', null]];
            $where[] = ['fulfillment_status', 'not in', [OrderStatusService::FULFILLMENT_PENDING_PAYMENT, OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED]];
            return;
        }

        if ($paymentScope === 'normal') {
            $where[] = ['fulfillment_status', 'not in', [OrderStatusService::FULFILLMENT_PENDING_PAYMENT, OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED]];
        }
    }

    private function extractProvinceCached($value, array &$cache): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }

        if (!isset($cache[$value])) {
            $cache[$value] = OrderSecurityService::extractProvince($value);
        }

        return $cache[$value];
    }

    /**
     * 获取订单列表缓存版本号（用于精准失效）
     */
    private function getOrderListCacheVersion(): int
    {
        $key = 'order_list_cache_version';
        $version = $this->safeCacheGet($key);
        if (!$version) {
            $version = time();
            $this->safeCacheSet($key, $version, 0);
        }
        return (int)$version;
    }

    /**
     * 刷新订单列表缓存版本号
     */
    private function touchOrderListCacheVersion(): void
    {
        $this->safeCacheSet('order_list_cache_version', time(), 0);
        try {
            Cache::delete('order_channel_options_v1');
        } catch (\Throwable $e) {
        }
    }

    /**
     * 清理非UTF-8字符，确保JSON编码成功
     * @param mixed $data 要清理的数据
     * @return mixed 清理后的数据
     */
    private function cleanUtf8($data)
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->cleanUtf8($value);
            }
            return $data;
        }
        
        if (is_string($data)) {
            // 移除非UTF-8字符
            $data = mb_convert_encoding($data, 'UTF-8', 'UTF-8');
            // 替换无效的UTF-8序列
            $data = htmlspecialchars_decode(htmlspecialchars($data, ENT_SUBSTITUTE, 'UTF-8'));
            return $data;
        }
        
        return $data;
    }
    
    /**
     * 恢复号码状态为未使用
     */
    private function recoverNumberStatus($phoneNumber, $orderId)
    {
        try {
            \think\facade\Log::info('Order.recoverNumberStatus: 开始恢复号码状态', [
                'phone_number' => $phoneNumber,
                'order_id' => $orderId
            ]);
            
            $result = Db::table('available_numbers')
                ->where('number', $phoneNumber)
                ->where('is_used', 1) // 确保号码当前是已使用状态
                ->update([
                    'is_used' => 0,
                    'agent_id' => null, // 清空代理ID
                    'updated_time' => time()
                ]);
                
            \think\facade\Log::info('Order.recoverNumberStatus: 号码状态恢复完成', [
                'phone_number' => $phoneNumber,
                'order_id' => $orderId,
                'affected_rows' => $result
            ]);
            
            return $result;
        } catch (\Exception $e) {
            \think\facade\Log::error('Order.recoverNumberStatus: 恢复号码状态失败', [
                'phone_number' => $phoneNumber,
                'order_id' => $orderId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
}
