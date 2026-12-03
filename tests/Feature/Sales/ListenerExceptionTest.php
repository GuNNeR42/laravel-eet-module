<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Data\ReversalData;
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Enums\PreflightWarning;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Events\SaleConfirmed;
use Gunner42\LaravelEetModule\Events\SaleDeadlineApproaching;
use Gunner42\LaravelEetModule\Events\SaleOverdue;
use Gunner42\LaravelEetModule\Events\SalePreflightWarned;
use Gunner42\LaravelEetModule\Events\SaleRejected;
use Gunner42\LaravelEetModule\Events\SaleReopened;
use Gunner42\LaravelEetModule\Events\SaleUnconfirmed;
use Gunner42\LaravelEetModule\Events\SaleVerified;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Jobs\ResubmitSale;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Gunner42\LaravelEetModule\ValueObjects\Amount;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\AssertionFailedError;

/*
 * R113: an exception thrown by a listener of the host application.
 */

const UNEXPECTED_ERROR_LINE_4711 = 'Sale 4711 failed with an unexpected error; see the application log.';

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    // a production taxpayer without a configured production CN is itself an eet:status finding (R54, Q38)
    config()->set('laravel-eet-module.response_signer.production.common_name', 'EET produkcni prostredi');
});

/**
 * Lets every listener of the event throw the given exception, optionally only for some events.
 *
 * @param  class-string  $eventClass
 * @param  (Closure(object): bool)|null  $when
 */
function throwFromListener(string $eventClass, Throwable $exception, ?Closure $when = null): void
{
    Event::listen($eventClass, function (object $event) use ($exception, $when): void {
        if ($when === null || $when($event)) {
            throw $exception;
        }
    });
}

/**
 * Records every package sale event (class and sale ID) in the order of dispatch.
 *
 * @param  list<array{0: class-string, 1: int}>  $log
 */
function recordSaleEvents(array &$log): void
{
    $classes = [
        SaleConfirmed::class,
        SaleVerified::class,
        SaleRejected::class,
        SaleUnconfirmed::class,
        SaleReopened::class,
        SalePreflightWarned::class,
        SaleOverdue::class,
        SaleDeadlineApproaching::class,
    ];

    foreach ($classes as $class) {
        Event::listen($class, function (object $event) use (&$log): void {
            /** @var Sale $sale */
            $sale = $event->sale;
            $log[] = [$event::class, (int) $sale->getKey()];
        });
    }
}

/**
 * @param  list<array{0: class-string, 1: int}>  $log
 * @return list<class-string>
 */
function eventClasses(array $log): array
{
    return array_map(static fn (array $entry): string => $entry[0], $log);
}

/**
 * Calls the operation and returns what it threw.
 *
 * @param  Closure(): mixed  $operation
 */
function thrownBy(Closure $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new AssertionFailedError('Nothing was thrown.');
}

/**
 * Runs the last pushed ResubmitSale job synchronously, as a worker would.
 */
function runLastPushedResubmitJob(): void
{
    $job = Queue::pushed(ResubmitSale::class)->last();

    if (! $job instanceof ResubmitSale) {
        throw new AssertionFailedError('No ResubmitSale job was pushed.');
    }

    dispatch_sync($job);
}

/**
 * @return list<int|null>
 */
function pushedResubmitDelays(): array
{
    return Queue::pushed(ResubmitSale::class)->map(fn (ResubmitSale $job): ?int => jobDelay($job))->values()->all();
}

/**
 * The single stored sale (register() threw, so it did not return it).
 */
function onlySale(): Sale
{
    return Sale::query()->sole();
}

/**
 * A Pending sale without an attempt whose created_at lies 5 minutes back (stuck, R63).
 *
 * @param  array<string, mixed>  $attributes
 */
function stuckFactorySale(array $attributes = []): Sale
{
    $sale = Sale::factory()->state($attributes)->create();
    DB::table('eet_sales')->where('id', $sale->getKey())->update(['created_at' => frozenNow()->subMinutes(5)->utc()]);

    return freshSale($sale);
}

