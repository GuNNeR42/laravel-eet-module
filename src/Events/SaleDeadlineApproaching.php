<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Events;

use Gunner42\LaravelEetModule\Models\Sale;

/**
 * A live production sale is still unconfirmed and its 48 h deadline ends
 * within overdue.warn_before_hours (R110).
 */
final class SaleDeadlineApproaching
{
    public function __construct(public readonly Sale $sale) {}
}
