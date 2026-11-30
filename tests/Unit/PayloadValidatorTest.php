<?php

declare(strict_types=1);

use Atlasflow\OrderBridge\Tests\Fixtures\ExamplePayload;
use Atlasflow\OrderBridge\Validator\PayloadValidator;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** @return array<string, mixed> */
function validPayload(): array
{
    return ExamplePayload::valid();
}

/** @param array<string, mixed> $payload */
function validate(array $payload): \Atlasflow\OrderBridge\Validator\ValidationResult
{
    return (new PayloadValidator())->validate($payload);
}

function hasViolation(\Atlasflow\OrderBridge\Validator\ValidationResult $result, string $rule): bool
{
    foreach ($result->getViolations() as $v) {
        if ($v->rule === $rule) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// §5.1 Envelope
// ---------------------------------------------------------------------------

describe('§5.1 envelope validation', function () {
    it('passes the canonical example payload', function () {
        expect(validate(validPayload())->isValid())->toBeTrue();
    });

    it('rejects wrong schema_version', function () {
        $payload = validPayload();
        $payload['schema_version'] = '1.3.3';
        expect(hasViolation(validate($payload), 'schema_version_mismatch'))->toBeTrue();
    });

    it('accepts a 1.4.3 payload, which has no applied_discounts key', function () {
        $payload = validPayload();
        $payload['schema_version'] = '1.4.3';
        foreach ($payload['orders'][0]['items'] as $i => $item) {
            unset($payload['orders'][0]['items'][$i]['applied_discounts']);
        }
        expect(validate($payload)->isValid())->toBeTrue();
    });

    it('rejects missing schema_version', function () {
        $payload = validPayload();
        unset($payload['schema_version']);
        expect(hasViolation(validate($payload), 'schema_version_mismatch'))->toBeTrue();
    });

    it('rejects a future generated_at timestamp', function () {
        $payload = validPayload();
        $payload['generated_at'] = '2099-01-01T00:00:00Z';
        expect(hasViolation(validate($payload), 'generated_at_in_future'))->toBeTrue();
    });

    it('rejects a malformed generated_at', function () {
        $payload = validPayload();
        $payload['generated_at'] = 'not-a-date';
        expect(hasViolation(validate($payload), 'invalid_iso8601_timestamp'))->toBeTrue();
    });

    it('rejects an invalid trigger', function () {
        $payload = validPayload();
        $payload['trigger'] = 'unknown';
        expect(hasViolation(validate($payload), 'invalid_trigger'))->toBeTrue();
    });

    it('accepts all valid trigger values', function () {
        foreach (['realtime', 'eod_batch', 'manual', 'offline_flush', 'push', 'query'] as $trigger) {
            $payload = validPayload();
            $payload['trigger'] = $trigger;
            expect(validate($payload)->isValid())->toBeTrue("Trigger '{$trigger}' should be valid.");
        }
    });

    it('rejects an empty orders array', function () {
        $payload = validPayload();
        $payload['orders'] = [];
        expect(hasViolation(validate($payload), 'orders_non_empty'))->toBeTrue();
    });

    it('rejects a malformed transfer_id', function () {
        $payload = validPayload();
        $payload['transfer_id'] = 'not-a-uuid';
        expect(hasViolation(validate($payload), 'invalid_uuid_v4'))->toBeTrue();
    });

    it('accepts a valid UUID v4 transfer_id', function () {
        $payload = validPayload();
        $payload['transfer_id'] = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d';
        expect(validate($payload)->isValid())->toBeTrue();
    });

    it('accepts payload without transfer_id (Core export)', function () {
        $payload = validPayload();
        unset($payload['transfer_id']);
        expect(validate($payload)->isValid())->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// §5.2 Order validation
// ---------------------------------------------------------------------------

describe('§5.2 order validation', function () {
    it('rejects when items array is empty', function () {
        $payload = validPayload();
        $payload['orders'][0]['items'] = [];
        expect(hasViolation(validate($payload), 'items_non_empty'))->toBeTrue();
    });

    it('rejects when payments array is empty', function () {
        $payload = validPayload();
        $payload['orders'][0]['payments'] = [];
        expect(hasViolation(validate($payload), 'payments_non_empty'))->toBeTrue();
    });

    it('rejects when payment sum does not equal grand_total', function () {
        $payload = validPayload();
        $payload['orders'][0]['payments'][0]['amount'] = '1.0000';
        expect(hasViolation(validate($payload), 'payment_sum_mismatch'))->toBeTrue();
    });

    it('rejects a refund order without refund_of', function () {
        $payload = validPayload();
        $payload['orders'][0]['status'] = 'refund';
        $payload['orders'][0]['totals']['refund_of'] = null;
        expect(hasViolation(validate($payload), 'refund_of_required'))->toBeTrue();
    });

    it('accepts a valid refund order with refund_of', function () {
        $payload = validPayload();
        $payload['orders'][0]['status'] = 'refund';
        $payload['orders'][0]['totals']['refund_of'] = 'core-order-uuid-abc123';
        expect(validate($payload)->isValid())->toBeTrue();
    });

    it('rejects account payment when customer is not registered', function () {
        $payload = validPayload();
        $payload['orders'][0]['customer'] = ['type' => 'anonymous'];
        $payload['orders'][0]['payments'][0]['method'] = 'account';
        expect(hasViolation(validate($payload), 'account_payment_requires_registered_customer'))->toBeTrue();
    });

    it('accepts account payment when customer is registered', function () {
        $payload = validPayload();
        $payload['orders'][0]['payments'][0]['method'] = 'account';
        // customer is already 'registered' in the example fixture
        expect(validate($payload)->isValid())->toBeTrue();
    });

    it('rejects an invalid order status', function () {
        $payload = validPayload();
        $payload['orders'][0]['status'] = 'completed';
        expect(hasViolation(validate($payload), 'invalid_status'))->toBeTrue();
    });

    it('accepts all valid status values', function () {
        foreach (['pos', 'order'] as $status) {
            $payload = validPayload();
            $payload['orders'][0]['status'] = $status;
            expect(validate($payload)->isValid())->toBeTrue("Status '{$status}' should be valid.");
        }
    });
});

// ---------------------------------------------------------------------------
// §5.3 Line item arithmetic
// ---------------------------------------------------------------------------

describe('§5.3 line item arithmetic', function () {
    it('rejects a non-numeric line_ex_vat', function () {
        $payload = validPayload();
        $payload['orders'][0]['items'][0]['line_ex_vat'] = 'not-a-number';
        expect(hasViolation(validate($payload), 'invalid_decimal'))->toBeTrue();
    });

    it('rejects line_ex_vat outside tolerance', function () {
        $payload = validPayload();
        $payload['orders'][0]['items'][0]['line_ex_vat'] = '99.9999';
        // Adjust totals to avoid cascading failures on other rules
        $payload['orders'][0]['totals']['items_net'] = '99.9999';
        $payload['orders'][0]['totals']['grand_total'] = '142.3378';
        $payload['orders'][0]['payments'][0]['amount'] = '142.3378';
        expect(hasViolation(validate($payload), 'line_ex_vat_arithmetic'))->toBeTrue();
    });

    it('rejects line_vat outside tolerance', function () {
        $payload = validPayload();
        $payload['orders'][0]['items'][0]['vat_rate'] = '20.00';
        $payload['orders'][0]['items'][0]['line_vat'] = '99.0000'; // wrong
        expect(hasViolation(validate($payload), 'line_vat_arithmetic'))->toBeTrue();
    });

    it('rejects when items_net does not match sum of line_ex_vat', function () {
        $payload = validPayload();
        $payload['orders'][0]['totals']['items_net'] = '99.0000';
        $payload['orders'][0]['totals']['grand_total'] = '141.3379';
        $payload['orders'][0]['payments'][0]['amount'] = '141.3379';
        expect(hasViolation(validate($payload), 'items_net_mismatch'))->toBeTrue();
    });

    it('rejects when total_vat does not match sum of all VAT', function () {
        $payload = validPayload();
        $payload['orders'][0]['totals']['total_vat'] = '99.0000';
        $payload['orders'][0]['totals']['grand_total'] = '210.6880';
        $payload['orders'][0]['payments'][0]['amount'] = '210.6880';
        expect(hasViolation(validate($payload), 'total_vat_mismatch'))->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// §5.3 Ancillary arithmetic
// ---------------------------------------------------------------------------

describe('§5.3 ancillary arithmetic', function () {
    it('rejects total_ex_vat outside tolerance', function () {
        $payload = validPayload();
        $payload['orders'][0]['ancillaries'][0]['total_ex_vat'] = '3.9990'; // stale wrong value
        expect(hasViolation(validate($payload), 'total_ex_vat_arithmetic'))->toBeTrue();
    });

    it('rejects total_vat outside tolerance', function () {
        $payload = validPayload();
        $payload['orders'][0]['ancillaries'][0]['total_vat'] = '99.0000';
        expect(hasViolation(validate($payload), 'total_vat_arithmetic'))->toBeTrue();
    });

    it('rejects ancillaries_net mismatch', function () {
        $payload = validPayload();
        $payload['orders'][0]['totals']['ancillaries_net'] = '99.0000';
        expect(hasViolation(validate($payload), 'ancillaries_net_mismatch'))->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// §5.3 Totals
// ---------------------------------------------------------------------------

describe('§5.3 grand_total arithmetic', function () {
    it('rejects grand_total outside tolerance', function () {
        $payload = validPayload();
        $payload['orders'][0]['totals']['grand_total'] = '1.0000';
        $payload['orders'][0]['payments'][0]['amount'] = '1.0000';
        expect(hasViolation(validate($payload), 'grand_total_arithmetic'))->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// ValidationResult::assertValid
// ---------------------------------------------------------------------------

describe('ValidationResult::assertValid', function () {
    it('does not throw on a valid payload', function () {
        $result = validate(validPayload());
        $result->assertValid(); // must not throw
        expect($result->isValid())->toBeTrue();
    });

    it('throws ValidationException on an invalid payload', function () {
        $payload = validPayload();
        $payload['schema_version'] = 'bad';
        $result = validate($payload);
        expect(fn () => $result->assertValid())
            ->toThrow(\Atlasflow\OrderBridge\Exceptions\ValidationException::class);
    });
});

// ---------------------------------------------------------------------------
// Optional order-level discount voucher
// ---------------------------------------------------------------------------

describe('discount_voucher validation', function () {
    /** @return array<string, mixed> */
    function payloadWithVoucher(mixed $voucher): array
    {
        $payload = validPayload();
        $payload['orders'][0]['discount_voucher'] = $voucher;

        return $payload;
    }

    it('accepts an absent or null voucher', function () {
        expect(validate(validPayload())->isValid())->toBeTrue();
        expect(validate(payloadWithVoucher(null))->isValid())->toBeTrue();
    });

    it('accepts a well-formed voucher, including the 64-char and 100 boundaries', function () {
        expect(validate(payloadWithVoucher(['code' => 'SPRING10', 'percentage' => '10.000000']))->isValid())->toBeTrue();
        expect(validate(payloadWithVoucher(['code' => str_repeat('A', 64), 'percentage' => '100.000000']))->isValid())->toBeTrue();
    });

    it('rejects an empty or over-long code', function () {
        expect(hasViolation(validate(payloadWithVoucher(['code' => '', 'percentage' => '10.000000'])), 'invalid_discount_voucher_code'))->toBeTrue();
        expect(hasViolation(validate(payloadWithVoucher(['code' => str_repeat('A', 65), 'percentage' => '10.000000'])), 'invalid_discount_voucher_code'))->toBeTrue();
    });

    it('rejects a percentage of zero, above 100, non-numeric, or at the wrong scale', function (string $percentage) {
        $result = validate(payloadWithVoucher(['code' => 'X', 'percentage' => $percentage]));
        expect(hasViolation($result, 'invalid_discount_voucher_percentage'))->toBeTrue();
    })->with(['0.000000', '100.000001', 'abc', '10', '10.00', '10.0000000', '-5.000000', "10.000000\n"]);

    it('rejects a voucher that is not an object', function () {
        expect(hasViolation(validate(payloadWithVoucher('SPRING10')), 'invalid_discount_voucher'))->toBeTrue();
    });
});

describe('address_id validation (ADR-0037)', function () {
    $address = ['line1' => '1 High St', 'city' => 'Richmond', 'postcode' => 'TW9 1AA', 'country' => 'GB'];

    it('accepts a UUIDv7 address_id and parses it unchanged', function () use ($address) {
        $payload = validPayload();
        $payload['orders'][0]['fulfilment'] = ['type' => 'delivery', 'delivery_address' => $address + ['address_id' => '019a0000-0000-7000-8000-000000000007']];

        expect(validate($payload)->isValid())->toBeTrue()
            ->and((new \Atlasflow\OrderBridge\Parser\InboundParser())->parse($payload)->orders[0]->fulfilment->deliveryAddress?->addressId)
            ->toBe('019a0000-0000-7000-8000-000000000007');
    });

    it('rejects an integer or non-v7 address_id on either address', function (mixed $id, string $where) use ($address) {
        $payload = validPayload();
        if ($where === 'delivery') {
            $payload['orders'][0]['fulfilment'] = ['type' => 'delivery', 'delivery_address' => $address + ['address_id' => $id]];
        } else {
            $payload['orders'][0]['customer']['address'] = $address + ['address_id' => $id];
        }

        expect(hasViolation(validate($payload), 'invalid_address_id'))->toBeTrue();
    })->with([
        'integer, delivery' => [7, 'delivery'],
        'v4, customer' => ['a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d', 'customer'],
    ]);
});

// ---------------------------------------------------------------------------
// Optional multi-buy line marker
// ---------------------------------------------------------------------------

describe('multi_buy validation', function () {
    /** @return array<string, mixed> */
    function payloadWithMultiBuy(mixed $multiBuy, array $line = []): array
    {
        $payload = validPayload();
        $payload['orders'][0]['items'][0] = array_merge($payload['orders'][0]['items'][0], $line, ['multi_buy' => $multiBuy]);

        return $payload;
    }

    function multiBuyMarker(string $role = 'paid'): array
    {
        return ['offer_id' => '0193a1b2-0000-7000-8000-000000000001', 'group' => 'g1', 'role' => $role, 'unit_value' => '42.6100'];
    }

    it('accepts an absent or null marker and a well-formed paid one', function () {
        expect(validate(payloadWithMultiBuy(null))->isValid())->toBeTrue()
            ->and(validate(payloadWithMultiBuy(multiBuyMarker()))->isValid())->toBeTrue();
    });

    it('rejects a marker that is not an object, an unknown role and a missing group', function () {
        expect(hasViolation(validate(payloadWithMultiBuy('x')), 'invalid_multi_buy'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithMultiBuy(['role' => 'gift'] + multiBuyMarker())), 'invalid_multi_buy_role'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithMultiBuy(['group' => ''] + multiBuyMarker())), 'invalid_multi_buy_group'))->toBeTrue();
    });

    it('requires a free line to carry a 100 % discount', function () {
        expect(hasViolation(validate(payloadWithMultiBuy(multiBuyMarker('free'))), 'multi_buy_free_not_free'))->toBeTrue();
    });

    it('keeps clawback lines to refunds, at a negative unit price', function () {
        expect(hasViolation(validate(payloadWithMultiBuy(multiBuyMarker('clawback'))), 'multi_buy_clawback_refund_only'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithMultiBuy(multiBuyMarker('clawback'))), 'multi_buy_clawback_not_negative'))->toBeTrue();
    });
});

describe('a refund that claws back multi-buy free units', function () {
    /** A paid unit returned at 10.00 against a free unit kept at 10.00: the refund nets to zero. */
    function zeroClawbackRefund(string $clawbackPrice = '-10.0000'): array
    {
        $payload = validPayload();
        $order = &$payload['orders'][0];
        $order['status'] = 'refund';
        $base = $order['items'][0];
        $marker = ['offer_id' => '0193a1b2-0000-7000-8000-000000000001', 'group' => 'g1', 'unit_value' => '10.0000'];
        $order['items'] = [
            array_merge($base, ['qty' => 1, 'unit_price' => '10.0000', 'discount' => '0.000000', 'vat_rate' => '0.00', 'line_ex_vat' => '10.0000', 'line_vat' => '0.0000', 'multi_buy' => $marker + ['role' => 'paid']]),
            array_merge($base, ['qty' => 1, 'unit_price' => $clawbackPrice, 'discount' => '0.000000', 'vat_rate' => '0.00', 'line_ex_vat' => $clawbackPrice, 'line_vat' => '0.0000', 'multi_buy' => $marker + ['role' => 'clawback']]),
        ];
        $order['ancillaries'] = [];
        $net = bcadd('10.0000', $clawbackPrice, 4);
        $order['totals'] = array_merge($order['totals'], ['items_net' => $net, 'ancillaries_net' => '0.0000', 'total_vat' => '0.0000', 'grand_total' => $net, 'refund_of' => 'core-order-uuid-abc123']);
        $order['payments'] = [];
        unset($order);

        return $payload;
    }

    it('accepts a refund of exactly zero', function () {
        $result = validate(zeroClawbackRefund());

        expect(hasViolation($result, 'refund_amounts_positive'))->toBeFalse()
            ->and(hasViolation($result, 'multi_buy_clawback_not_negative'))->toBeFalse()
            ->and(hasViolation($result, 'payments_non_empty'))->toBeFalse()
            ->and($result->isValid())->toBeTrue();
    });

    it('still refuses a refund that comes to less than zero', function () {
        expect(hasViolation(validate(zeroClawbackRefund('-12.0000')), 'refund_amounts_positive'))->toBeTrue();
    });
});

// ---------------------------------------------------------------------------
// Payment gateway link (2.2.0)
// ---------------------------------------------------------------------------

describe('payment gateway link', function () {
    it('accepts a payment without gateway keys, with nulls, and with both set', function () {
        foreach ([[], ['gateway' => null, 'gateway_reference' => null], ['gateway' => 'adyen_cloud', 'gateway_reference' => 'BV0q001643892070000.VK9DRSLLRCQ2WN82']] as $fields) {
            $payload = validPayload();
            $payload['orders'][0]['payments'][0] = [...$payload['orders'][0]['payments'][0], ...$fields];
            expect(validate($payload)->isValid())->toBeTrue();
        }
    });

    it('rejects a malformed gateway', function (mixed $gateway) {
        $payload = validPayload();
        $payload['orders'][0]['payments'][0]['gateway'] = $gateway;
        expect(hasViolation(validate($payload), 'invalid_gateway'))->toBeTrue();
    })->with([['Dojo'], ['adyen cloud'], [''], [12], [str_repeat('a', 33)]]);

    it('rejects an empty or over-long gateway_reference', function (mixed $reference) {
        $payload = validPayload();
        $payload['orders'][0]['payments'][0]['gateway'] = 'dojo';
        $payload['orders'][0]['payments'][0]['gateway_reference'] = $reference;
        expect(hasViolation(validate($payload), 'invalid_gateway_reference'))->toBeTrue();
    })->with([[''], ['   '], [42], [str_repeat('x', 256)]]);

    it('rejects a gateway_reference that does not say whose it is', function () {
        $payload = validPayload();
        $payload['orders'][0]['payments'][0]['gateway_reference'] = 'pi_sandbox_123';
        expect(hasViolation(validate($payload), 'gateway_reference_requires_gateway'))->toBeTrue();
    });
});

describe('applied_discounts validation', function () {
    /** @return array<string, mixed> */
    function payloadWithAppliedDiscounts(mixed $tags): array
    {
        $payload = validPayload();
        $payload['orders'][0]['items'][0]['applied_discounts'] = $tags;

        return $payload;
    }

    it('accepts null, an empty list, a list of tags and a voucher tag', function () {
        expect(validate(payloadWithAppliedDiscounts(null))->isValid())->toBeTrue()
            ->and(validate(payloadWithAppliedDiscounts([]))->isValid())->toBeTrue()
            ->and(validate(payloadWithAppliedDiscounts(['price_list', 'volume_discount']))->isValid())->toBeTrue()
            ->and(validate(payloadWithAppliedDiscounts(['price_list', 'discount_voucher']))->isValid())->toBeTrue()
            ->and(validate(payloadWithAppliedDiscounts(['discount_voucher']))->isValid())->toBeTrue();
    });

    it('refuses a value that is not a list of tags', function () {
        expect(hasViolation(validate(payloadWithAppliedDiscounts('price_list')), 'invalid_applied_discounts'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithAppliedDiscounts(['a' => 'price_list'])), 'invalid_applied_discounts'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithAppliedDiscounts(['Price List'])), 'invalid_applied_discount'))->toBeTrue()
            ->and(hasViolation(validate(payloadWithAppliedDiscounts([7])), 'invalid_applied_discount'))->toBeTrue();
    });

    it('refuses a tag named twice', function () {
        expect(hasViolation(validate(payloadWithAppliedDiscounts(['price_list', 'price_list'])), 'duplicate_applied_discount'))->toBeTrue();
    });
});