describe('after the attempt', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('schedules the resubmission once with the 60 s delay and then rethrows the same exception when a SaleUnconfirmed listener throws in register() [R113, R40]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => register(cashRegister()));

        $sale = onlySale();
        expect($caught)->toBe($thrown)
            ->and($sale->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and(pushedResubmitDelays())->toBe([60])
            ->and($sale->isLocked())->toBeFalse();
    });

    it('schedules the resubmission once with the 60 s delay and then rethrows the same exception when a SaleUnconfirmed listener throws in resubmit() [R113, R40]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = register(cashRegister());
        SubmissionAttempt::query()->where('sale_id', $sale->getKey())->delete();
        DB::table('eet_sales')->where('id', $sale->getKey())->update(['status' => SaleStatus::Pending->value]);
        $this->travelTo(frozenNow()->addSeconds(69));
        Queue::fake();
        Eet::fake([FakeResponse::timeout()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => Eet::resubmit(freshSale($sale)));

        expect($caught)->toBe($thrown)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and(pushedResubmitDelays())->toBe([60])
            ->and(freshSale($sale)->isLocked())->toBeFalse();
    });

    it('schedules the resubmission once with the 60 s delay and then rethrows the same exception when a SaleUnconfirmed listener throws in reverse() [R113, R40]', function (): void {
        Eet::fake([FakeResponse::confirmed(), FakeResponse::timeout()]);
        $original = register(cashRegister('CZ00000019', Environment::Production), saleData('P-1', frozenNow()->subHour()));
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => Eet::reverse($original, new ReversalData(cashRegister('CZ00000019', Environment::Production), 'S-1', frozenNow(), Amount::fromString('100.00'))));

        $reversal = Sale::query()->where('sequence_number', 'S-1')->sole();
        expect($caught)->toBe($thrown)
            ->and($reversal->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf($reversal))->toHaveCount(1)
            ->and(pushedResubmitDelays())->toBe([60])
            ->and($reversal->isLocked())->toBeFalse();
    });

    it('stops the other listeners of the same event when one listener throws [R113]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);
        $laterListenerCalls = 0;
        Event::listen(SaleUnconfirmed::class, function () use (&$laterListenerCalls): void {
            $laterListenerCalls++;
        });

        $caught = thrownBy(fn (): Sale => register(cashRegister()));

        expect($caught)->toBe($thrown)
            ->and($laterListenerCalls)->toBe(0)
            ->and(pushedResubmitDelays())->toBe([60]);
    });

    it('rethrows a SaleConfirmed listener exception from register() with the sale Confirmed and nothing scheduled [R113, R40]', function (): void {
        Eet::fake([FakeResponse::confirmed()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleConfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => register(cashRegister()));

        $sale = onlySale();
        expect($caught)->toBe($thrown)
            ->and($sale->status)->toBe(SaleStatus::Confirmed)
            ->and($sale->confirmation_code)->not->toBeNull()
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and($sale->isLocked())->toBeFalse();
        Queue::assertNothingPushed();
    });

    it('runs every listener of the transition event while the lock is held and schedules the job only after all of them returned [R113, R43]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $observed = [];
        foreach (['first', 'second'] as $name) {
            Event::listen(SaleUnconfirmed::class, function (SaleUnconfirmed $event) use (&$observed, $name): void {
                $observed[] = [$name, $event->sale->isLocked(), Queue::pushed(ResubmitSale::class)->count()];
            });
        }

        $sale = register(cashRegister());

        expect($observed)->toBe([['first', true, 0], ['second', true, 0]])
            ->and(pushedResubmitDelays())->toBe([60])
            ->and(freshSale($sale)->isLocked())->toBeFalse();
    });

    it('dispatches the transition event, SalePreflightWarned and SaleOverdue in this order with the lock held, before the job is scheduled [R113, R39, R43]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $observed = [];
        foreach ([SaleUnconfirmed::class, SalePreflightWarned::class, SaleOverdue::class] as $class) {
            Event::listen($class, function (object $event) use (&$observed): void {
                /** @var Sale $sale */
                $sale = $event->sale;
                $observed[] = [$event::class, $sale->isLocked(), Queue::pushed(ResubmitSale::class)->count()];
            });
        }

        // registration unit 5 gives UnusualRegistrationUnitNumber; occurred 49 h ago, so overdue after the attempt (R44)
        register(cashRegister('CZ00000019', Environment::Production, 5), saleData('1', frozenNow()->subHours(49)));

        expect($observed)->toBe([
            [SaleUnconfirmed::class, true, 0],
            [SalePreflightWarned::class, true, 0],
            [SaleOverdue::class, true, 0],
        ])->and(pushedResubmitDelays())->toBe([60]);
    });

    it('postpones SaleOverdue that a failing SaleUnconfirmed listener skipped to the next check [R113, R44]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $log = [];
        recordSaleEvents($log);
        throwFromListener(SaleUnconfirmed::class, new RuntimeException('Host listener failed'));

        thrownBy(fn (): Sale => register(cashRegister('CZ00000019', Environment::Production), saleData('1', frozenNow()->subHours(49))));

        $sale = onlySale();
        expect(eventClasses($log))->toBe([SaleUnconfirmed::class])
            ->and($sale->overdue_notified_at)->toBeNull()
            ->and(pushedResubmitDelays())->toBe([60]);

        runLastPushedResubmitJob();

        expect(eventClasses($log))->toBe([SaleUnconfirmed::class, SaleOverdue::class])
            ->and(freshSale($sale)->overdue_notified_at)->not->toBeNull()
            ->and(attemptsOf($sale))->toHaveCount(2);
    });

    it('keeps the stamp and never repeats the event when a SaleOverdue or SaleDeadlineApproaching listener throws [R113, R44, R110]', function (string $eventClass, int $hoursAgo, string $stamp): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $calls = 0;
        $thrown = new RuntimeException('Host listener failed');
        Event::listen($eventClass, function () use (&$calls, $thrown): void {
            $calls++;

            throw $thrown;
        });

        $caught = thrownBy(fn (): Sale => register(cashRegister('CZ00000019', Environment::Production), saleData('1', frozenNow()->subHours($hoursAgo))));

        $sale = onlySale();
        expect($caught)->toBe($thrown)
            ->and($calls)->toBe(1)
            ->and($sale->status)->toBe(SaleStatus::Unconfirmed)
            ->and($sale->{$stamp})->not->toBeNull()
            ->and(pushedResubmitDelays())->toBe([60]);

        runLastPushedResubmitJob();

        expect($calls)->toBe(1)
            ->and(attemptsOf($sale))->toHaveCount(2)
            ->and(pushedResubmitDelays())->toBe([60, 300]);
    })->with([
        'SaleOverdue' => [SaleOverdue::class, 49, 'overdue_notified_at'],
        'SaleDeadlineApproaching' => [SaleDeadlineApproaching::class, 45, 'deadline_warned_at'],
    ]);

    it('never dispatches the SalePreflightWarned that a failing transition event listener skipped [R113, R62]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $log = [];
        recordSaleEvents($log);
        throwFromListener(SaleUnconfirmed::class, new RuntimeException('Host listener failed'));

        thrownBy(fn (): Sale => register(cashRegister(), saleData(occurredAt: frozenNow()->addHours(3))));
        runLastPushedResubmitJob();

        $sale = onlySale();
        expect(eventClasses($log))->toBe([SaleUnconfirmed::class])
            ->and($sale->preflightWarnings())->toBe([PreflightWarning::SaleInFuture])
            ->and(attemptsOf($sale))->toHaveCount(2);
    });
});

