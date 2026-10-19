<?php

namespace app\common\service;

use app\common\helper\SystemConfig;
use think\facade\Db;

class OrderSubmitLimitService
{
    public const NAME_LIMIT_KEY = 'order_limit_name';
    public const PHONE_LIMIT_KEY = 'order_limit_phone';
    public const IDCARD_LIMIT_KEY = 'order_limit_idcard';
    public const PRODUCT_NAME_LIMIT_KEY = 'order_limit_product_name';
    public const PRODUCT_PHONE_LIMIT_KEY = 'order_limit_product_phone';
    public const PRODUCT_IDCARD_LIMIT_KEY = 'order_limit_product_idcard';
    public const LIMIT_MESSAGE = '已达到最大下单数量';
    public const PRODUCT_LIMIT_MESSAGE = '您已办理过此商品，请更换套餐';
    public const DUPLICATE_CHECK_PRODUCTION_NUMBER = 'production_number';
    public static function getConfig(): array
    {
        return [
            'name_limit' => self::normalizeLimit(SystemConfig::get(self::NAME_LIMIT_KEY, 0)),
            'phone_limit' => self::normalizeLimit(SystemConfig::get(self::PHONE_LIMIT_KEY, 0)),
            'idcard_limit' => self::normalizeLimit(SystemConfig::get(self::IDCARD_LIMIT_KEY, 0)),
            'product_name_limit' => self::normalizeLimit(SystemConfig::get(self::PRODUCT_NAME_LIMIT_KEY, 0)),
            'product_phone_limit' => self::normalizeLimit(SystemConfig::get(self::PRODUCT_PHONE_LIMIT_KEY, 0)),
            'product_idcard_limit' => self::normalizeLimit(SystemConfig::get(self::PRODUCT_IDCARD_LIMIT_KEY, 0)),
        ];
    }

    public static function save(array $config): void
    {
        SystemConfig::set(self::NAME_LIMIT_KEY, self::normalizeLimit($config['name_limit'] ?? 0));
        SystemConfig::set(self::PHONE_LIMIT_KEY, self::normalizeLimit($config['phone_limit'] ?? 0));
        SystemConfig::set(self::IDCARD_LIMIT_KEY, self::normalizeLimit($config['idcard_limit'] ?? 0));
        SystemConfig::set(self::PRODUCT_NAME_LIMIT_KEY, self::normalizeLimit($config['product_name_limit'] ?? 0));
        SystemConfig::set(self::PRODUCT_PHONE_LIMIT_KEY, self::normalizeLimit($config['product_phone_limit'] ?? 0));
        SystemConfig::set(self::PRODUCT_IDCARD_LIMIT_KEY, self::normalizeLimit($config['product_idcard_limit'] ?? 0));
    }

    public static function check(array $orderData): array
    {
        $config = self::getConfig();
        $checks = [
            [
                'value' => trim((string)($orderData['customer_name'] ?? '')),
                'column' => 'customer_name',
                'limit' => $config['name_limit'],
                'product_limit' => $config['product_name_limit'],
            ],
            [
                'value' => trim((string)($orderData['phone'] ?? '')),
                'column' => 'phone',
                'limit' => $config['phone_limit'],
                'product_limit' => $config['product_phone_limit'],
            ],
            [
                'value' => trim((string)($orderData['idcard'] ?? '')),
                'column' => 'idcard',
                'limit' => $config['idcard_limit'],
                'product_limit' => $config['product_idcard_limit'],
            ],
        ];
        $productId = intval($orderData['product_id'] ?? 0);

        foreach ($checks as $check) {
            $limit = intval($check['limit']);
            $value = (string)$check['value'];
            if ($value === '') {
                continue;
            }

            $productLimit = intval($check['product_limit']);
            if ($productId > 0 && $productLimit > 0 && self::isExceeded($check['column'], $value, $productLimit, $productId)) {
                return [
                    'allowed' => false,
                    'message' => self::PRODUCT_LIMIT_MESSAGE,
                    'limit' => $productLimit,
                    'field' => $check['column'],
                    'scope' => 'product',
                    'product_id' => $productId,
                ];
            }

            if ($limit > 0 && self::isExceeded($check['column'], $value, $limit)) {
                return [
                    'allowed' => false,
                    'message' => self::LIMIT_MESSAGE,
                    'limit' => $limit,
                    'field' => $check['column'],
                    'scope' => 'all',
                ];
            }
        }

        return ['allowed' => true, 'message' => 'ok'];
    }

