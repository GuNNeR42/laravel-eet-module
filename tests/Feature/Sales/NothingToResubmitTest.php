<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Actions\ResubmitSale as ResubmitSaleAction;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Exceptions\ActiveDatabaseTransaction;
use Gunner42\LaravelEetModule\Exceptions\InvalidConfiguration;
use Gunner42\LaravelEetModule\Exceptions\NothingToResubmit;
use Gunner42\LaravelEetModule\Exceptions\SaleLocked;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Jobs\ResubmitSale;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\AssertionFailedError;

/*
 * R115: resubmit() that finds nothing to send under the lock throws
 * NothingToResubmit (BREAKING in 2.2.0).
 */

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

/**
 * Calls the resubmission and returns the thrown NothingToResubmit.
 *
 * @param  Closure(): mixed  $resubmission
 */
function expectNothingToResubmit(Closure $resubmission): NothingToResubmit
{
    try {
        $resubmission();
    } catch (NothingToResubmit $exception) {
        return $exception;
    }

    throw new AssertionFailedError('NothingToResubmit was not thrown.');
}

function takeSaleLock(Sale $sale): void
{
    expect(Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get())->toBeTrue();
}

/**
 * A Pending factory sale without an attempt whose created_at lies 5 minutes back (stuck, R63).
 */
function stuckPendingFactorySale(): Sale
{
    $sale = Sale::factory()->create();
    DB::table('eet_sales')->where('id', $sale->getKey())->update(['created_at' => frozenNow()->subMinutes(5)->utc()]);

    return freshSale($sale);
}

it('throws NothingToResubmit with the sale ID and status for a sale with nothing to send and changes, sends, schedules and dispatches nothing [R115]', function (Closure $makeSale, string $status): void {
    /** @var Sale $sale */
    $sale = $makeSale();
    $attempts = attemptsOf($sale)->count();
    Eet::fake([FakeResponse::confirmed()]);
    fakeEetEvents();
    Queue::fake();

    $exception = expectNothingToResubmit(fn (): Sale => Eet::resubmit(freshSale($sale)));

    expect($exception->saleId)->toBe($sale->getKey())
        ->and($exception->status)->toBe(SaleStatus::from($status))
        ->and(freshSale($sale)->status)->toBe(SaleStatus::from($status))
        ->and(attemptsOf($sale))->toHaveCount($attempts)
        ->and(freshSale($sale)->isLocked())->toBeFalse();
    Eet::assertNothingSent();
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
})->with([
    'confirmed' => [fn (): Sale => Sale::factory()->confirmed()->create(), 'confirmed'],
    'verified' => [function (): Sale {
        config()->set('laravel-eet-module.mode', 'verification');
        Eet::fake();

        return register(cashRegister());
    }, 'verified'],
    'withdrawn' => [fn (): Sale => Sale::factory()->withdrawn()->create(), 'withdrawn'],
    'fresh pending' => [fn (): Sale => Sale::factory()->create(), 'pending'],
]);

it('gives a stuck Pending sale an attempt instead of throwing NothingToResubmit [R115, R63]', function (): void {
    $sale = stuckPendingFactorySale();
    Eet::fake([FakeResponse::confirmed()]);

    $returned = Eet::resubmit($sale);

    expect($returned->status)->toBe(SaleStatus::Confirmed)
        ->and(attemptsOf($sale))->toHaveCount(1);
});

it('throws NothingToResubmit from the ResubmitSale action as well [R115]', function (): void {
    $sale = Sale::factory()->confirmed()->create();
    Eet::fake();

    $exception = expectNothingToResubmit(fn (): mixed => app(ResubmitSaleAction::class)->handle(freshSale($sale)));

    expect($exception->saleId)->toBe($sale->getKey())
        ->and($exception->status)->toBe(SaleStatus::Confirmed)
        ->and(attemptsOf($sale))->toHaveCount(1);
    Eet::assertNothingSent();
});

it('decides by the status under the lock, not by the instance the host passed [R115]', function (): void {
    Eet::fake([FakeResponse::timeout()]);
    $sale = register(cashRegister());
    $stale = freshSale($sale);

    expect($stale->status)->toBe(SaleStatus::Unconfirmed);

    // a concurrent job confirmed the sale before resubmit() got the lock
    DB::table('eet_sales')->where('id', $sale->getKey())->update(['status' => SaleStatus::Confirmed->value]);

    $exception = expectNothingToResubmit(fn (): Sale => Eet::resubmit($stale));

    expect($exception->status)->toBe(SaleStatus::Confirmed)
        ->and(attemptsOf($sale))->toHaveCount(1);
    Eet::assertSentCount(1);
});

it('throws SaleLocked, not NothingToResubmit, for a confirmed sale whose lock is taken [R115, R107]', function (): void {
    $sale = Sale::factory()->confirmed()->create();
    Eet::fake();
    takeSaleLock($sale);

    expect(fn (): Sale => Eet::resubmit(freshSale($sale)))->toThrow(SaleLocked::class);
});

it('throws ActiveDatabaseTransaction, not NothingToResubmit, for a confirmed sale inside a host transaction [R115, R72]', function (): void {
    $sale = Sale::factory()->confirmed()->create();
    Eet::fake();

    expect(fn (): mixed => DB::transaction(fn (): Sale => Eet::resubmit(freshSale($sale))))->toThrow(ActiveDatabaseTransaction::class);
});

it('validates the configuration before it looks at the status [R115, R68]', function (): void {
    $sale = Sale::factory()->confirmed()->create();
    Eet::fake();
    config()->set('laravel-eet-module.mode', 'dry-run');

    try {
        Eet::resubmit(freshSale($sale));

        throw new AssertionFailedError('InvalidConfiguration was not thrown.');
    } catch (InvalidConfiguration $exception) {
        expect($exception->key)->toBe('mode');
    }
});

it('lets the job finish without an exception and without an attempt for a confirmed or withdrawn sale [R115, R43, R118]', function (Closure $makeSale): void {
    /** @var Sale $sale */
    $sale = $makeSale();
    $status = freshSale($sale)->status;
    Eet::fake();

    dispatch_sync(new ResubmitSale((int) $sale->getKey()));

    expect(attemptsOf($sale))->toHaveCount(1)
        ->and(freshSale($sale)->status)->toBe($status);
    Eet::assertNothingSent();
    Queue::assertNothingPushed();
})->with([
    'confirmed' => [fn (): Sale => Sale::factory()->confirmed()->create()],
    'withdrawn' => [fn (): Sale => Sale::factory()->withdrawn()->create()],
]);

it('lists a confirmed sale given by --sale as skipped with the exact line and exits with 0 [R115, R53]', function (): void {
    $sale = Sale::factory()->confirmed()->create();
    Eet::fake();

    $this->artisan('eet:resubmit', ['--sale' => [(string) $sale->getKey()]])
        ->expectsOutputToContain("Sale {$sale->getKey()} skipped: nothing to resubmit (confirmed).")
        ->assertExitCode(0);

    expect(attemptsOf($sale))->toHaveCount(1);
    Eet::assertNothingSent();
});

it('keeps register() returning an existing confirmed sale without an exception [R115, R26]', function (): void {
    Eet::fake();
    $cashRegister = cashRegister();
    $sale = register($cashRegister, saleData('1'));

    $again = register($cashRegister, saleData('1'));

    expect($again->getKey())->toBe($sale->getKey())
        ->and($again->status)->toBe(SaleStatus::Confirmed);
    Eet::assertSentCount(1);
});