describe('SalePreflightWarned in register() and reverse()', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('dispatches one SalePreflightWarned after SaleConfirmed, with the sale no longer Pending [R113, R62]', function (): void {
        Eet::fake();
        $log = [];
        recordSaleEvents($log);
        $warned = [];
        Event::listen(SalePreflightWarned::class, function (SalePreflightWarned $event) use (&$warned): void {
            $warned[] = [$event->warnings, freshSale($event->sale)->status];
        });

        $sale = register(cashRegister(), saleData(occurredAt: frozenNow()->addHours(3)));

        expect(eventClasses($log))->toBe([SaleConfirmed::class, SalePreflightWarned::class])
            ->and($warned)->toBe([[[PreflightWarning::SaleInFuture], SaleStatus::Confirmed]])
            ->and($sale->status)->toBe(SaleStatus::Confirmed);
    });

    it('rethrows a SalePreflightWarned listener exception from register() only after the sale was sent and confirmed [R113, R62]', function (): void {
        Eet::fake();
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SalePreflightWarned::class, $thrown);

        $caught = thrownBy(fn (): Sale => register(cashRegister(), saleData(occurredAt: frozenNow()->addHours(3))));

        $sale = onlySale();
        expect($caught)->toBe($thrown)
            ->and($sale->status)->toBe(SaleStatus::Confirmed)
            ->and($sale->preflightWarnings())->toBe([PreflightWarning::SaleInFuture])
            ->and(attemptsOf($sale))->toHaveCount(1);
        Eet::assertSentCount(1);
    });

    it('rethrows a SalePreflightWarned listener exception from reverse() only after the reversal was sent and confirmed [R113, R62]', function (): void {
        Eet::fake();
        $original = register(cashRegister('CZ00000019', Environment::Production), saleData('P-1', frozenNow()->subHour()));
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SalePreflightWarned::class, $thrown);

        $caught = thrownBy(fn (): Sale => Eet::reverse($original, new ReversalData(cashRegister('CZ00000019', Environment::Production), 'S-1', frozenNow()->addHours(3), Amount::fromString('100.00'))));

        $reversal = Sale::query()->where('sequence_number', 'S-1')->sole();
        expect($caught)->toBe($thrown)
            ->and($reversal->status)->toBe(SaleStatus::Confirmed)
            ->and($reversal->preflightWarnings())->toBe([PreflightWarning::SaleInFuture])
            ->and(attemptsOf($reversal))->toHaveCount(1);
        Eet::assertSentCount(2);
    });

    it('merges the validation warning and CertificateEicMismatch into one SalePreflightWarned in this order [R113, R62]', function (): void {
        failingEetService(-1);
        importFixture(taxpayer('CZ00000019'), 'playground/CZ683555118.pem');
        $warned = [];
        Event::listen(SalePreflightWarned::class, function (SalePreflightWarned $event) use (&$warned): void {
            $warned[] = $event->warnings;
        });

        register(cashRegister(), saleData(occurredAt: frozenNow()->addHours(3)));

        expect($warned)->toBe([[PreflightWarning::SaleInFuture, PreflightWarning::CertificateEicMismatch]]);
    });

    it('dispatches SalePreflightWarned once and leaves the sale Pending without an attempt when the lock is taken [R113, R62, R43]', function (): void {
        Eet::fake();
        // a concurrent process takes the lock right after the sale is stored (R43 allows tests to take it)
        Sale::created(function (Sale $sale): void {
            Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get();
        });
        $log = [];
        recordSaleEvents($log);
        $warned = [];
        Event::listen(SalePreflightWarned::class, function (SalePreflightWarned $event) use (&$warned): void {
            $warned[] = $event->warnings;
        });

        // register() does not throw SaleLocked (§1, R43): it returns the stored Pending sale
        $sale = register(cashRegister(), saleData(occurredAt: frozenNow()->addHours(3)));

        expect($sale->is(onlySale()))->toBeTrue();
        expect(eventClasses($log))->toBe([SalePreflightWarned::class])
            ->and($warned)->toBe([[PreflightWarning::SaleInFuture]])
            ->and($sale->status)->toBe(SaleStatus::Pending)
            ->and(attemptsOf($sale))->toHaveCount(0);
        Eet::assertNothingSent();
        Queue::assertNothingPushed();
    });
});

