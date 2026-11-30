<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Gunner42\LaravelEetModule\Data\ReversalData;
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Events\SaleDeadlineApproaching;
use Gunner42\LaravelEetModule\Events\SaleOverdue;
use Gunner42\LaravelEetModule\Exceptions\InvalidConfiguration;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Jobs\ResubmitSale;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Gunner42\LaravelEetModule\ValueObjects\Amount;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
    // a production taxpayer without a configured production CN is itself an eet:status finding (R54, Q38)
    config()->set('laravel-eet-module.response_signer.production.common_name', 'EET produkcni prostredi');
});

/**
 * Registers a sale at the given moment (occurredAt = that moment) under the
 * current Eet::fake(). Time stays at that moment.
 */
function saleRegisteredAt(
    CarbonImmutable $moment,
    string $sequenceNumber = '1',
    Environment $environment = Environment::Production,
    ?CarbonImmutable $occurredAt = null,
): Sale {
    test()->travelTo($moment);

    return register(
        cashRegister($environment === Environment::Production ? 'CZ00000019' : 'CZ683555118', $environment),
        saleData($sequenceNumber, $occurredAt ?? $moment),
    );
}

/**
 * Turns a registered sale into a Pending sale without an attempt (the
 * process died after storing it, R63). It becomes stuck 69 s after created_at.
 */
function asPendingWithoutAttempt(Sale $sale): Sale
{
    SubmissionAttempt::query()->where('sale_id', $sale->getKey())->delete();
    DB::table('eet_sales')->where('id', $sale->getKey())->update(['status' => SaleStatus::Pending->value]);

    return freshSale($sale);
}

function deadlineOf(Sale $sale): CarbonImmutable
{
    $value = freshSale($sale)->deadline_at;

    if ($value === null) {
        throw new AssertionFailedError('deadline_at is null.');
    }

    return CarbonImmutable::parse($value);
}

/**
 * deadline_warned_at of the stored sale; fails when the column does not exist,
 * so that "null" really means "not warned".
 */
function deadlineWarnedAtOf(Sale $sale): mixed
{
    $attributes = freshSale($sale)->getAttributes();

    if (! array_key_exists('deadline_warned_at', $attributes)) {
        throw new AssertionFailedError('The column deadline_warned_at does not exist.');
    }

    return freshSale($sale)->deadline_warned_at;
}

function runResubmitJobFor(Sale $sale): void
{
    dispatch_sync(new ResubmitSale((int) $sale->getKey()));
}

/**
 * @return list<int>
 */
function saleIds(iterable $sales): array
{
    $ids = [];

    foreach ($sales as $sale) {
        $ids[] = (int) $sale->getKey();
    }

    sort($ids);

    return $ids;
}