    public static function checkProductCustomDuplicate(array $product, $customOrderFields): array
    {
        $productId = intval($product['id'] ?? 0);
        if ($productId <= 0) {
            return ['allowed' => true, 'message' => 'ok'];
        }

        $configs = self::parseProductCustomFields($product['product_custom_fields'] ?? '');
        if (empty($configs)) {
            return ['allowed' => true, 'message' => 'ok'];
        }

        $submittedFields = self::parseSubmittedCustomFields($customOrderFields);
        if (empty($submittedFields)) {
            return ['allowed' => true, 'message' => 'ok'];
        }

        foreach ($configs as $config) {
            if (self::normalizeDuplicateCheck($config['duplicate_check'] ?? $config['duplicateCheck'] ?? '') !== self::DUPLICATE_CHECK_PRODUCTION_NUMBER) {
                continue;
            }

            $fieldName = trim((string)($config['name'] ?? $config['field'] ?? $config['key'] ?? ''));
            $fieldLabel = trim((string)($config['label'] ?? $config['title'] ?? ''));
            $matchedKey = self::resolveSubmittedFieldKey($submittedFields, $fieldName, $fieldLabel);
            if ($matchedKey === null) {
                continue;
            }

            $value = self::stringifyCustomFieldValue($submittedFields[$matchedKey]);
            if ($value === '') {
                continue;
            }

            $exists = Db::name('order')
                ->where('product_id', $productId)
                ->where('production_number', $value);
            self::applyEffectiveOrderScope($exists);
            $exists = $exists->count();
            if (intval($exists) > 0) {
                return [
                    'allowed' => false,
                    'message' => self::PRODUCT_LIMIT_MESSAGE,
                    'field' => $fieldName,
                    'scope' => 'product_custom_duplicate',
                    'duplicate_check' => self::DUPLICATE_CHECK_PRODUCTION_NUMBER,
                    'product_id' => $productId,
                ];
            }
        }

        return ['allowed' => true, 'message' => 'ok'];
    }

