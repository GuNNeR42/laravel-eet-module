<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Actions;

use Gunner42\LaravelEetModule\Enums\AttemptOutcome;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Events\SaleWithdrawn;
use Gunner42\LaravelEetModule\Exceptions\SaleLocked;
use Gunner42\LaravelEetModule\Exceptions\SaleNotWithdrawable;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Services\ConfigurationValidator;
use Gunner42\LaravelEetModule\Services\DatabaseTransactionGuard;
use Gunner42\LaravelEetModule\Services\SaleLock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Withdraws an Unconfirmed sale from which no message was sent (R116, R117):
 * configuration, host transaction (R72), lock (R43), the condition under
 * the lock, then Unconfirmed → Withdrawn and SaleWithdrawn before the lock
 * is released. A listener exception is passed on after the release.
 */
final class WithdrawSale
{
    public function __construct(
        private readonly ConfigurationValidator $configuration,
        private readonly DatabaseTransactionGuard $transactions,
        private readonly SaleLock $lock,
    ) {}

    public function handle(Sale $sale): Sale
    {
        $this->configuration->forWithdrawal();
        $this->transactions->ensureNoTransaction();

        $lock = $this->lock->acquire($sale->id);

        if ($lock === null) {
            throw new SaleLocked($sale->id);
        }

        try {
            $sale->refresh();

            if (! $sale->isWithdrawable()) {
                throw new SaleNotWithdrawable($sale->id);
            }

            // the R117 condition again in the same statement
            $updated = Sale::query()
                ->whereKey($sale->id)
                ->where('status', SaleStatus::Unconfirmed->value)
                ->whereHas('attempts')
                ->whereDoesntHave('attempts', static function (Builder $attempts): void {
                    /** @var Builder<SubmissionAttempt> $attempts */
                    $attempts->where('outcome', '!=', AttemptOutcome::CertificateUnavailable->value);
                })
                ->update(['status' => SaleStatus::Withdrawn->value, 'updated_at' => now()]);

            if ($updated !== 1) {
                throw new SaleNotWithdrawable($sale->id);
            }

            event(new SaleWithdrawn($sale->refresh()));
        } finally {
            $lock->release();
        }

        return $sale;
    }
}
