<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Contracts;

/**
 * A line whose price was worked out by Atlas Core's price calculator, naming what made it.
 *
 * Optional beside {@see LineItemInterface}, so existing implementers keep working: a line that
 * does not implement it is serialised with `applied_discounts: null`. PHP interfaces cannot
 * carry a default method, so this follows {@see MultiBuyLineInterface}.
 *
 * The tags are Atlas Core's `PriceOrigin` vocabulary as strings (`price_list`, `sale_offer`,
 * `volume_discount`, `agent_commission`, `cost_floor`), plus `discount_voucher` when the order's
 * voucher was taken on top. A line carrying them states that its `unit_price` is the catalogue
 * price and its `discount` the calculator's discount from it, compounded with the voucher's:
 * 100 − (100 − calculator)(100 − voucher) / 100. A voucher-only line is `["discount_voucher"]`.
 */
interface AppliedDiscountsLineInterface
{
    /**
     * The calculator's tags for this line, or null when its price did not come from the
     * calculator (a price typed at the till, a gift card, a multi-buy free unit).
     *
     * @return list<string>|null
     */
    public function getAppliedDiscounts(): ?array;
}