    public static function extractProductionNumberFromCustomFields(array $product, $customOrderFields): string
    {
        $configs = self::parseProductCustomFields($product['product_custom_fields'] ?? '');
        if (empty($configs)) {
            return '';
        }

        $submittedFields = self::parseSubmittedCustomFields($customOrderFields);
        if (empty($submittedFields)) {
            return '';
        }

        foreach ($configs as $config) {
            if (!self::isProductionNumberConfig($config)) {
                continue;
            }

            $fieldName = trim((string)($config['name'] ?? $config['field'] ?? $config['key'] ?? ''));
            $fieldLabel = trim((string)($config['label'] ?? $config['title'] ?? ''));
            $matchedKey = self::resolveSubmittedFieldKey($submittedFields, $fieldName, $fieldLabel);
            if ($matchedKey === null) {
                continue;
            }

            $value = self::stringifyCustomFieldValue($submittedFields[$matchedKey]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    public static function applyProductionNumberFromCustomFields(array $product, array &$orderData): void
    {
        if (trim((string)($orderData['production_number'] ?? '')) !== '') {
            return;
        }

        $value = self::extractProductionNumberFromCustomFields($product, $orderData['custom_order_fields'] ?? '');
        if ($value !== '') {
            $orderData['production_number'] = $value;
        }
    }

    public static function mapCustomOrderFieldsToLabels(array $product, $customOrderFields): string
    {
        $submittedFields = self::parseSubmittedCustomFields($customOrderFields);
        if (empty($submittedFields)) {
            return '';
        }

        $nameToLabel = [];
        foreach (self::parseProductCustomFields($product['product_custom_fields'] ?? '') as $config) {
            if (!is_array($config)) {
                continue;
            }
            $fieldName = trim((string)($config['name'] ?? $config['field'] ?? $config['key'] ?? ''));
            $fieldLabel = trim((string)($config['label'] ?? ''));
            if ($fieldName !== '' && $fieldLabel !== '') {
                $nameToLabel[$fieldName] = $fieldLabel;
            }
        }

        $mapped = [];
        foreach ($submittedFields as $key => $value) {
            $fieldKey = trim((string)$key);
            if ($fieldKey === '') {
                continue;
            }
            $mapped[$nameToLabel[$fieldKey] ?? $fieldKey] = $value;
        }

        return empty($mapped) ? '' : json_encode($mapped, JSON_UNESCAPED_UNICODE);
    }
    private static function isExceeded(string $column, string $value, int $limit, int $productId = 0): bool
    {
        $query = Db::name('order')->where($column, $value);
        if ($productId > 0) {
            $query->where('product_id', $productId);
        }
        self::applyEffectiveOrderScope($query);

        return intval($query->count()) + 1 > $limit;
    }

    private static function applyEffectiveOrderScope($query): void
    {
        $query->whereNotIn('fulfillment_status', [
            OrderStatusService::FULFILLMENT_PENDING_PAYMENT,
            OrderStatusService::FULFILLMENT_PAYMENT_EXPIRED,
            OrderStatusService::FULFILLMENT_REVIEW_FAILED,
            OrderStatusService::FULFILLMENT_CANCELLED,
        ]);
        $query->whereRaw('(IFNULL(card_type, 0) <> 1 OR pay_status = 1)');
    }

    private static function normalizeLimit($value): int
    {
        return max(0, intval($value));
    }

    private static function parseProductCustomFields($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $raw = trim((string)$value);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function parseSubmittedCustomFields($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $raw = trim((string)$value);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function normalizeDuplicateCheck($value): string
    {
        $value = trim((string)$value);
        return $value === self::DUPLICATE_CHECK_PRODUCTION_NUMBER ? self::DUPLICATE_CHECK_PRODUCTION_NUMBER : '';
    }

    private static function normalizeCustomFieldLabel($value): string
    {
        return preg_replace('/[\s　:：]+/u', '', trim((string)$value)) ?: '';
    }

    private static function isProductionNumberConfig(array $config): bool
    {
        if (self::normalizeDuplicateCheck($config['duplicate_check'] ?? $config['duplicateCheck'] ?? '') === self::DUPLICATE_CHECK_PRODUCTION_NUMBER) {
            return true;
        }

        $label = self::normalizeCustomFieldLabel($config['label'] ?? $config['title'] ?? '');
        return $label !== '' && mb_strpos($label, '生产号码') !== false;
    }

    private static function resolveSubmittedFieldKey(array $submittedFields, string $fieldName, string $fieldLabel): ?string
    {
        if ($fieldName !== '' && array_key_exists($fieldName, $submittedFields)) {
            return $fieldName;
        }
        if ($fieldLabel !== '' && array_key_exists($fieldLabel, $submittedFields)) {
            return $fieldLabel;
        }

        $normalizedCandidates = array_filter(array_unique([
            self::normalizeCustomFieldLabel($fieldName),
            self::normalizeCustomFieldLabel($fieldLabel),
        ]));
        if (empty($normalizedCandidates)) {
            return null;
        }

        foreach ($submittedFields as $key => $_value) {
            if (in_array(self::normalizeCustomFieldLabel($key), $normalizedCandidates, true)) {
                return (string)$key;
            }
        }

        return null;
    }
    private static function stringifyCustomFieldValue($value): string
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return trim((string)$value);
    }
}
