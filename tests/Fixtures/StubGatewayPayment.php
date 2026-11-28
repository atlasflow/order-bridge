<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Tests\Fixtures;

use Atlasflow\OrderBridge\Contracts\GatewayPaymentInterface;
use Atlasflow\OrderBridge\Contracts\PaymentInterface;

/** A card payment that names the provider and its id for it. */
final class StubGatewayPayment implements PaymentInterface, GatewayPaymentInterface
{
    public function __construct(
        public ?string $gateway = 'dojo',
        public ?string $gatewayReference = 'pi_sandbox_123',
        public string $amount = '119.0380',
        public ?string $reference = 'CS261128101500ABCDEFGH',
    ) {
    }

    public function getMethod(): string
    {
        return 'card';
    }

    public function getAmount(): string
    {
        return $this->amount;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function getDate(): string
    {
        return '2026-03-21T10:44:11Z';
    }

    public function getGateway(): ?string
    {
        return $this->gateway;
    }

    public function getGatewayReference(): ?string
    {
        return $this->gatewayReference;
    }
}
