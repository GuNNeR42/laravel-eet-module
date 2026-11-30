<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Actions;

use Carbon\CarbonImmutable;
use Gunner42\LaravelEetModule\Events\SaleDeadlineApproaching;
use Gunner42\LaravelEetModule\Events\SaleOverdue;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Services\ConfigurationValidator;

/**
 * Dispatches SaleOverdue once for an overdue sale (R44) and
 * SaleDeadlineApproaching once for a sale before the deadline (R110).
 *
 * @internal
 */
final class NotifyOverdueSale
{
    public function handle(Sale $sale): bool
    {
        return $this->overdue($sale) || $this->deadlineApproaching($sale);
    }

    private function overdue(Sale $sale): bool
    {
        if ($sale->overdue_notified_at !== null || ! $sale->isOverdue()) {
            return false;
        }

        $updated = Sale::query()
            ->whereKey($sale->id)
            ->whereNull('overdue_notified_at')
            ->overdue()
            ->update(['overdue_notified_at' => now(), 'updated_at' => now()]);

        if ($updated !== 1) {
            return false;
        }

        $sale->refresh();
        event(new SaleOverdue($sale));

        return true;
    }

    private function deadlineApproaching(Sale $sale): bool
    {
        $hours = ConfigurationValidator::warnBeforeHours();

        $now = CarbonImmutable::now()->startOfSecond();

        // cheap check before the conditional update; the update decides (whole seconds as in the scopes)
        if ($hours === null || $sale->deadline_warned_at !== null
            || $sale->deadline_at->lessThan($now) || ! $sale->deadline_at->subHours($hours)->lessThan($now)) {
            return false;
        }

        $updated = Sale::query()
            ->whereKey($sale->id)
            ->whereNull('deadline_warned_at')
            ->deadlineWithin($hours)
            ->update(['deadline_warned_at' => now(), 'updated_at' => now()]);

        if ($updated !== 1) {
            return false;
        }

        $sale->refresh();
        event(new SaleDeadlineApproaching($sale));

        return true;
    }
}
