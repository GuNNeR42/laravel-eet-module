<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Gunner42\LaravelEetModule\Data\ReversalData;
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Gunner42\LaravelEetModule\ValueObjects\Amount;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;

/*
 * R112: the package models behave the same whether the host keeps the default
 * Date factory or calls Date::use(CarbonImmutable::class) in boot(). Every
 * test runs with both factories.
 */

dataset('host date factories', [
    'default factory' => [null],
    'Date::use(CarbonImmutable)' => [CarbonImmutable::class],
]);

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

afterEach(function (): void {
    Date::useDefault();
});

/**
 * @param  class-string<CarbonImmutable>|null  $factory
 */
function useHostDateFactory(?string $factory): void
{
    $factory === null ? Date::useDefault() : Date::use($factory);
}

/**
 * A date attribute is a CarbonImmutable at the expected instant in the
 * application timezone (R112).
 */
function expectHostDate(mixed $value, DateTimeInterface $expected): void
{
    expect($value)->toBeInstanceOf(CarbonImmutable::class);
    assert($value instanceof CarbonImmutable);

    expect($value->getTimestamp())->toBe($expected->getTimestamp())
        ->and($value->getTimezone()->getName())->toBe(config('app.timezone'));
}

it('creates a taxpayer and confirms a sale with immutable dates at the frozen now [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    Eet::fake([FakeResponse::confirmed()]);

    $taxpayer = Eet::createTaxpayer('CZ00000019', 'Test', Environment::Production);
    $sale = register(cashRegister('CZ00000019', Environment::Production));

    expect($sale->status)->toBe(SaleStatus::Confirmed);
    expectHostDate($taxpayer->created_at, frozenNow());
    expectHostDate($taxpayer->updated_at, frozenNow());
    expectHostDate($taxpayer->fresh()?->created_at, frozenNow());
    expectHostDate($sale->confirmed_at, frozenNow());
    expectHostDate(freshSale($sale)->confirmed_at, frozenNow());
    expectHostDate(freshSale($sale)->created_at, frozenNow());
    expectHostDate(freshSale($sale)->deadline_at, frozenNow()->addHours(48));
    expectHostDate(lastAttempt($sale)->sent_at, frozenNow());
})->with('host date factories');

it('stores a failed attempt and a resubmission with immutable sent_at [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);

    $sale = register(cashRegister('CZ00000019', Environment::Production));

    expect($sale->status)->toBe(SaleStatus::Unconfirmed);
    expectHostDate(lastAttempt($sale)->sent_at, frozenNow());

    $this->travelTo(frozenNow()->addMinutes(10));
    $resubmitted = Eet::resubmit(freshSale($sale));

    expect($resubmitted->status)->toBe(SaleStatus::Confirmed)
        ->and(attemptsOf($sale))->toHaveCount(2);
    expectHostDate(attemptsOf($sale)->first()?->sent_at, frozenNow());
    expectHostDate(lastAttempt($sale)->sent_at, frozenNow()->addMinutes(10));
    expectHostDate($resubmitted->confirmed_at, frozenNow()->addMinutes(10));
    expectHostDate(freshSale($sale)->updated_at, frozenNow()->addMinutes(10));
})->with('host date factories');

it('creates a registration unit, a cash register and imports a certificate with immutable dates [R112]', function (?string $factory): void {
    useHostDateFactory($factory);

    $cashRegister = cashRegister();
    $unit = $cashRegister->registrationUnit;
    $certificate = importFixture(taxpayer());
    $fresh = $certificate->fresh();

    expectHostDate($unit?->created_at, frozenNow());
    expectHostDate($unit?->updated_at, frozenNow());
    expectHostDate($cashRegister->created_at, frozenNow());
    expectHostDate($cashRegister->fresh()?->updated_at, frozenNow());
    expectHostDate($certificate->created_at, frozenNow());
    expectHostDate($fresh?->created_at, frozenNow());
    expect($fresh?->valid_from)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh?->valid_to)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh?->isValidAt(frozenNow()))->toBeTrue();
})->with('host date factories');

it('reverses a sale with immutable dates [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    Eet::fake();
    $cashRegister = cashRegister('CZ00000019', Environment::Production);
    $original = register($cashRegister, saleData('P-1', frozenNow()->subHour()));

    $reversal = Eet::reverse($original, new ReversalData($cashRegister, 'S-1', frozenNow(), Amount::fromString('100.00')));

    expect($reversal->status)->toBe(SaleStatus::Confirmed);
    expectHostDate($reversal->confirmed_at, frozenNow());
    expectHostDate(freshSale($reversal)->created_at, frozenNow());
    expectHostDate(freshSale($reversal)->deadline_at, frozenNow()->addHours(48));
    expectHostDate($reversal->reversedSale?->deadline_at, frozenNow()->subHour()->addHours(48));
})->with('host date factories');

it('resubmits unconfirmed sales with eet:resubmit and immutable dates [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    Eet::fake([FakeResponse::timeout()]);
    $sale = register(cashRegister());
    $this->travelTo(frozenNow()->addMinutes(5));

    $this->artisan('eet:resubmit')->assertExitCode(0);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Confirmed);
    expectHostDate(lastAttempt($sale)->sent_at, frozenNow()->addMinutes(5));
    expectHostDate(freshSale($sale)->confirmed_at, frozenNow()->addMinutes(5));
})->with('host date factories');

it('reports an overdue sale with eet:status and stores an immutable overdue_notified_at [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    fakeEetEvents();
    $sale = Sale::factory()->overdue()->create();

    $this->artisan('eet:status')->assertExitCode(1);

    expectHostDate(freshSale($sale)->overdue_notified_at, frozenNow());
    expectHostDate(freshSale($sale)->deadline_at, frozenNow()->subHour());
    expect(lastAttempt($sale)->sent_at)->toBeInstanceOf(CarbonImmutable::class);
})->with('host date factories');

it('prunes raw XML with eet:prune and keeps immutable attempt dates [R112]', function (?string $factory): void {
    useHostDateFactory($factory);
    $this->travelTo(frozenNow()->subDays(31));
    Eet::fake([FakeResponse::error(3)]);
    $sale = register(cashRegister(), saleData('OLD'));
    $this->travelTo(frozenNow());

    $this->artisan('eet:prune', ['--days' => '30'])->assertExitCode(0);

    $attempt = lastAttempt($sale);
    expect($attempt->request_xml)->toBeNull()
        ->and($attempt->response_xml)->toBeNull()
        ->and(freshSale($sale)->status)->toBe(SaleStatus::Rejected);
    expectHostDate($attempt->sent_at, frozenNow()->subDays(31));
    expectHostDate($attempt->rejected_at, frozenNow()->subDays(31));
})->with('host date factories');
