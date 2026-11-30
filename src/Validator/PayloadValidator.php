<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Validator;

use Atlasflow\OrderBridge\Dto\MultiBuyDto;
use Atlasflow\OrderBridge\SchemaVersion;
use Atlasflow\OrderBridge\Support\DecimalMath;

/**
 * Validates a transfer payload array against all rules defined in §5 of the
 * Atlas Core Order Bridge API specification (version 1.4.2).
 *
 * Validates the envelope (§5.1), each order (§5.2), each line item and
 * ancillary (§5.3), and idempotency fields (§5.4).
 *
 * Returns a ValidationResult containing all violations found. The caller
 * decides whether to throw (via assertValid()) or enumerate violations.
 */
final class PayloadValidator
{
    private const array VALID_TRIGGERS = ['realtime', 'eod_batch', 'manual', 'offline_flush', 'push', 'query'];
    private const int DISCOUNT_VOUCHER_CODE_MAX_LENGTH = 64;

    private const array VALID_STATUSES = ['pos', 'order', 'refund'];
    private const array VALID_CUSTOMER_TYPES = ['anonymous', 'registered', 'new'];
    private const array VALID_FULFILMENT_TYPES = ['collection', 'delivery'];
    private const array VALID_PAYMENT_METHODS = ['cash', 'card', 'account', 'online', 'gift_card'];

    /** A payment's `gateway`: a lower-case provider key. */
    private const string GATEWAY_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /** The longest `gateway_reference` accepted. */
    private const int GATEWAY_REFERENCE_MAX = 255;

    /** One `applied_discounts` tag: a lower-case word, as Atlas Core's `PriceOrigin` values are. */
    private const string APPLIED_DISCOUNT_PATTERN = '/^[a-z0-9_]{1,32}$/';
    private const array VALID_SOURCE_TYPES = ['core', 'cassa', 'website', 'app'];

