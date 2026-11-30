<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Exceptions;

/**
 * resubmit() could not acquire the lock of the sale: another attempt is
 * running right now and nothing was changed (R45, R107).
 */
final class SaleLocked extends EetException
{
    public function __construct(public readonly int $saleId)
    {
        parent::__construct("The sale {$saleId} is locked by another running attempt.");
    }
}