describe('deadline_at', function (): void {
    it('stores occurredAt + 48 h in real time across the change to summer time and never changes it [R109]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $occurredAt = CarbonImmutable::parse('2027-03-27T10:00:00+01:00');

        $sale = saleRegisteredAt($occurredAt);

        expect(deadlineOf($sale)->equalTo(CarbonImmutable::parse('2027-03-29T11:00:00+02:00')))->toBeTrue()
            ->and(deadlineOf($sale)->equalTo($sale->occurredAt()->addHours(48)))->toBeTrue();

        $this->travelTo($occurredAt->addHours(5));
        Eet::resubmit(freshSale($sale));

        expect(attemptsOf($sale))->toHaveCount(2)
            ->and(deadlineOf($sale)->equalTo(CarbonImmutable::parse('2027-03-29T11:00:00+02:00')))->toBeTrue();
    });

    it('stores deadline_at in the application time zone like the other timestamps [R109]', function (): void {
        Eet::fake();

        $sale = saleRegisteredAt(CarbonImmutable::parse('2027-03-27T10:00:00+01:00'));

        $stored = DB::table('eet_sales')->where('id', $sale->getKey())->value('deadline_at');

        expect($stored)->not->toBeNull()
            ->and(CarbonImmutable::parse((string) $stored, config('app.timezone'))->equalTo(CarbonImmutable::parse('2027-03-29T09:00:00Z')))->toBeTrue();
    });

    it('fills deadline_at of a reversal from its own occurredAt [R109, R48]', function (): void {
        Eet::fake();
        $original = saleRegisteredAt(frozenNow()->subHours(3), 'P-1');
        $this->travelTo(frozenNow());

        $reversal = Eet::reverse($original, new ReversalData(cashRegister('CZ00000019', Environment::Production), 'S-1', frozenNow(), Amount::fromString('100.00')));

        expect(deadlineOf($reversal)->equalTo(frozenNow()->addHours(48)))->toBeTrue()
            ->and(deadlineOf($original)->equalTo(frozenNow()->subHours(3)->addHours(48)))->toBeTrue();
    });

    it('is filled by the factory without a state and by every factory state [R109]', function (): void {
        $sales = [
            'no state' => Sale::factory()->create(),
            'confirmed' => Sale::factory()->confirmed()->create(),
            'unconfirmed' => Sale::factory()->unconfirmed()->create(),
            'rejected' => Sale::factory()->rejected(4)->create(),
            'ambiguousRejected' => Sale::factory()->ambiguousRejected()->create(),
            'playground' => Sale::factory()->playground()->create(),
            'overdue' => Sale::factory()->overdue()->create(),
        ];

        foreach ($sales as $state => $sale) {
            expect(deadlineOf($sale)->equalTo($sale->occurredAt()->addHours(48)))->toBeTrue("deadline_at of the factory state {$state}");
        }

        expect(deadlineOf($sales['overdue'])->equalTo(frozenNow()->subHour()))->toBeTrue();
    });

    it('lets isOverdue() count the deadline from deadline_at [R109, R44]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = saleRegisteredAt(frozenNow());

        expect(freshSale($sale)->isOverdue())->toBeFalse();

        DB::table('eet_sales')->where('id', $sale->getKey())->update(['deadline_at' => frozenNow()->subSecond()->utc()]);

        expect(freshSale($sale)->isOverdue())->toBeTrue();

        $overdue = Sale::factory()->overdue()->create();
        DB::table('eet_sales')->where('id', $overdue->getKey())->update(['deadline_at' => frozenNow()->addHour()->utc()]);

        expect(freshSale($overdue)->isOverdue())->toBeFalse();
    });

    it('is computed by the newest migration for sales stored before it [R109]', function (): void {
        $path = (string) realpath(__DIR__.'/../../../database/migrations');
        $existing = Sale::factory()->unconfirmed()->create();

        expect(Schema::hasColumn('eet_sales', 'deadline_at'))->toBeTrue();

        $this->artisan('migrate:rollback', ['--step' => 1, '--path' => $path, '--realpath' => true])->assertExitCode(0);

        expect(Schema::hasColumn('eet_sales', 'deadline_at'))->toBeFalse()
            ->and(Schema::hasColumn('eet_sales', 'deadline_warned_at'))->toBeFalse();

        // a sale stored by the previous package version, with an occurredAt before the change to summer time
        $row = (array) DB::table('eet_sales')->where('id', $existing->getKey())->first();
        unset($row['id']);
        $row['occurred_at'] = '2027-03-27T10:00:00+01:00';
        $row['unique_sale_code'] = 'legacy-'.$row['unique_sale_code'];
        $legacyId = (int) DB::table('eet_sales')->insertGetId($row);

        $this->artisan('migrate', ['--path' => $path, '--realpath' => true])->assertExitCode(0);

        expect(Sale::query()->whereNull('deadline_at')->count())->toBe(0)
            ->and(deadlineOf($existing)->equalTo($existing->occurredAt()->addHours(48)))->toBeTrue()
            ->and(deadlineOf(Sale::query()->findOrFail($legacyId))->equalTo(CarbonImmutable::parse('2027-03-29T11:00:00+02:00')))->toBeTrue();
    });
});