describe('before the attempt and repeated calls', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('rethrows a SaleReopened listener exception at once and leaves the sale reopened without an attempt or a job [R113, R64]', function (): void {
        Eet::fake([FakeResponse::error(4), FakeResponse::confirmed()]);
        $sale = register(cashRegister());
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleReopened::class, $thrown);

        $caught = thrownBy(fn (): Sale => Eet::resubmit(freshSale($sale)));

        expect($caught)->toBe($thrown)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(freshSale($sale)->reopened_at)->not->toBeNull()
            ->and(attemptsOf($sale))->toHaveCount(1);
        Eet::assertSentCount(1);
        Queue::assertNothingPushed();

        // the next resubmit() sends it
        expect(Eet::resubmit(freshSale($sale))->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });

    it('returns the stored sale for a repeated register() after a listener exception without an attempt, event or job [R113, R26]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $log = [];
        recordSaleEvents($log);
        throwFromListener(SaleUnconfirmed::class, new RuntimeException('Host listener failed'));
        thrownBy(fn (): Sale => register(cashRegister(), saleData('1')));

        $again = register(cashRegister(), saleData('1'));

        expect($again->getKey())->toBe(onlySale()->getKey())
            ->and($again->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf($again))->toHaveCount(1)
            ->and(eventClasses($log))->toBe([SaleUnconfirmed::class])
            ->and(pushedResubmitDelays())->toBe([60]);
        Eet::assertSentCount(1);
    });
});