    private const string UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    /** A Core key (ADR-0037). */
    private const string UUID_V7_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
    private const string ISO8601_UTC_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): ValidationResult
    {
        $result = new ValidationResult();

        $this->validateEnvelope($payload, $result);

        if (!isset($payload['orders']) || !is_array($payload['orders'])) {
            return $result;
        }

        foreach ($payload['orders'] as $i => $order) {
            if (!is_array($order)) {
                $result->addViolation(new ValidationViolation(
                    "orders.{$i}",
                    'order_must_be_object',
                    "Order at index {$i} must be an object.",
                ));
                continue;
            }
            $this->validateOrder($order, $i, $result);
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // §5.1 Envelope validation
    // -------------------------------------------------------------------------

    /** @param array<string, mixed> $payload */
    private function validateEnvelope(array $payload, ValidationResult $result): void
    {
        // schema_version must be one this package reads: the current one or an older compatible one
        $schemaVersion = $payload['schema_version'] ?? null;
        if (!SchemaVersion::accepts($schemaVersion)) {
            $result->addViolation(new ValidationViolation(
                'schema_version',
                'schema_version_mismatch',
                'schema_version must be one of: "' . implode('", "', SchemaVersion::ACCEPTED_SCHEMA_VERSIONS) . '".',
                SchemaVersion::SCHEMA_VERSION,
                $schemaVersion,
            ));
        }

        // generated_at must be a valid ISO 8601 UTC timestamp, current or in the past
        $generatedAt = $payload['generated_at'] ?? null;
        if (!is_string($generatedAt) || !preg_match(self::ISO8601_UTC_PATTERN, $generatedAt)) {
            $result->addViolation(new ValidationViolation(
                'generated_at',
                'invalid_iso8601_timestamp',
                'generated_at must be a valid ISO 8601 UTC timestamp (YYYY-MM-DDThh:mm:ssZ).',
                null,
                $generatedAt,
            ));
        } elseif (strtotime($generatedAt) > time()) {
            $result->addViolation(new ValidationViolation(
                'generated_at',
                'generated_at_in_future',
                'generated_at must be current or in the past.',
                null,
                $generatedAt,
            ));
        }

        // trigger must be a valid enum value
        $trigger = $payload['trigger'] ?? null;
        if (!in_array($trigger, self::VALID_TRIGGERS, true)) {
            $result->addViolation(new ValidationViolation(
                'trigger',
                'invalid_trigger',
                'trigger must be one of: ' . implode(', ', self::VALID_TRIGGERS) . '.',
                self::VALID_TRIGGERS,
                $trigger,
            ));
        }

        // source validation
        $source = $payload['source'] ?? null;
        if (!is_array($source)) {
            $result->addViolation(new ValidationViolation(
                'source',
                'source_required',
                'source must be an object.',
            ));
        } else {
            $this->validateSource($source, $result);
        }

        // orders must be a non-empty array
        $orders = $payload['orders'] ?? null;
        if (!is_array($orders) || $orders === []) {
            $result->addViolation(new ValidationViolation(
                'orders',
                'orders_non_empty',
                'orders must be a non-empty array.',
                null,
                $orders,
            ));
        }

        // transfer_id, when present, must be a valid UUID v4 (§5.1 / §5.4)
        if (array_key_exists('transfer_id', $payload) && $payload['transfer_id'] !== null) {
            $transferId = $payload['transfer_id'];
            if (!is_string($transferId) || !preg_match(self::UUID_V4_PATTERN, $transferId)) {
                $result->addViolation(new ValidationViolation(
                    'transfer_id',
                    'invalid_uuid_v4',
                    'transfer_id must be a valid UUID v4.',
                    null,
                    $transferId,
                ));
            }
        }
    }

    /** @param array<string, mixed> $source */
    private function validateSource(array $source, ValidationResult $result): void
    {
        $type = $source['type'] ?? null;
        if (!in_array($type, self::VALID_SOURCE_TYPES, true)) {
            $result->addViolation(new ValidationViolation(
                'source.type',
                'invalid_source_type',
                'source.type must be one of: ' . implode(', ', self::VALID_SOURCE_TYPES) . '.',
                self::VALID_SOURCE_TYPES,
                $type,
            ));
        }

        foreach (['site_id', 'site_name'] as $required) {
            if (empty($source[$required])) {
                $result->addViolation(new ValidationViolation(
                    "source.{$required}",
                    'field_required',
                    "source.{$required} is required.",
                ));
            }
        }
    }

    // -------------------------------------------------------------------------
    // §5.2 Order validation
    // -------------------------------------------------------------------------

    /** @param array<string, mixed> $order */
    private function validateOrder(array $order, int $index, ValidationResult $result): void
    {
        $prefix = "orders.{$index}";

        // Required string fields
        foreach (['origin_ref', 'status', 'channel', 'ordered_at'] as $field) {
            if (empty($order[$field])) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.{$field}",
                    'field_required',
                    "{$prefix}.{$field} is required.",
                ));
            }
        }

        // status enum
        $status = $order['status'] ?? null;
        if (!in_array($status, self::VALID_STATUSES, true)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.status",
                'invalid_status',
                "{$prefix}.status must be one of: " . implode(', ', self::VALID_STATUSES) . '.',
                self::VALID_STATUSES,
                $status,
            ));
        }

        // discount_voucher (optional)
        if (array_key_exists('discount_voucher', $order) && $order['discount_voucher'] !== null) {
            $this->validateDiscountVoucher($order['discount_voucher'], $prefix, $result);
        }

        // ordered_at timestamp
        $orderedAt = $order['ordered_at'] ?? null;
        if (is_string($orderedAt) && !preg_match(self::ISO8601_UTC_PATTERN, $orderedAt)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.ordered_at",
                'invalid_iso8601_timestamp',
                "{$prefix}.ordered_at must be a valid ISO 8601 UTC timestamp.",
                null,
                $orderedAt,
            ));
        }

        // items must contain at least one line item
        $items = $order['items'] ?? null;
        if (!is_array($items) || $items === []) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.items",
                'items_non_empty',
                "{$prefix}.items must contain at least one line item.",
            ));
            $items = [];
        }

        // payments must contain at least one entry, except a refund that nets to exactly zero
        // because it charges back multi-buy free units: nothing changes hands.
        $payments = $order['payments'] ?? null;
        $grand = $order['totals']['grand_total'] ?? null;
        $zeroClawback = ($order['status'] ?? null) === 'refund'
            && is_string($grand) && is_numeric($grand) && bccomp($grand, '0', SchemaVersion::monetaryScale()) === 0
            && array_filter($items, fn ($item): bool => is_array($item) && (($item['multi_buy']['role'] ?? null) === MultiBuyDto::ROLE_CLAWBACK)) !== [];
        if (is_array($payments) && $payments === [] && $zeroClawback) {
            // allowed
        } elseif (!is_array($payments) || $payments === []) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.payments",
                'payments_non_empty',
                "{$prefix}.payments must contain at least one payment entry.",
            ));
            $payments = [];
        }

        // customer validation
        $customer = $order['customer'] ?? null;
        if (!is_array($customer)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.customer",
                'customer_required',
                "{$prefix}.customer is required.",
            ));
            $customer = [];
        } else {
            $this->validateCustomer($customer, $prefix, $result);
        }

        // fulfilment validation
        $fulfilment = $order['fulfilment'] ?? null;
        if (!is_array($fulfilment)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.fulfilment",
                'fulfilment_required',
                "{$prefix}.fulfilment is required.",
            ));
        } else {
            $this->validateFulfilment($fulfilment, $prefix, $result);
        }

        // totals validation
        $totals = $order['totals'] ?? null;
        if (!is_array($totals)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.totals",
                'totals_required',
                "{$prefix}.totals is required.",
            ));
            $totals = [];
        }

        // refund rules
        if ($status === 'refund') {
            $refundOf = $totals['refund_of'] ?? null;
            if (empty($refundOf)) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.totals.refund_of",
                    'refund_of_required',
                    "{$prefix}.totals.refund_of is required for refund orders.",
                ));
            }

            // All monetary amounts must be positive for refund orders. A refund that charges
            // back multi-buy free units may come to exactly zero: the paid unit returned pays
            // for the free one kept.
            $grandTotal = $totals['grand_total'] ?? null;
            $hasClawback = array_filter($items, fn ($item): bool => is_array($item)
                && (($item['multi_buy']['role'] ?? null) === MultiBuyDto::ROLE_CLAWBACK)) !== [];
            $floor = $hasClawback ? -1 : 0;
            if (is_string($grandTotal) && is_numeric($grandTotal) && bccomp($grandTotal, '0', SchemaVersion::monetaryScale()) <= $floor) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.totals.grand_total",
                    'refund_amounts_positive',
                    'Refund order amounts must be positive.',
                    null,
                    $grandTotal,
                ));
            }
        }

        // "account" payment method requires customer.type "registered"
        foreach ($payments as $pi => $payment) {
            if (is_array($payment) && ($payment['method'] ?? null) === 'account') {
                $customerType = $customer['type'] ?? null;
                if ($customerType !== 'registered') {
                    $result->addViolation(new ValidationViolation(
                        "{$prefix}.payments.{$pi}.method",
                        'account_payment_requires_registered_customer',
                        'Payment method "account" requires customer.type to be "registered".',
                        'registered',
                        $customerType,
                    ));
                }
            }
        }

        // Validate individual items
        $ancillaries = is_array($order['ancillaries'] ?? null) ? $order['ancillaries'] : [];
        $this->validateLineItems($items, $ancillaries, $totals, $prefix, $result);

        foreach ($items as $i => $item) {
            if (is_array($item) && array_key_exists('multi_buy', $item) && $item['multi_buy'] !== null) {
                $this->validateMultiBuy($item, (string) $status, "{$prefix}.items.{$i}", $result);
            }

            if (is_array($item) && array_key_exists('applied_discounts', $item) && $item['applied_discounts'] !== null) {
                $this->validateAppliedDiscounts($item['applied_discounts'], "{$prefix}.items.{$i}.applied_discounts", $result);
            }
        }

        // Validate payments and sum
        $this->validatePayments($payments, $totals, $prefix, $result);
    }

    private function validateDiscountVoucher(mixed $voucher, string $prefix, ValidationResult $result): void
    {
        $path = "{$prefix}.discount_voucher";

        if (!is_array($voucher)) {
            $result->addViolation(new ValidationViolation(
                $path,
                'invalid_discount_voucher',
                "{$path} must be an object with code and percentage.",
                null,
                $voucher,
            ));

            return;
        }

        $code = $voucher['code'] ?? null;
        if (!is_string($code) || $code === '' || mb_strlen($code) > self::DISCOUNT_VOUCHER_CODE_MAX_LENGTH) {
            $result->addViolation(new ValidationViolation(
                "{$path}.code",
                'invalid_discount_voucher_code',
                "{$path}.code must be a non-empty string of at most " . self::DISCOUNT_VOUCHER_CODE_MAX_LENGTH . ' characters.',
                null,
                $code,
            ));
        }

        $percentage = $voucher['percentage'] ?? null;
        $scale = SchemaVersion::discountScale();
        $valid = is_string($percentage)
            && preg_match('/\A\d+\.\d{' . $scale . '}\z/', $percentage) === 1
            && bccomp($percentage, '0', $scale) > 0
            && bccomp($percentage, '100', $scale) <= 0;
        if (!$valid) {
            $result->addViolation(new ValidationViolation(
                "{$path}.percentage",
                'invalid_discount_voucher_percentage',
                "{$path}.percentage must be a decimal string greater than 0 and at most 100, with exactly {$scale} decimal places.",
                null,
                $percentage,
            ));
        }
    }

    /**
     * The price calculator's tags on a line: a list of distinct lower-case words. Null or absent
     * means the line's price did not come from the calculator.
     */
    private function validateAppliedDiscounts(mixed $tags, string $path, ValidationResult $result): void
    {
        if (!is_array($tags) || !array_is_list($tags)) {
            $result->addViolation(new ValidationViolation($path, 'invalid_applied_discounts', "{$path} must be a list of strings, or null.", null, $tags));

            return;
        }

        foreach ($tags as $t => $tag) {
            if (!is_string($tag) || preg_match(self::APPLIED_DISCOUNT_PATTERN, $tag) !== 1) {
                $result->addViolation(new ValidationViolation("{$path}.{$t}", 'invalid_applied_discount', "{$path}.{$t} must match " . self::APPLIED_DISCOUNT_PATTERN . '.', null, $tag));
            }
        }

        if (count($tags) !== count(array_unique(array_filter($tags, 'is_string')))) {
            $result->addViolation(new ValidationViolation($path, 'duplicate_applied_discount', "{$path} names a tag twice.", null, $tags));
        }
    }

    /**
     * A multi-buy marker on a line: an object with offer_id, group, role and unit_value. A free
     * line nets to zero by a 100 % discount; a clawback line is refund-only and charges a
     * negative unit price.
     *
     * @param array<string, mixed> $item
     */
    private function validateMultiBuy(array $item, string $status, string $prefix, ValidationResult $result): void
    {
        $path = "{$prefix}.multi_buy";
        $multiBuy = $item['multi_buy'];

        if (!is_array($multiBuy)) {
            $result->addViolation(new ValidationViolation($path, 'invalid_multi_buy', "{$path} must be an object with offer_id, group, role and unit_value.", null, $multiBuy));

            return;
        }

        foreach (['offer_id' => 64, 'group' => 128] as $field => $max) {
            $value = $multiBuy[$field] ?? null;
            if (!is_string($value) || $value === '' || mb_strlen($value) > $max) {
                $result->addViolation(new ValidationViolation("{$path}.{$field}", "invalid_multi_buy_{$field}", "{$path}.{$field} must be a non-empty string of at most {$max} characters.", null, $value));
            }
        }

        $role = $multiBuy['role'] ?? null;
        if (!in_array($role, MultiBuyDto::ROLES, true)) {
            $result->addViolation(new ValidationViolation("{$path}.role", 'invalid_multi_buy_role', "{$path}.role must be one of: " . implode(', ', MultiBuyDto::ROLES) . '.', MultiBuyDto::ROLES, $role));

            return;
        }

        $scale = SchemaVersion::monetaryScale();
        $unitValue = $multiBuy['unit_value'] ?? null;
        if (!is_string($unitValue) || !is_numeric($unitValue) || bccomp($unitValue, '0', $scale) < 0) {
            $result->addViolation(new ValidationViolation("{$path}.unit_value", 'invalid_multi_buy_unit_value', "{$path}.unit_value must be a decimal string of zero or more.", null, $unitValue));
        }

        $discount = (string) ($item['discount'] ?? '');
        $unitPrice = (string) ($item['unit_price'] ?? '');

        if ($role === MultiBuyDto::ROLE_FREE && (!is_numeric($discount) || bccomp($discount, '100', SchemaVersion::discountScale()) !== 0)) {
            $result->addViolation(new ValidationViolation("{$prefix}.discount", 'multi_buy_free_not_free', 'A free multi-buy line carries a 100 % discount.', '100', $discount));
        }

        if ($role === MultiBuyDto::ROLE_CLAWBACK) {
            if ($status !== 'refund') {
                $result->addViolation(new ValidationViolation("{$path}.role", 'multi_buy_clawback_refund_only', 'A clawback line belongs on a refund only.', 'refund', $status));
            }

            if (!is_numeric($unitPrice) || bccomp($unitPrice, '0', $scale) >= 0) {
                $result->addViolation(new ValidationViolation("{$prefix}.unit_price", 'multi_buy_clawback_not_negative', 'A clawback line charges a negative unit price.', null, $unitPrice));
            }
        }
    }

    /** @param array<string, mixed> $customer */
    private function validateCustomer(array $customer, string $prefix, ValidationResult $result): void
    {
        $type = $customer['type'] ?? null;
        if (!in_array($type, self::VALID_CUSTOMER_TYPES, true)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.customer.type",
                'invalid_customer_type',
                "{$prefix}.customer.type must be one of: " . implode(', ', self::VALID_CUSTOMER_TYPES) . '.',
                self::VALID_CUSTOMER_TYPES,
                $type,
            ));
        }

        if ($type === 'registered' && empty($customer['id'])) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.customer.id",
                'registered_customer_id_required',
                "{$prefix}.customer.id is required when customer.type is \"registered\".",
            ));
        }

        if (is_array($customer['address'] ?? null)) {
            $this->validateAddressId($customer['address'], "{$prefix}.customer.address", $result);
        }
    }

    /** @param array<string, mixed> $address */
    private function validateAddressId(array $address, string $prefix, ValidationResult $result): void
    {
        $id = $address['address_id'] ?? null;

        if ($id !== null && (!is_string($id) || !preg_match(self::UUID_V7_PATTERN, $id))) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.address_id",
                'invalid_address_id',
                "{$prefix}.address_id must be a UUIDv7 string or null.",
                null,
                $id,
            ));
        }
    }

    /** @param array<string, mixed> $fulfilment */
    private function validateFulfilment(array $fulfilment, string $prefix, ValidationResult $result): void
    {
        $type = $fulfilment['type'] ?? null;
        if (!in_array($type, self::VALID_FULFILMENT_TYPES, true)) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.fulfilment.type",
                'invalid_fulfilment_type',
                "{$prefix}.fulfilment.type must be one of: " . implode(', ', self::VALID_FULFILMENT_TYPES) . '.',
                self::VALID_FULFILMENT_TYPES,
                $type,
            ));
        }

        if ($type === 'delivery' && empty($fulfilment['delivery_address'])) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.fulfilment.delivery_address",
                'delivery_address_required',
                "{$prefix}.fulfilment.delivery_address is required when fulfilment.type is \"delivery\".",
            ));
        }

        if (is_array($fulfilment['delivery_address'] ?? null)) {
            $this->validateAddressId($fulfilment['delivery_address'], "{$prefix}.fulfilment.delivery_address", $result);
        }

        // notes, when present, must be an array of note objects
        if (array_key_exists('notes', $fulfilment) && $fulfilment['notes'] !== null) {
            if (!is_array($fulfilment['notes'])) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.fulfilment.notes",
                    'fulfilment_notes_must_be_array',
                    "{$prefix}.fulfilment.notes must be an array of note objects or null.",
                ));
            } else {
                foreach ($fulfilment['notes'] as $i => $note) {
                    $this->validateNote($note, "{$prefix}.fulfilment.notes.{$i}", $result);
                }
            }
        }
    }

    /** @param mixed $note */
    private function validateNote(mixed $note, string $prefix, ValidationResult $result): void
    {
        if (!is_array($note)) {
            $result->addViolation(new ValidationViolation(
                $prefix,
                'note_must_be_object',
                "{$prefix} must be a note object.",
            ));
            return;
        }

        foreach (['type', 'note', 'created_by', 'created_at'] as $field) {
            if (empty($note[$field])) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.{$field}",
                    'field_required',
                    "{$prefix}.{$field} is required.",
                ));
            }
        }
    }

    // -------------------------------------------------------------------------
    // §5.3 Line item and ancillary validation
    // -------------------------------------------------------------------------

    /**
     * @param array<int, mixed> $items
     * @param array<int, mixed> $ancillaries
     * @param array<string, mixed> $totals
     */
    private function validateLineItems(
        array $items,
        array $ancillaries,
        array $totals,
        string $prefix,
        ValidationResult $result,
    ): void {
        $itemsNetSum = '0';
        $totalVatSum = '0';

        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                continue;
            }

            $linePrefix = "{$prefix}.items.{$i}";
            $this->validateDecimalFields($item, ['unit_price', 'discount', 'vat_rate', 'line_ex_vat', 'line_vat'], $linePrefix, $result);

            if (!is_numeric($item['unit_price'] ?? null)
                || !is_numeric($item['discount'] ?? null)
                || !is_numeric($item['vat_rate'] ?? null)
                || !is_numeric($item['line_ex_vat'] ?? null)
                || !is_numeric($item['line_vat'] ?? null)
                || !is_numeric($item['qty'] ?? null)
            ) {
                continue;
            }

            $qty = (string) $item['qty'];
            $unitPrice = (string) $item['unit_price'];
            $discount = (string) $item['discount'];
            $vatRate = (string) $item['vat_rate'];
            $lineExVat = (string) $item['line_ex_vat'];
            $lineVat = (string) $item['line_vat'];

            $scale = SchemaVersion::monetaryScale() + 6;

            // line_ex_vat = qty × unit_price × (100 − discount) / 100
            $factor = DecimalMath::divide(
                DecimalMath::subtract('100', $discount, $scale),
                '100',
                $scale,
            );
            $expectedLineExVat = DecimalMath::multiply(
                DecimalMath::multiply($qty, $unitPrice, $scale),
                $factor,
                $scale,
            );

            if (!DecimalMath::withinTolerance($lineExVat, $expectedLineExVat, SchemaVersion::tolerance())) {
                $result->addViolation(new ValidationViolation(
                    "{$linePrefix}.line_ex_vat",
                    'line_ex_vat_arithmetic',
                    "line_ex_vat does not match qty × unit_price × (100 − discount) / 100 within tolerance.",
                    DecimalMath::format($expectedLineExVat, SchemaVersion::monetaryScale()),
                    $lineExVat,
                ));
            }

            // line_vat = round(line_ex_vat × vat_rate / 100, vatRoundingScale, vatRoundingMode)
            $expectedLineVat = DecimalMath::round(
                DecimalMath::divide(
                    DecimalMath::multiply($lineExVat, $vatRate, $scale),
                    '100',
                    $scale,
                ),
                SchemaVersion::vatRoundingScale(),
                SchemaVersion::vatRoundingMode(),
            );

            if (!DecimalMath::withinTolerance($lineVat, $expectedLineVat, SchemaVersion::tolerance())) {
                $result->addViolation(new ValidationViolation(
                    "{$linePrefix}.line_vat",
                    'line_vat_arithmetic',
                    "line_vat does not match line_ex_vat × vat_rate / 100 within tolerance.",
                    DecimalMath::format($expectedLineVat, SchemaVersion::monetaryScale()),
                    $lineVat,
                ));
            }

            $itemsNetSum = DecimalMath::add($itemsNetSum, $lineExVat, $scale);
            $totalVatSum = DecimalMath::add($totalVatSum, $lineVat, $scale);
        }

        // Validate ancillaries and accumulate into totals
        $ancillariesNetSum = '0';
        foreach ($ancillaries as $i => $anc) {
            if (!is_array($anc)) {
                continue;
            }

            $ancPrefix = "{$prefix}.ancillaries.{$i}";
            $this->validateDecimalFields($anc, ['unit_price', 'vat_rate', 'total_ex_vat', 'total_vat'], $ancPrefix, $result);

            if (!is_numeric($anc['unit_price'] ?? null)
                || !is_numeric($anc['vat_rate'] ?? null)
                || !is_numeric($anc['total_ex_vat'] ?? null)
                || !is_numeric($anc['total_vat'] ?? null)
                || !is_numeric($anc['qty'] ?? null)
            ) {
                continue;
            }

            $qty = (string) $anc['qty'];
            $unitPrice = (string) $anc['unit_price'];
            $vatRate = (string) $anc['vat_rate'];
            $totalExVat = (string) $anc['total_ex_vat'];
            $totalVat = (string) $anc['total_vat'];

            $scale = SchemaVersion::monetaryScale() + 6;

            // total_ex_vat = qty × unit_price
            $expectedTotalExVat = DecimalMath::multiply($qty, $unitPrice, $scale);
            if (!DecimalMath::withinTolerance($totalExVat, $expectedTotalExVat, SchemaVersion::tolerance())) {
                $result->addViolation(new ValidationViolation(
                    "{$ancPrefix}.total_ex_vat",
                    'total_ex_vat_arithmetic',
                    "total_ex_vat does not match qty × unit_price within tolerance.",
                    DecimalMath::format($expectedTotalExVat, SchemaVersion::monetaryScale()),
                    $totalExVat,
                ));
            }

            // total_vat = round(total_ex_vat × vat_rate / 100, vatRoundingScale, vatRoundingMode)
            $expectedTotalVat = DecimalMath::round(
                DecimalMath::divide(
                    DecimalMath::multiply($totalExVat, $vatRate, $scale),
                    '100',
                    $scale,
                ),
                SchemaVersion::vatRoundingScale(),
                SchemaVersion::vatRoundingMode(),
            );
            if (!DecimalMath::withinTolerance($totalVat, $expectedTotalVat, SchemaVersion::tolerance())) {
                $result->addViolation(new ValidationViolation(
                    "{$ancPrefix}.total_vat",
                    'total_vat_arithmetic',
                    "total_vat does not match total_ex_vat × vat_rate / 100 within tolerance.",
                    DecimalMath::format($expectedTotalVat, SchemaVersion::monetaryScale()),
                    $totalVat,
                ));
            }

            $ancillariesNetSum = DecimalMath::add($ancillariesNetSum, $totalExVat, $scale);
            $totalVatSum = DecimalMath::add($totalVatSum, $totalVat, $scale);
        }

        $scale = SchemaVersion::monetaryScale() + 6;

        // sum(line_ex_vat) = totals.items_net
        $itemsNet = (string) ($totals['items_net'] ?? '0');
        if (is_numeric($itemsNet) && !DecimalMath::withinTolerance($itemsNetSum, $itemsNet, SchemaVersion::tolerance())) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.totals.items_net",
                'items_net_mismatch',
                'totals.items_net does not equal the sum of all line_ex_vat values within tolerance.',
                DecimalMath::format($itemsNetSum, SchemaVersion::monetaryScale()),
                $itemsNet,
            ));
        }

        // sum(total_ex_vat across ancillaries) = totals.ancillaries_net
        $ancillariesNet = (string) ($totals['ancillaries_net'] ?? '0');
        if (is_numeric($ancillariesNet) && !DecimalMath::withinTolerance($ancillariesNetSum, $ancillariesNet, SchemaVersion::tolerance())) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.totals.ancillaries_net",
                'ancillaries_net_mismatch',
                'totals.ancillaries_net does not equal the sum of all ancillary total_ex_vat values within tolerance.',
                DecimalMath::format($ancillariesNetSum, SchemaVersion::monetaryScale()),
                $ancillariesNet,
            ));
        }

        // sum(line_vat + ancillary total_vat) = totals.total_vat
        $totalVat = (string) ($totals['total_vat'] ?? '0');
        if (is_numeric($totalVat) && !DecimalMath::withinTolerance($totalVatSum, $totalVat, SchemaVersion::tolerance())) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.totals.total_vat",
                'total_vat_mismatch',
                'totals.total_vat does not equal the sum of all line_vat and ancillary total_vat values within tolerance.',
                DecimalMath::format($totalVatSum, SchemaVersion::monetaryScale()),
                $totalVat,
            ));
        }

        // grand_total = items_net + ancillaries_net + total_vat
        $grandTotal = (string) ($totals['grand_total'] ?? '0');
        if (is_numeric($grandTotal) && is_numeric($itemsNet) && is_numeric($ancillariesNet) && is_numeric($totalVat)) {
            $expectedGrandTotal = DecimalMath::add(
                DecimalMath::add($itemsNet, $ancillariesNet, $scale),
                $totalVat,
                $scale,
            );
            if (!DecimalMath::withinTolerance($grandTotal, $expectedGrandTotal, SchemaVersion::tolerance())) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.totals.grand_total",
                    'grand_total_arithmetic',
                    'grand_total does not equal items_net + ancillaries_net + total_vat within tolerance.',
                    DecimalMath::format($expectedGrandTotal, SchemaVersion::monetaryScale()),
                    $grandTotal,
                ));
            }
        }
    }

    /**
     * @param array<int, mixed> $payments
     * @param array<string, mixed> $totals
     */
    private function validatePayments(array $payments, array $totals, string $prefix, ValidationResult $result): void
    {
        $scale = SchemaVersion::monetaryScale() + 4;
        $paymentSum = '0';

        foreach ($payments as $i => $payment) {
            if (!is_array($payment)) {
                continue;
            }

            $payPrefix = "{$prefix}.payments.{$i}";

            $method = $payment['method'] ?? null;
            if (!in_array($method, self::VALID_PAYMENT_METHODS, true)) {
                $result->addViolation(new ValidationViolation(
                    "{$payPrefix}.method",
                    'invalid_payment_method',
                    "{$payPrefix}.method must be one of: " . implode(', ', self::VALID_PAYMENT_METHODS) . '.',
                    self::VALID_PAYMENT_METHODS,
                    $method,
                ));
            }

            $amount = $payment['amount'] ?? null;
            if (!is_numeric($amount)) {
                $result->addViolation(new ValidationViolation(
                    "{$payPrefix}.amount",
                    'invalid_decimal',
                    "{$payPrefix}.amount must be a numeric decimal string.",
                ));
            } else {
                $paymentSum = DecimalMath::add($paymentSum, (string) $amount, $scale);
            }

            $this->validatePaymentGateway($payment, $payPrefix, $result);

            $date = $payment['date'] ?? null;
            if (!is_string($date) || !preg_match(self::ISO8601_UTC_PATTERN, $date)) {
                $result->addViolation(new ValidationViolation(
                    "{$payPrefix}.date",
                    'invalid_iso8601_timestamp',
                    "{$payPrefix}.date must be a valid ISO 8601 UTC timestamp.",
                ));
            }
        }

        // sum of payment amounts must equal grand_total
        $grandTotal = (string) ($totals['grand_total'] ?? '0');
        if (is_numeric($grandTotal) && !DecimalMath::withinTolerance($paymentSum, $grandTotal, SchemaVersion::tolerance())) {
            $result->addViolation(new ValidationViolation(
                "{$prefix}.payments",
                'payment_sum_mismatch',
                'The sum of all payment amounts must equal totals.grand_total within tolerance.',
                $grandTotal,
                DecimalMath::format($paymentSum, SchemaVersion::monetaryScale()),
            ));
        }
    }

    /**
     * Optional `gateway` and `gateway_reference`: when present and not null, a lower-case
     * provider key and the provider's id, which only means something with its provider.
     *
     * @param array<string, mixed> $payment
     */
    private function validatePaymentGateway(array $payment, string $payPrefix, ValidationResult $result): void
    {
        $gateway = $payment['gateway'] ?? null;
        $reference = $payment['gateway_reference'] ?? null;

        if ($gateway !== null && (!is_string($gateway) || !preg_match(self::GATEWAY_PATTERN, $gateway))) {
            $result->addViolation(new ValidationViolation(
                "{$payPrefix}.gateway",
                'invalid_gateway',
                "{$payPrefix}.gateway must be 1 to 32 lower-case letters, digits or underscores.",
                null,
                $gateway,
            ));
        }

        if ($reference === null) {
            return;
        }

        if (!is_string($reference) || trim($reference) === '' || mb_strlen($reference) > self::GATEWAY_REFERENCE_MAX) {
            $result->addViolation(new ValidationViolation(
                "{$payPrefix}.gateway_reference",
                'invalid_gateway_reference',
                "{$payPrefix}.gateway_reference must be a non-empty string of at most " . self::GATEWAY_REFERENCE_MAX . ' characters.',
                null,
                $reference,
            ));
        }

        if ($gateway === null) {
            $result->addViolation(new ValidationViolation(
                "{$payPrefix}.gateway",
                'gateway_reference_requires_gateway',
                "{$payPrefix}.gateway_reference needs {$payPrefix}.gateway to say whose id it is.",
            ));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $fields
     */
    private function validateDecimalFields(array $data, array $fields, string $prefix, ValidationResult $result): void
    {
        foreach ($fields as $field) {
            $value = $data[$field] ?? null;
            if (!is_numeric($value)) {
                $result->addViolation(new ValidationViolation(
                    "{$prefix}.{$field}",
                    'invalid_decimal',
                    "{$prefix}.{$field} must be a parseable numeric decimal string.",
                    null,
                    $value,
                ));
            }
        }
    }
}
