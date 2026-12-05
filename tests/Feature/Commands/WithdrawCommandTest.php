<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Events\SaleWithdrawn;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\ValueObjects\Amount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

/*
 * R119: eet:withdraw {sale} {--force}.
 */

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

function withdrawQuestion(Sale $sale): string
{
    return "Withdraw sale {$sale->getKey()}? It will never be sent to EET.";
}

it('withdraws a withdrawable sale with --force without asking and exits with 0 [R119]', function (): void {
    $sale = unsentSale();
    Event::fake([SaleWithdrawn::class]);

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--force' => true])
        ->assertExitCode(0);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
    Event::assertDispatchedTimes(SaleWithdrawn::class, 1);
});

it('prints the sale and withdraws it after the confirmation of the exact question [R119]', function (): void {
    // a distinctive ID: the output mock gives every line to the first expectation it contains
    $sale = Sale::factory()->unsent()->state([
        'id' => 4711,
        'sequence_number' => 'WD-77',
        'occurred_at' => '2026-11-20T10:00:00+01:00',
        'total_amount' => Amount::fromString('100.00'),
    ])->create();

    $this->artisan('eet:withdraw', ['sale' => '4711'])
        ->expectsOutputToContain((string) freshSale($sale)->eic)
        ->expectsOutputToContain('WD-77')
        ->expectsOutputToContain('2026-11-20T10:00:00+01:00')
        ->expectsOutputToContain('100.00')
        ->expectsOutputToContain('unconfirmed')
        ->expectsOutputToContain('4711')
        ->expectsConfirmation(withdrawQuestion($sale), 'yes')
        ->assertExitCode(0);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
});

it('changes nothing and exits with 1 when the question is declined [R119]', function (): void {
    $sale = unsentSale();

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey()])
        ->expectsConfirmation(withdrawQuestion($sale), 'no')
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
});

it('changes nothing and exits with 1 with --no-interaction and without --force [R119]', function (): void {
    $sale = unsentSale();

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--no-interaction' => true])
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
});

it('prints an error and exits with 1 for a sale ID that does not exist and changes nothing [R119]', function (): void {
    $sale = unsentSale();
    Event::fake([SaleWithdrawn::class]);

    $this->artisan('eet:withdraw', ['sale' => '999999', '--force' => true])
        ->expectsOutputToContain('999999')
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
        ->and(Sale::query()->count())->toBe(1)
        ->and(Sale::query()->where('status', SaleStatus::Withdrawn->value)->count())->toBe(0);
    Event::assertNotDispatched(SaleWithdrawn::class);
});

it('validates the configuration before it looks for the sale [R119, R68]', function (): void {
    config()->set('laravel-eet-module.lock_store', 'does-not-exist');

    $this->artisan('eet:withdraw', ['sale' => '999999', '--force' => true])
        ->expectsOutputToContain('lock_store')
        ->assertExitCode(1);
});

it('refuses a confirmed sale without asking, changes nothing and exits with 1 [R119, R117]', function (): void {
    $sale = Sale::factory()->confirmed()->create();

    // no expectsConfirmation(): an unexpected question fails the test
    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey()])
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Confirmed);
});

it('refuses a confirmed sale with --force as well [R119, R116]', function (): void {
    $sale = Sale::factory()->confirmed()->create();

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--force' => true])
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Confirmed);
});

it('exits with 1 and changes nothing while the lock of the sale is taken [R119, R116]', function (): void {
    $sale = unsentSale();
    Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get();

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--force' => true])
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
});

it('prints the configuration key and exits with 1 on an invalid configuration [R119, R68]', function (): void {
    $sale = unsentSale();
    config()->set('laravel-eet-module.lock_store', 'does-not-exist');

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--force' => true])
        ->expectsOutputToContain('lock_store')
        ->assertExitCode(1);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
});

it('reports a SaleWithdrawn listener exception, prints the R53 error line and exits with 1, the sale stays Withdrawn [R119, R116]', function (): void {
    Exceptions::fake();
    $sale = unsentSale();
    $thrown = new RuntimeException('Host listener failed');
    Event::listen(SaleWithdrawn::class, function () use ($thrown): void {
        throw $thrown;
    });

    $this->artisan('eet:withdraw', ['sale' => (string) $sale->getKey(), '--force' => true])
        ->expectsOutputToContain("Sale {$sale->getKey()} failed with an unexpected error; see the application log.")
        ->assertExitCode(1);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $thrown);
    expect(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
});