describe('the ResubmitSale job', function (): void {
    beforeEach(function (): void {
        Queue::fake();
    });

    it('reports a SaleOverdue listener exception, ends successfully and schedules the next job exactly once [R113]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        register(cashRegister('CZ00000019', Environment::Production), saleData('1', frozenNow()));
        $this->travelTo(frozenNow()->addHours(49));
        Exceptions::fake();
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleOverdue::class, $thrown);

        runLastPushedResubmitJob();

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect(pushedResubmitDelays())->toBe([60, 300])
            ->and(attemptsOf(onlySale()))->toHaveCount(2)
            ->and(onlySale()->overdue_notified_at)->not->toBeNull();
    });

    it('reports a SaleConfirmed listener exception after a final outcome, ends successfully and schedules nothing [R113]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        register(cashRegister());
        Exceptions::fake();
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleConfirmed::class, $thrown);

        runLastPushedResubmitJob();

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect(onlySale()->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf(onlySale()))->toHaveCount(2)
            ->and(pushedResubmitDelays())->toBe([60]);
    });

    it('still throws an exception raised in the attempt outside of a listener, sending and scheduling nothing [R113, R29]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $sale = register(cashRegister());
        Eet::createMessageUuidsUsing(fn (): string => 'not-a-uuid');

        expect(fn (): mixed => runLastPushedResubmitJob())->toThrow(LogicException::class)
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and(pushedResubmitDelays())->toBe([60]);
        Eet::assertSentCount(1);
    });
});

