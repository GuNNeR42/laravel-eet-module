<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Exceptions;

use Gunner42\LaravelEetModule\Enums\SaleStatus;

/**
 * resubmit() found nothing to send under the lock: the sale is Confirmed,
 * Verified, Withdrawn or a fresh Pending one. Nothing was changed (R45,
 * R115).
 */
final class NothingToResubmit extends EetException
{
    public function __construct(public readonly int $saleId, public readonly SaleStatus $status)
    {
        parent::__construct("The sale {$saleId} has nothing to resubmit ({$status->value}).");
    }
}
