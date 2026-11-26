<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Dto;

/**
 * Marks a line as part of a multi-buy offer group ("buy N, get M free").
 *
 * On a sale, the paid units travel as a `paid` line and the units the offer gave away as a
 * `free` line of the same SKU, priced at its normal unit price with a 100 % discount, so it
 * nets to zero and keeps its batch and passport. On a refund, a `clawback` line charges for
 * free units the customer keeps: same SKU, a negative unit price of `unitValue`, nothing
 * returned to stock.
 */
final readonly class MultiBuyDto
{
    public const string ROLE_PAID = 'paid';

    public const string ROLE_FREE = 'free';

    public const string ROLE_CLAWBACK = 'clawback';

    public const array ROLES = [self::ROLE_PAID, self::ROLE_FREE, self::ROLE_CLAWBACK];

    public function __construct(
        /** The offer's Core id (UUIDv7). */
        public string $offerId,
        /** Groups the lines that share one offer count: Core's group key, at most 128 characters. */
        public string $group,
        /** One of {@see self::ROLES}. */
        public string $role,
        /** The value of one free unit excluding VAT, at monetary scale (e.g. "10.0000"); what a clawback charges per unit. */
        public string $unitValue,
    ) {
    }
}