describe('warning before the deadline', function (): void {
    it('dispatches SaleDeadlineApproaching once for a failed attempt one second after deadline_at − N h but not exactly at it [R110]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake(array_fill(0, 6, FakeResponse::timeout()));
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow());
        $deadline = frozenNow()->addHours(48);

        $this->travelTo($deadline->subHours(6));
        runResubmitJobFor($sale);

        Event::assertNotDispatched(SaleDeadlineApproaching::class);
        expect(deadlineWarnedAtOf($sale))->toBeNull();

        $this->travelTo($deadline->subHours(6)->addSecond());
        runResubmitJobFor($sale);

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        Event::assertDispatched(SaleDeadlineApproaching::class, fn (SaleDeadlineApproaching $event): bool => $event->sale->is($sale));
        expect(deadlineWarnedAtOf($sale))->not->toBeNull();

        runResubmitJobFor($sale);
        $this->artisan('eet:resubmit')->run();
        $this->artisan('eet:status')->run();

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        Event::assertNotDispatched(SaleOverdue::class);
        expect(attemptsOf($sale))->toHaveCount(5);
    });

    it('treats a check exactly at deadline_at as before the deadline, not after it [R110, R44]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake(array_fill(0, 2, FakeResponse::timeout()));
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow());

        $this->travelTo(frozenNow()->addHours(48));
        runResubmitJobFor($sale);

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        Event::assertNotDispatched(SaleOverdue::class);
        expect(freshSale($sale)->overdue_notified_at)->toBeNull();
    });

    it('dispatches only SaleOverdue when a sale is first checked after the deadline [R110, R44]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake(array_fill(0, 3, FakeResponse::timeout()));
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow());

        $this->travelTo(frozenNow()->addHours(49));
        runResubmitJobFor($sale);
        $this->artisan('eet:resubmit')->run();
        $this->artisan('eet:status')->run();

        Event::assertDispatchedTimes(SaleOverdue::class, 1);
        Event::assertNotDispatched(SaleDeadlineApproaching::class);
        expect(deadlineWarnedAtOf($sale))->toBeNull()
            ->and(freshSale($sale)->overdue_notified_at)->not->toBeNull();
    });

    it('does not warn about sales in verification mode, in playground or confirmed [R110, R46]', function (string $environment, string $mode, FakeResponse $response): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        config()->set('laravel-eet-module.mode', $mode);
        Eet::fake(array_fill(0, 3, $response));
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow(), '1', Environment::from($environment));

        $this->travelTo(frozenNow()->addHours(45));
        runResubmitJobFor($sale);
        $this->artisan('eet:resubmit')->run();
        $this->artisan('eet:status')->run();

        Event::assertNotDispatched(SaleDeadlineApproaching::class);
        expect(deadlineWarnedAtOf($sale))->toBeNull();
    })->with([
        'playground live' => ['playground', 'live', FakeResponse::timeout()],
        'production verification' => ['production', 'verification', FakeResponse::error(-1)],
        'production confirmed' => ['production', 'live', FakeResponse::confirmed()],
    ]);

    it('never warns and stores nothing while overdue.warn_before_hours is null [R110]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', null);
        Eet::fake(array_fill(0, 6, FakeResponse::timeout()));
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow());

        foreach ([47, 3, 1] as $hoursBeforeDeadline) {
            $this->travelTo(frozenNow()->addHours(48 - $hoursBeforeDeadline));
            runResubmitJobFor($sale);
        }
        $this->artisan('eet:resubmit')->run();
        $this->artisan('eet:status')->run();

        Event::assertNotDispatched(SaleDeadlineApproaching::class);
        expect(deadlineWarnedAtOf($sale))->toBeNull();
    });

    it('lets eet:status warn about a stuck sale before the deadline without changing its output or exit code [R110, R54]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = asPendingWithoutAttempt(saleRegisteredAt(frozenNow()));
        DB::table('eet_sales')->update(['is_fake' => false]);
        fakeEetEvents();
        $this->travelTo(frozenNow()->addHours(45));

        config()->set('laravel-eet-module.overdue.warn_before_hours', null);
        $exitWithoutWarning = Artisan::call('eet:status');
        $outputWithoutWarning = Artisan::output();

        Event::assertNotDispatched(SaleDeadlineApproaching::class);

        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        $exitWithWarning = Artisan::call('eet:status');
        $outputWithWarning = Artisan::output();

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        Event::assertDispatched(SaleDeadlineApproaching::class, fn (SaleDeadlineApproaching $event): bool => $event->sale->is($sale));
        expect($exitWithoutWarning)->toBe(0)
            ->and($exitWithWarning)->toBe(0)
            ->and($outputWithWarning)->toBe($outputWithoutWarning)
            ->and(deadlineWarnedAtOf($sale))->not->toBeNull()
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Pending);
    });

    it('lets eet:resubmit warn about a stuck sale before the deadline [R110, R53]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = asPendingWithoutAttempt(saleRegisteredAt(frozenNow()));
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        fakeEetEvents();
        Eet::fake([FakeResponse::timeout()]);
        $this->travelTo(frozenNow()->addHours(45));

        $this->artisan('eet:resubmit')->run();

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        expect(deadlineWarnedAtOf($sale))->not->toBeNull();
    });

    it('does not warn about a fresh Pending sale before the deadline, only once it is stuck [R110, R63]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = asPendingWithoutAttempt(saleRegisteredAt(frozenNow()->addHours(45), '1', Environment::Production, frozenNow()));
        // enabled only now: the first attempt inside register() would already warn (R110 checks after every attempt)
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        fakeEetEvents();

        $this->travelTo(frozenNow()->addHours(45)->addSeconds(68));
        $this->artisan('eet:status')->run();

        Event::assertNotDispatched(SaleDeadlineApproaching::class);

        $this->travelTo(frozenNow()->addHours(45)->addSeconds(69));
        $this->artisan('eet:status')->run();

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        expect(deadlineWarnedAtOf($sale))->not->toBeNull();
    });

    it('never clears deadline_warned_at, neither after reopening nor after N changes [R110, R64]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout(), FakeResponse::error(4), FakeResponse::timeout()]);
        fakeEetEvents();
        $sale = saleRegisteredAt(frozenNow());

        $this->travelTo(frozenNow()->addHours(45));
        runResubmitJobFor($sale);
        $warnedAt = deadlineWarnedAtOf($sale);

        expect($warnedAt)->not->toBeNull();

        $this->travel(1)->minutes();
        runResubmitJobFor($sale);
        expect(freshSale($sale)->status)->toBe(SaleStatus::Rejected);

        $this->travel(1)->minutes();
        Eet::resubmit(freshSale($sale));
        expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(deadlineWarnedAtOf($sale))->toEqual($warnedAt);

        config()->set('laravel-eet-module.overdue.warn_before_hours', 12);
        $this->artisan('eet:status')->run();
        $this->artisan('eet:resubmit')->run();

        Event::assertDispatchedTimes(SaleDeadlineApproaching::class, 1);
        expect(deadlineWarnedAtOf($sale))->toEqual($warnedAt);
    });

    it('rejects overdue.warn_before_hours outside null or an int from 1 to 47 when sending [R110, R68]', function (mixed $value): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', $value);
        Eet::fake();

        try {
            register(cashRegister());

            throw new AssertionFailedError('InvalidConfiguration was not thrown.');
        } catch (InvalidConfiguration $exception) {
            expect($exception->key)->toBe('overdue.warn_before_hours');
        }

        expect(Sale::query()->count())->toBe(0);
        Eet::assertNothingSent();
    })->with(['zero' => 0, '48 hours' => 48, 'numeric string' => '6', 'negative' => -1]);

    it('rejects an invalid overdue.warn_before_hours in eet:status [R110, R54, R68]', function (mixed $value): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', $value);

        $this->artisan('eet:status')
            ->expectsOutputToContain('overdue.warn_before_hours')
            ->assertExitCode(1);
    })->with(['zero' => 0, '48 hours' => 48, 'numeric string' => '6']);

    it('accepts overdue.warn_before_hours null, 1 and 47 [R110, R68]', function (?int $value): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', $value);
        Eet::fake();

        expect(register(cashRegister())->exists)->toBeTrue();
        $this->artisan('eet:status')->assertExitCode(0);
    })->with(['null' => null, 'one hour' => 1, '47 hours' => 47]);
});

