<?php

namespace app\common\service;

use app\common\service\payment\PaymentManager;
use app\common\service\payment\PaymentConfigService;
use think\facade\Cache;
use think\facade\Db;

class AgentGroupAccessService
{
    public const UNAVAILABLE = '该商品暂不可办理';
    private const CHECKOUT_TTL = 1800;
    private static bool $ready = false;

    public static function ensureSchema(): void
    {
        if (self::$ready) {
            return;
        }
        if (Db::query("SHOW TABLES LIKE 'agent_group_offers'") && Db::query("SHOW TABLES LIKE 'agent_group_purchases'")) {
            self::$ready = true;
            return;
        }
        Db::execute("CREATE TABLE IF NOT EXISTS agent_group_offers (
            group_id int unsigned PRIMARY KEY,
            price decimal(10,2) NOT NULL,
            duration_days int unsigned NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        Db::execute("CREATE TABLE IF NOT EXISTS agent_group_purchases (
            id bigint unsigned AUTO_INCREMENT PRIMARY KEY,
            order_no varchar(48) NOT NULL UNIQUE,
            agent_id int unsigned NOT NULL,
            group_id int unsigned NOT NULL,
            amount decimal(10,2) NOT NULL,
            duration_days int unsigned NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            expires_at int unsigned NOT NULL DEFAULT 0,
            created_at int unsigned NOT NULL,
            paid_at int unsigned NOT NULL DEFAULT 0,
            revoked_at int unsigned NOT NULL DEFAULT 0,
            INDEX idx_agent_group (agent_id, group_id, status, expires_at),
            INDEX idx_group (group_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$ready = true;
    }

    public static function ids($value): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$value)), static fn ($id) => $id > 0)));
    }

    public static function effectiveGroups(int $agentId, int $mainGroupId = 0): array
    {
        if ($agentId <= 0) {
            return [];
        }
        $ids = self::activePurchasesQuery()->where('p.agent_id', $agentId)
            ->column('p.group_id');
        return array_values(array_unique(array_filter(array_merge([$mainGroupId], array_map('intval', $ids)))));
    }

    public static function activePaidGroupsByAgent(array $agentIds): array
    {
        if (!$agentIds) {
            return [];
        }
        $groups = [];
        $rows = self::activePurchasesQuery()->whereIn('p.agent_id', $agentIds)
            ->field('p.agent_id,g.id,g.name')->distinct(true)->order('g.id', 'asc')->select();
        foreach ($rows as $row) {
            $groups[(int)$row['agent_id']][] = ['id' => (int)$row['id'], 'name' => $row['name']];
        }
        return $groups;
    }

    private static function activePurchasesQuery()
    {
        self::ensureSchema();
        return Db::name('agent_group_purchases')->alias('p')
            ->join('agent_groups g', 'g.id = p.group_id AND g.status = 1')
            // 订单号是系统生成的 ASCII 标识，但线上历史表的排序规则不一致
            // （utf8mb4_general_ci / utf8mb4_0900_ai_ci）。用二进制比较避免
            // MySQL 8 在关联时抛出 Illegal mix of collations。
            ->join('payment_records r', 'BINARY r.order_no = BINARY p.order_no AND r.pay_status = 1')
            ->where('p.status', 'paid')
            ->whereRaw('(p.expires_at = 0 OR p.expires_at > ?)', [time()]);
    }

    public static function visibilitySql(string $field, array $groupIds): string
    {
        $parts = ["COALESCE(TRIM({$field}), '') = ''"];
        foreach ($groupIds as $id) {
            $parts[] = 'FIND_IN_SET(' . (int)$id . ", {$field})";
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    public static function canSee(array $product, int $agentId, int $mainGroupId, array $blockedGroups): bool
    {
        if (array_intersect(self::ids($product['blocked_group_ids'] ?? ''), $blockedGroups)) {
            return false;
        }
        $visible = trim((string)($product['visible_group_ids'] ?? ''));
        return $visible === '' || (bool)array_intersect(self::ids($visible), self::effectiveGroups($agentId, $mainGroupId));
    }

    public static function offers(): array
    {
        self::ensureSchema();
        return Db::name('agent_group_offers')->alias('o')
            ->join('agent_groups g', 'g.id = o.group_id AND g.status = 1')
            ->field('o.group_id,g.name,g.description,o.price,o.duration_days')->order('g.sort,g.id')->select()->toArray();
    }

    private static function lockedProductQuery(array $groups, array $offerIds, array $blockedGroups, array $blockedProducts)
    {
        $query = Db::name('product')->where('status', 1)
            ->whereRaw('NOT ' . self::visibilitySql('visible_group_ids', $groups))
            ->whereRaw(self::visibilitySql('visible_group_ids', $offerIds))
            ->whereRaw('(category_id = 0 OR category_id IS NULL OR category_id IN (SELECT id FROM product_categories WHERE status = 1))');
        foreach ($blockedGroups as $id) {
            $query->whereRaw('NOT COALESCE(FIND_IN_SET(?, blocked_group_ids), 0)', [(int)$id]);
        }
        if ($blockedProducts) {
            $query->whereNotIn('id', $blockedProducts);
        }
        return $query;
    }

    public static function lockedCards(
        int $agentId, int $mainGroupId, array $blockedGroups, array $blockedProducts,
        string $keyword = '', int $productId = 0, string $filterSql = '', array $filterParams = []
    ): array
    {
        $offers = self::offers();
        if (!$offers) {
            return [];
        }
        $groups = self::effectiveGroups($agentId, $mainGroupId);
        $query = self::lockedProductQuery($groups, array_column($offers, 'group_id'), $blockedGroups, $blockedProducts);
        $relatedQuery = $productId === 0 && ($keyword !== '' || $filterSql !== '') ? clone $query : null;
        if ($keyword !== '') {
            $query->where('name', 'like', '%' . $keyword . '%');
        }
        if ($filterSql !== '') {
            $query->whereRaw($filterSql, $filterParams);
        }
        if ($productId > 0) {
            $query->where('id', $productId);
        }
        $products = $query->field('id,name,product_image,visible_group_ids')->order('id desc')->select()->toArray();
        if ($products && $productId === 0) {
            // Count outside the current list filters, but keep the same access rules.
            $groupSets = $relatedQuery ? $relatedQuery->column('visible_group_ids') : array_column($products, 'visible_group_ids');
            $counts = [];
            foreach ($groupSets as $groupSet) {
                foreach (self::ids($groupSet) as $id) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }
            foreach ($offers as &$offer) {
                $offer['related_product_count'] = max(0, ($counts[(int)$offer['group_id']] ?? 0) - 1);
            }
            unset($offer);
        }
        foreach ($products as &$product) {
            $ids = self::ids($product['visible_group_ids']);
            $product['unlock_offers'] = array_values(array_filter($offers, static fn ($offer) => in_array((int)$offer['group_id'], $ids, true)));
            unset($product['visible_group_ids']);
        }
        return $products;
    }

    public static function isPurchase(string $orderNo): bool
    {
        return preg_match('/^PG[A-F0-9]{24}$/D', $orderNo) === 1;
    }

    public static function assertOfferAvailable(int $agentId, int $groupId, int $productId): void
    {
        self::offerProductQuery($agentId, $groupId, $productId);
    }

    public static function relatedProducts(int $agentId, int $groupId, int $productId): array
    {
        return self::offerProductQuery($agentId, $groupId, $productId)
            ->where('id', '<>', $productId)->field('id,name,product_image')->order('id', 'desc')->select()->toArray();
    }

    private static function offerProductQuery(int $agentId, int $groupId, int $productId)
    {
        if ($agentId <= 0 || $groupId <= 0 || $productId <= 0
            || !in_array($groupId, array_map('intval', array_column(self::offers(), 'group_id')), true)) {
            throw new \RuntimeException('当前解锁方案不可用，请刷新产品列表');
        }
        $agent = Db::name('agents')->where('id', $agentId)->where('status', 1)->field('id,group_id,parent_id')->find();
        if (!$agent) {
            throw new \RuntimeException('当前解锁方案不可用，请刷新产品列表');
        }
        $blockedGroups = [];
        $ancestors = [];
        $current = $agent;
        while ($current && !isset($ancestors[(int)$current['id']])) {
            $ancestors[(int)$current['id']] = true;
            $blockedGroups[] = (int)$current['group_id'];
            $current = (int)$current['parent_id'] > 0
                ? Db::name('agents')->where('id', $current['parent_id'])->field('id,group_id,parent_id')->find()
                : null;
        }
        unset($ancestors[$agentId]);
        $blockedProducts = $ancestors && Db::query("SHOW TABLES LIKE 'agent_product_block'")
            ? Db::name('agent_product_block')->whereIn('agent_id', array_keys($ancestors))->where('block_sub_agent', 1)->column('product_id')
            : [];
        $groups = self::effectiveGroups($agentId, (int)$agent['group_id']);
        $query = self::lockedProductQuery($groups, [$groupId], $blockedGroups, $blockedProducts);
        if (!(clone $query)->where('id', $productId)->value('id')) {
            throw new \RuntimeException('当前解锁方案不可用，请刷新产品列表');
        }
        return $query;
    }

    public static function createPayment(int $agentId, int $groupId, string $method, string $env, string $expectedPrice, string $openid = '', string $returnUrl = ''): array
    {
        self::ensureSchema();
        $methods = ContractSignService::getEnabledPaymentTypes();
        if (!isset($methods[$method])) {
            throw new \RuntimeException('当前支付方式不可用');
        }

        // Serialize checkout requests without holding a row lock during the gateway call.
        $connection = Db::connect();
        $lockName = 'group_checkout_' . $agentId . '_' . $groupId;
        $locked = $connection->query('SELECT GET_LOCK(?, 5) AS acquired', [$lockName]);
        if ((int)($locked[0]['acquired'] ?? 0) !== 1) {
            throw new \RuntimeException('正在处理支付请求，请稍后重试');
        }
        try {
            return self::prepareCheckout($agentId, $groupId, $method, $env, $expectedPrice, $openid, $returnUrl);
        } finally {
            $connection->query('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    private static function prepareCheckout(int $agentId, int $groupId, string $method, string $env, string $expectedPrice, string $openid, string $returnUrl): array
    {
        $channel = strpos($method, 'epay_') === 0 ? 'epay' : $method;
        $mode = '';
        if ($channel === 'wechat') {
            if ($env === 'mobile_qr') {
                if (!PaymentConfigService::isWechatPayModeEnabled('NATIVE')) {
                    throw new \RuntimeException('暂未开通微信扫码支付，请在微信内支付或选择其他方式');
                }
                $mode = 'NATIVE';
            } else {
                $mode = PaymentConfigService::resolveWechatPayMode($env);
            }
            if ($mode === 'JSAPI' && $openid === '') {
                throw new \RuntimeException('请先完成微信支付授权');
            }
        } elseif ($channel === 'alipay' && $env === 'mobile_qr') {
            $mode = 'FACE';
        }
        $purchase = Db::transaction(function () use ($agentId, $groupId, $expectedPrice) {
            $agent = Db::name('agents')->where('id', $agentId)->lock(true)->find();
            $group = Db::name('agent_groups')->where('id', $groupId)->where('status', 1)->find();
            $offer = Db::name('agent_group_offers')->where('group_id', $groupId)->find();
            if (!$agent || (int)$agent['status'] !== 1 || !$group || !$offer || (float)$offer['price'] <= 0) {
                throw new \RuntimeException('该产品暂不可解锁');
            }
            if (in_array($groupId, self::effectiveGroups($agentId, (int)($agent['group_id'] ?? 0)), true)) {
                throw new \RuntimeException('产品已解锁，请刷新产品列表');
            }
            if ($expectedPrice !== number_format((float)$offer['price'], 2, '.', '')) {
                throw new \RuntimeException('解锁费用已变化，请刷新产品列表');
            }
            $pending = Db::name('agent_group_purchases')->where('agent_id', $agentId)->where('group_id', $groupId)
                ->where('status', 'pending')->where('created_at', '>', time() - self::CHECKOUT_TTL)->order('id', 'desc')->find();
            if ($pending) {
                if ((string)$pending['amount'] !== (string)$offer['price']
                    || (int)$pending['duration_days'] !== (int)$offer['duration_days']) {
                    throw new \RuntimeException('解锁费用或有效期已调整，请在原待支付订单过期后重试');
                }
                return $pending + ['name' => $group['name']];
            }
            $row = [
                'order_no' => 'PG' . strtoupper(bin2hex(random_bytes(12))),
                'agent_id' => $agentId, 'group_id' => $groupId, 'amount' => $offer['price'],
                'duration_days' => $offer['duration_days'], 'created_at' => time(),
            ];
            Db::name('agent_group_purchases')->insert($row);
            return $row + ['name' => $group['name']];
        });
        $orderNo = $purchase['order_no'];
        $payStatus = (int)Db::name('payment_records')->where('order_no', $orderNo)->value('pay_status');
        if ($payStatus !== 0) {
            throw new \RuntimeException('该订单已结束支付，请刷新产品列表');
        }
        $cacheKey = 'group_checkout_' . $orderNo . '_' . $method;
        if (in_array($env, ['wechat', 'mobile_qr'], true)) {
            $cacheKey .= '_' . $env . '_' . $mode;
            if ($mode === 'JSAPI') {
                $cacheKey .= '_' . hash('sha256', $openid);
            } elseif ($returnUrl !== '') {
                $cacheKey .= '_' . hash('sha256', $returnUrl);
            }
        }
        $saved = Cache::get($cacheKey);
        if (is_array($saved)) {
            return $saved;
        }
        $subject = '产品解锁：' . $purchase['name'];
        $options = [
            'order_id' => 0, 'order_no' => $purchase['order_no'], 'agent_id' => $agentId,
            'amount' => $purchase['amount'], 'shop_code' => '', 'client_env' => $env,
            'subject' => $subject, 'description' => $subject, 'pay_mode' => $mode, 'openid' => $openid,
        ];
        if ($channel === 'epay') {
            $options['pay_type'] = $options['pay_mode'] = substr($method, 5);
        }
        $returnToken = '';
        if ($returnUrl !== '' && in_array($channel, ['alipay', 'epay'], true)) {
            $returnToken = bin2hex(random_bytes(24));
            $options['return_url'] = rtrim(request()->domain(), '/') . '/index/shop/groupPaymentReturn?return_token=' . $returnToken;
        }
        $result = (new PaymentManager())->createPayment($channel, $options);
        if ((int)($result['code'] ?? 0) !== 1) {
            return $result;
        }
        $expiresAt = (int)$purchase['created_at'] + self::CHECKOUT_TTL;
        $ttl = $expiresAt - time();
        if ($ttl <= 0) {
            throw new \RuntimeException('支付订单已超时，请重新发起支付');
        }
        if ($returnToken !== '') {
            Cache::set('group_payment_return_' . $returnToken, ['url' => $returnUrl, 'order_no' => $orderNo, 'channel' => $channel], 3600);
        }
        $form = (string)($result['data']['pay_html'] ?? '');
        if ($form !== '') {
            Cache::set('group_checkout_form_' . $orderNo . '_' . $method, $form, $ttl);
            unset($result['data']['pay_html']);
            $result['data']['pay_url'] = '/index/shop/groupCheckout?order_no=' . $orderNo . '&method=' . $method;
        }
        $result['data']['pay_url'] = $result['data']['pay_url'] ?? $result['data']['h5_url'] ?? $result['data']['mweb_url'] ?? '';
        if ($channel === 'alipay' && in_array($env, ['mobile_qr', 'wechat'], true)
            && str_starts_with($result['data']['pay_url'], 'https://')) {
            Cache::set('group_checkout_alipay_link_' . $orderNo, $result['data']['pay_url'], $ttl);
            $result['data']['pay_url'] = '/index/shop/groupCheckout?order_no=' . $orderNo . '&method=alipay';
        }
        $result['data']['order_no'] = $orderNo;
        $result['data']['expires_at'] = $expiresAt;
        $result['data']['payment_method'] = $method;
        Cache::set($cacheKey, $result, $ttl);
        return $result;
    }

    public static function activate(string $orderNo, string $transactionId): array
    {
        self::ensureSchema();
        return Db::transaction(function () use ($orderNo, $transactionId) {
            $purchase = Db::name('agent_group_purchases')->where('order_no', $orderNo)->lock(true)->find();
            $payment = Db::name('payment_records')->where('order_no', $orderNo)->find();
            if (!$purchase || !$payment || (int)$payment['pay_status'] !== 1
                || $transactionId === '' || (string)$payment['transaction_id'] !== $transactionId
                || (int)round((float)$payment['amount'] * 100) !== (int)round((float)$purchase['amount'] * 100)) {
                return ['success' => false, 'message' => '分组开通支付记录不匹配'];
            }
            if ($purchase['status'] === 'pending') {
                $now = time();
                $days = (int)$purchase['duration_days'];
                Db::name('agent_group_purchases')->where('id', $purchase['id'])->update([
                    'status' => 'paid', 'paid_at' => $now,
                    'expires_at' => $days > 0 ? $now + $days * 86400 : 0,
                ]);
            }
            return ['success' => true, 'order_id' => 0, 'message' => '分组支付已处理'];
        });
    }

    public static function revoke(int $agentId, int $groupId): void
    {
        self::ensureSchema();
        Db::transaction(function () use ($agentId, $groupId) {
            $agent = Db::name('agents')->where('id', $agentId)->lock(true)->find();
            if ((int)($agent['group_id'] ?? 0) === $groupId) {
                Db::name('agents')->where('id', $agentId)->update(['group_id' => 0]);
            }
            Db::name('agent_group_purchases')->where('agent_id', $agentId)->where('group_id', $groupId)
                ->whereIn('status', ['paid', 'pending'])->update(['status' => 'revoked', 'revoked_at' => time()]);
        });
    }

    public static function assertCheckout(array $order): void
    {
        $productId = (int)($order['product_id'] ?? 0);
        $product = $productId > 0 ? Db::name('product')->where('id', $productId)->find() : null;
        if (!$product || (trim((string)($product['visible_group_ids'] ?? '')) === ''
            && trim((string)($product['blocked_group_ids'] ?? '')) === '')) {
            return;
        }
        try {
            AgentOrderImportAccessService::assertProduct((int)($order['agent_id'] ?? 0), $productId);
        } catch (\Throwable $e) {
            throw new \RuntimeException(self::UNAVAILABLE, 0, $e);
        }
    }
}
