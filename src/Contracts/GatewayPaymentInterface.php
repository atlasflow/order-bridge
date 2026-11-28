<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Contracts;

/**
 * A payment taken through a card gateway or terminal provider that has its own id for it.
 *
 * Optional beside {@see PaymentInterface}, so existing implementers keep working: a payment
 * that does not implement it is serialised with `gateway: null, gateway_reference: null`.
 * `reference` stays the source system's own reference; `gateway_reference` is the provider's
 * id, so a refund taken anywhere can be sent back against the original payment.
 */
interface GatewayPaymentInterface
{
    /** The provider that took the payment, lower-case (e.g. "dojo", "adyen_cloud"); null when none. */
    public function getGateway(): ?string;

    /** The provider's own id for the payment (e.g. a payment intent id); null when none. */
    public function getGatewayReference(): ?string;
}