describe('scopes', function (): void {
    it('lets overdue() return exactly the sales with isOverdue() and deadlineWithin() exactly the sales before the deadline [R111]', function (): void {
        $check = frozenNow()->addHours(48);
        Eet::fake([FakeResponse::timeout()]);
        $overdue = saleRegisteredAt($check->subHours(48)->subSecond(), '1');
        Eet::fake([FakeResponse::timeout()]);
        $atDeadline = saleRegisteredAt($check->subHours(48), '2');
        Eet::fake([FakeResponse::timeout()]);
        $inWindow = saleRegisteredAt($check->subHours(42)->subSecond(), '3');
        Eet::fake([FakeResponse::timeout()]);
        $windowStart = saleRegisteredAt($check->subHours(42), '4');
        Eet::fake([FakeResponse::timeout()]);
        $playgroundOld = saleRegisteredAt($check->subHours(49), '5', Environment::Playground);
        Eet::fake([FakeResponse::timeout()]);
        $playgroundNear = saleRegisteredAt($check->subHours(45), '6', Environment::Playground);
        Eet::fake([FakeResponse::confirmed()]);
        $confirmedOld = saleRegisteredAt($check->subHours(49), '7');
        Eet::fake([FakeResponse::confirmed()]);
        $confirmedNear = saleRegisteredAt($check->subHours(45), '8');
        Eet::fake([FakeResponse::timeout()]);
        $stuckOld = asPendingWithoutAttempt(saleRegisteredAt($check->subHours(49), '9'));
        Eet::fake([FakeResponse::timeout()]);
        $stuckNear = asPendingWithoutAttempt(saleRegisteredAt($check->subHours(45), '10'));
        Eet::fake([FakeResponse::timeout()]);
        $freshNear = asPendingWithoutAttempt(saleRegisteredAt($check->subSeconds(10), '11', Environment::Production, $check->subHours(45)));
        config()->set('laravel-eet-module.mode', 'verification');
        Eet::fake([FakeResponse::error(-1)]);
        $verificationOld = saleRegisteredAt($check->subHours(49), '12');
        Eet::fake([FakeResponse::error(-1)]);
        $verificationNear = saleRegisteredAt($check->subHours(45), '13');
        config()->set('laravel-eet-module.mode', 'live');
        $this->travelTo($check);

        expect(freshSale($playgroundOld)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(saleIds(Sale::query()->overdue()->get()))->toBe(saleIds([$overdue, $stuckOld]))
            ->and(saleIds(Sale::query()->overdue()->get()))->toBe(saleIds(Sale::query()->get()->filter(fn (Sale $sale): bool => $sale->isOverdue())))
            ->and(saleIds(Sale::query()->deadlineWithin(6)->get()))->toBe(saleIds([$atDeadline, $inWindow, $stuckNear]));

        expect(array_intersect(saleIds(Sale::query()->deadlineWithin(6)->get()), saleIds([
            $overdue, $windowStart, $playgroundOld, $playgroundNear, $confirmedOld, $confirmedNear, $stuckOld, $freshNear, $verificationOld, $verificationNear,
        ])))->toBe([]);
    });

    it('keeps isOverdue(), overdue(), deadlineWithin() and the events consistent half a second after deadline_at [R111, R110, R44]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake([FakeResponse::timeout()]);
        $sale = saleRegisteredAt(frozenNow());
        fakeEetEvents();
        $this->travelTo(frozenNow()->addHours(48)->addMilliseconds(500));

        $isOverdue = freshSale($sale)->isOverdue();
        $inOverdue = Sale::query()->overdue()->whereKey($sale->getKey())->exists();
        $inWindow = Sale::query()->deadlineWithin(6)->whereKey($sale->getKey())->exists();
        $this->artisan('eet:status')->run();

        // which side of the boundary half a second falls on is not fixed, only that all agree
        expect($inOverdue)->toBe($isOverdue)
            ->and($inOverdue xor $inWindow)->toBeTrue()
            ->and(Event::dispatched(SaleOverdue::class)->isNotEmpty())->toBe($inOverdue)
            ->and(Event::dispatched(SaleDeadlineApproaching::class)->isNotEmpty())->toBe($inWindow);
    });

    it('keeps deadlineWithin() and the warning consistent half a second after deadline_at − N h [R111, R110]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        Eet::fake([FakeResponse::timeout()]);
        $sale = saleRegisteredAt(frozenNow());
        fakeEetEvents();
        $this->travelTo(frozenNow()->addHours(42)->addMilliseconds(500));

        $inOverdue = Sale::query()->overdue()->whereKey($sale->getKey())->exists();
        $inWindow = Sale::query()->deadlineWithin(6)->whereKey($sale->getKey())->exists();
        $this->artisan('eet:status')->run();

        // which side of the boundary half a second falls on is not fixed, only that all agree
        expect($inOverdue)->toBeFalse()
            ->and(freshSale($sale)->isOverdue())->toBeFalse()
            ->and(Event::dispatched(SaleDeadlineApproaching::class)->isNotEmpty())->toBe($inWindow)
            ->and(deadlineWarnedAtOf($sale) !== null)->toBe($inWindow);
        Event::assertNotDispatched(SaleOverdue::class);
    });

    it('lets deadlineWithin() ignore overdue.warn_before_hours [R111]', function (?int $configured): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = saleRegisteredAt(frozenNow());
        config()->set('laravel-eet-module.overdue.warn_before_hours', $configured);
        $this->travelTo(frozenNow()->addHours(40));

        expect(saleIds(Sale::query()->deadlineWithin(10)->get()))->toBe([(int) $sale->getKey()])
            ->and(Sale::query()->deadlineWithin(7)->count())->toBe(0);
    })->with(['null' => null, 'one hour' => 1, '47 hours' => 47]);

    it('counts whether a Pending sale is stuck at the moment of the query [R111, R63]', function (): void {
        $check = frozenNow()->addHours(48);
        Eet::fake([FakeResponse::timeout()]);
        $fresh = asPendingWithoutAttempt(saleRegisteredAt($check->subSeconds(10), '1', Environment::Production, $check->subHours(45)));
        Eet::fake([FakeResponse::timeout()]);
        $freshOverdue = asPendingWithoutAttempt(saleRegisteredAt($check->subSeconds(10), '2', Environment::Production, $check->subHours(48)->subMinute()));

        $this->travelTo($check->addSeconds(58));

        expect(Sale::query()->deadlineWithin(6)->count())->toBe(0)
            ->and(Sale::query()->overdue()->count())->toBe(0);

        $this->travelTo($check->addSeconds(59));

        expect(saleIds(Sale::query()->deadlineWithin(6)->get()))->toBe([(int) $fresh->getKey()])
            ->and(saleIds(Sale::query()->overdue()->get()))->toBe([(int) $freshOverdue->getKey()]);
    });

    it('returns builders that combine with other conditions [R111]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $first = saleRegisteredAt(frozenNow(), '1');
        Eet::fake([FakeResponse::timeout()]);
        saleRegisteredAt(frozenNow(), '2');
        $this->travelTo(frozenNow()->addHours(45));

        expect(saleIds(Sale::query()->deadlineWithin(6)->where('sequence_number', '1')->get()))->toBe([(int) $first->getKey()])
            ->and(Sale::query()->deadlineWithin(6)->count())->toBe(2);

        $this->travelTo(frozenNow()->addHours(49));

        expect(saleIds(Sale::query()->overdue()->where('sequence_number', '1')->get()))->toBe([(int) $first->getKey()])
            ->and(Sale::query()->where('sequence_number', '2')->overdue()->count())->toBe(1);
    });

    it('lets deadlineWithin() accept 1 to 47 hours and throw InvalidArgumentException otherwise [R111]', function (): void {
        expect(Sale::query()->deadlineWithin(1)->count())->toBe(0)
            ->and(Sale::query()->deadlineWithin(47)->count())->toBe(0)
            ->and(fn (): mixed => Sale::query()->deadlineWithin(0))->toThrow(InvalidArgumentException::class)
            ->and(fn (): mixed => Sale::query()->deadlineWithin(48))->toThrow(InvalidArgumentException::class)
            ->and(fn (): mixed => Sale::query()->deadlineWithin(-6))->toThrow(InvalidArgumentException::class);
    });
});
