<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Events;

use Gunner42\LaravelEetModule\Models\Sale;

/**
 * An unsent sale was withdrawn (R116).
 */
final class SaleWithdrawn
{
    public function __construct(public readonly Sale $sale) {}
}