describe('real synchronous queue', function (): void {
    it('schedules the job with the lock already released when a listener throws [R113, R40, R43]', function (): void {
        // the sync connection is allowed in tests (Q35) and runs the job at push time:
        // if the lock were still held, the job would do nothing (R43)
        Eet::fake([FakeResponse::timeout()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => register(cashRegister()));

        $sale = onlySale();
        expect($caught)->toBe($thrown)
            ->and($sale->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });

    it('schedules the job with the lock already released when a listener throws in resubmit() of a stuck Pending sale [R113, R40, R43, R63]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $sale = register(cashRegister());
        SubmissionAttempt::query()->where('sale_id', $sale->getKey())->delete();
        DB::table('eet_sales')->where('id', $sale->getKey())->update(['status' => SaleStatus::Pending->value]);
        $this->travelTo(frozenNow()->addSeconds(69));
        Eet::fake([FakeResponse::timeout()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown);

        $caught = thrownBy(fn (): Sale => Eet::resubmit(freshSale($sale)));

        expect($caught)->toBe($thrown)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });
});

describe('failing queue', function (): void {
    it('rethrows the scheduling exception and reports the listener exception when scheduling ResubmitSale fails after a listener threw [R113]', function (): void {
        $schedulingFailure = new RuntimeException('Queue push failed');
        Queue::extend('eet-failing', fn (): ConnectorInterface => new class($schedulingFailure) implements ConnectorInterface
        {
            public function __construct(private readonly Throwable $failure) {}

            public function connect(array $config): QueueContract
            {
                return new class($this->failure) extends NullQueue
                {
                    public function __construct(private readonly Throwable $failure) {}

                    public function push($job, $data = '', $queue = null): mixed
                    {
                        throw $this->failure;
                    }

                    public function later($delay, $job, $data = '', $queue = null): mixed
                    {
                        throw $this->failure;
                    }
                };
            }
        });
        config()->set('queue.connections.eet-failing', ['driver' => 'eet-failing']);
        config()->set('laravel-eet-module.resubmission.connection', 'eet-failing');
        Exceptions::fake();
        Eet::fake([FakeResponse::timeout()]);
        $listenerFailure = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $listenerFailure);

        $caught = thrownBy(fn (): Sale => register(cashRegister()));

        expect($caught)->toBe($schedulingFailure)
            ->and(onlySale()->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf(onlySale()))->toHaveCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $listenerFailure);
    });
});

