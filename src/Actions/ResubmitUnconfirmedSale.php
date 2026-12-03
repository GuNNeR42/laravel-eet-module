<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Actions;

use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Services\ResubmissionScheduler;
use Gunner42\LaravelEetModule\Services\SaleLock;
use Throwable;

/**
 * One attempt for a sale that is still Unconfirmed or stuck, decided under
 * the lock; never reopens a rejected sale (R43, R53, R63, R64). Used by the
 * job and by eet:resubmit without --sale. Returns null when nothing was sent,
 * otherwise the attempt and the host listener exception, which the caller
 * reports (R113).
 *
 * @internal
 */
final class ResubmitUnconfirmedSale
{
    public function __construct(
        private readonly SaleLock $lock,
        private readonly SendSaleAttempt $sendAttempt,
        private readonly ResubmissionScheduler $scheduler,
    ) {}

    /**
     * @return array{SubmissionAttempt, ?Throwable}|null
     */
    public function handle(Sale $sale): ?array
    {
        $lock = $this->lock->acquire($sale->id);

        if ($lock === null) {
            return null;
        }

        try {
            $sale->refresh();

            if (! $sale->isAwaitingResubmission()) {
                return null;
            }

            [$attempt, $listenerException] = $this->sendAttempt->handle($sale);
        } finally {
            $lock->release();
        }

        $this->scheduler->scheduleAfter($sale, $attempt, $listenerException);

        return [$attempt, $listenerException];
    }
}
