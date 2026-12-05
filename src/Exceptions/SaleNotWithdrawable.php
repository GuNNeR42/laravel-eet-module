<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Exceptions;

/**
 * withdraw() refused the sale: it is not Unconfirmed or a message may have
 * been sent for it. Nothing was changed (R116, R117).
 */
final class SaleNotWithdrawable extends EetException
{
    public function __construct(public readonly int $saleId)
    {
        parent::__construct("The sale {$saleId} cannot be withdrawn.");
    }
}
