<?php

declare(strict_types=1);

namespace Atlasflow\OrderBridge\Contracts;

use Atlasflow\OrderBridge\Dto\MultiBuyDto;

/**
 * A line that can belong to a multi-buy offer group.
 *
 * Optional beside {@see LineItemInterface}, so existing implementers keep working: a line that
 * does not implement it is serialised with `multi_buy: null`.
 */
interface MultiBuyLineInterface
{
    /** The offer group this line belongs to, or null when it is not part of one. */
    public function getMultiBuy(): ?MultiBuyDto;
}