describe('Artisan commands', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        Exceptions::fake();
    });

    it('lets eet:resubmit report a SaleConfirmed listener exception of the first sale, confirm both and exit with 1 [R113, R53]', function (bool $withSaleOption): void {
        $first = stuckFactorySale(['id' => 4711]);
        $second = stuckFactorySale(['id' => 4712]);
        Eet::fake([FakeResponse::confirmed(), FakeResponse::confirmed()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleConfirmed::class, $thrown, fn (SaleConfirmed $event): bool => $event->sale->is($first));

        $this->artisan('eet:resubmit', $withSaleOption ? ['--sale' => ['4711', '4712']] : [])
            ->expectsOutputToContain(UNEXPECTED_ERROR_LINE_4711)
            ->assertExitCode(1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect(freshSale($first)->status)->toBe(SaleStatus::Confirmed)
            ->and(freshSale($second)->status)->toBe(SaleStatus::Confirmed);
    })->with([
        'without --sale' => [false],
        'with --sale' => [true],
    ]);

    it('lets eet:resubmit exit with 0 for the same confirmed sales without a listener exception [R113, R53]', function (): void {
        stuckFactorySale(['id' => 4711]);
        stuckFactorySale(['id' => 4712]);
        Eet::fake([FakeResponse::confirmed(), FakeResponse::confirmed()]);

        $this->artisan('eet:resubmit')->assertExitCode(0);

        Exceptions::assertNothingReported();
    });

    it('lets eet:resubmit --sale report a SaleOverdue listener exception of a sale skipped because of SaleLocked and exit with 1 [R113, R53, R107]', function (bool $listenerThrows): void {
        $locked = Sale::factory()->overdue()->state(['id' => 4711])->create();
        Cache::store()->lock('laravel-eet-module:sale:4711', 120)->get();
        Eet::fake();
        $thrown = new RuntimeException('Host listener failed');

        if ($listenerThrows) {
            throwFromListener(SaleOverdue::class, $thrown);
        }

        // the error line names the sale; without an exception it is only listed as skipped
        $command = $this->artisan('eet:resubmit', ['--sale' => ['4711']]);
        $listenerThrows
            ? $command->expectsOutputToContain(UNEXPECTED_ERROR_LINE_4711)
            : $command->expectsOutputToContain('4711')->doesntExpectOutputToContain(UNEXPECTED_ERROR_LINE_4711);
        $command->assertExitCode($listenerThrows ? 1 : 0)->run();

        if ($listenerThrows) {
            Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        }
        expect(attemptsOf($locked))->toHaveCount(1)
            ->and(freshSale($locked)->overdue_notified_at)->not->toBeNull();
        Eet::assertNothingSent();
    })->with([
        'listener throws' => [true],
        'without an exception' => [false],
    ]);

    it('lets eet:resubmit give both sales one attempt and exactly one scheduled job when a SaleUnconfirmed listener throws for the first [R113, R53, R40]', function (): void {
        $first = stuckFactorySale(['id' => 4711]);
        $second = stuckFactorySale(['id' => 4712]);
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout(), FakeResponse::confirmed(), FakeResponse::confirmed()]);
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleUnconfirmed::class, $thrown, fn (SaleUnconfirmed $event): bool => $event->sale->is($first));

        $this->artisan('eet:resubmit')
            ->expectsOutputToContain(UNEXPECTED_ERROR_LINE_4711)
            ->assertExitCode(1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect(attemptsOf($first))->toHaveCount(1)
            ->and(attemptsOf($second))->toHaveCount(1)
            ->and(pushedResubmitDelays())->toBe([60, 60]);

        // each scheduled job resubmits a different sale
        foreach (Queue::pushed(ResubmitSale::class)->values()->all() as $job) {
            dispatch_sync($job);
        }

        expect(attemptsOf($first))->toHaveCount(2)
            ->and(attemptsOf($second))->toHaveCount(2);
    });

    it('lets eet:resubmit --sale --force report a SaleReopened listener exception without an attempt or a job and exit with 1 [R113, R64]', function (): void {
        $sale = Sale::factory()->rejected(3)->state(['id' => 4711])->create();
        Eet::fake();
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleReopened::class, $thrown);

        $this->artisan('eet:resubmit', ['--sale' => ['4711'], '--force' => true])
            ->expectsOutputToContain(UNEXPECTED_ERROR_LINE_4711)
            ->assertExitCode(1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(freshSale($sale)->reopened_at)->not->toBeNull()
            ->and(attemptsOf($sale))->toHaveCount(1);
        Eet::assertNothingSent();
        Queue::assertNothingPushed();
    });

    it('lets eet:status report a SaleDeadlineApproaching listener exception, warn the other sales and exit with 1 [R113, R54, R110]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        $occurredAt = frozenNow()->subHours(45)->setTimezone('Europe/Prague')->format('Y-m-d\TH:i:sP');
        $first = stuckFactorySale(['id' => 4711, 'occurred_at' => $occurredAt]);
        $second = stuckFactorySale(['id' => 4712, 'occurred_at' => $occurredAt]);
        $warned = [];
        Event::listen(SaleDeadlineApproaching::class, function (SaleDeadlineApproaching $event) use (&$warned): void {
            $warned[] = (int) $event->sale->getKey();
        });
        $thrown = new RuntimeException('Host listener failed');
        throwFromListener(SaleDeadlineApproaching::class, $thrown, fn (SaleDeadlineApproaching $event): bool => $event->sale->is($first));

        $this->artisan('eet:status')
            ->expectsOutputToContain(UNEXPECTED_ERROR_LINE_4711)
            ->assertExitCode(1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
        expect($warned)->toContain(4712)
            ->and(freshSale($second)->deadline_warned_at)->not->toBeNull()
            ->and(freshSale($first)->deadline_warned_at)->not->toBeNull();

        // without an exception (both are warned now) eet:status exits with 0
        $this->artisan('eet:status')->assertExitCode(0);
    });
});
