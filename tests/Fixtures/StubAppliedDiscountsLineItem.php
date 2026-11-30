<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Tests\Fixtures;

use Atlasflow\OrderBridge\Contracts\AppliedDiscountsLineInterface;
use Atlasflow\OrderBridge\Contracts\LineItemInterface;
use Atlasflow\OrderBridge\Dto\NoteDto;

/** A line that carries the price calculator's tags; every other value is the plain stub's. */
final class StubAppliedDiscountsLineItem implements LineItemInterface, AppliedDiscountsLineInterface
{
    public function __construct(
        private readonly StubLineItem $line,
        /** @var list<string>|null */
        private readonly ?array $appliedDiscounts,
    ) {
    }

    public function getSku(): string
    {
        return $this->line->getSku();
    }

    public function getName(): string
    {
        return $this->line->getName();
    }

    public function getQty(): int|float
    {
        return $this->line->getQty();
    }

    public function getUom(): string
    {
        return $this->line->getUom();
    }

    public function getUnitPrice(): string
    {
        return $this->line->getUnitPrice();
    }

    public function getDiscount(): string
    {
        return $this->line->getDiscount();
    }

    public function getVatRate(): string
    {
        return $this->line->getVatRate();
    }

    public function getBatch(): ?string
    {
        return $this->line->getBatch();
    }

    public function getPassport(): ?string
    {
        return $this->line->getPassport();
    }

    public function getGiftcardCode(): ?string
    {
        return $this->line->getGiftcardCode();
    }

    public function getNotes(): ?NoteDto
    {
        return $this->line->getNotes();
    }

    /** @return list<string>|null */
    public function getAppliedDiscounts(): ?array
    {
        return $this->appliedDiscounts;
    }
}
