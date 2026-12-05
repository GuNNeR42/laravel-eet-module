<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Gunner42\LaravelEetModule\Actions\WithdrawSale;
use Gunner42\LaravelEetModule\Data\ReversalData;
use Gunner42\LaravelEetModule\Enums\AttemptOutcome;
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Events\SaleConfirmed;
use Gunner42\LaravelEetModule\Events\SaleDeadlineApproaching;
use Gunner42\LaravelEetModule\Events\SaleOverdue;
use Gunner42\LaravelEetModule\Events\SaleWithdrawn;
use Gunner42\LaravelEetModule\Exceptions\ActiveDatabaseTransaction;
use Gunner42\LaravelEetModule\Exceptions\InvalidConfiguration;
use Gunner42\LaravelEetModule\Exceptions\NothingToResubmit;
use Gunner42\LaravelEetModule\Exceptions\SaleLocked;
use Gunner42\LaravelEetModule\Exceptions\SaleNotWithdrawable;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Jobs\ResubmitSale;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Gunner42\LaravelEetModule\Tests\Support\EetResponse;
use Gunner42\LaravelEetModule\Tests\Support\SoapMessage;
use Gunner42\LaravelEetModule\ValueObjects\Amount;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\AssertionFailedError;

/*
 * R116–R118: withdrawing an unsent sale. Sales whose attempts all ended with
 * CertificateUnavailable come from the real flow without a certificate
 * (unsentSale(), Http::fake()) or from the factory state unsent().
 */

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

/**
 * Calls the withdrawal and returns the thrown SaleNotWithdrawable.
 *
 * @param  Closure(): mixed  $withdrawal
 */
function expectNotWithdrawable(Closure $withdrawal): SaleNotWithdrawable
{
    try {
        $withdrawal();
    } catch (SaleNotWithdrawable $exception) {
        return $exception;
    }

    throw new AssertionFailedError('SaleNotWithdrawable was not thrown.');
}

function holdWithdrawLock(Sale $sale): void
{
    expect(Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get())->toBeTrue();
}

/**
 * @return list<string>
 */
function attemptOutcomesOf(Sale $sale): array
{
    return attemptsOf($sale)->map(fn (SubmissionAttempt $attempt): string => $attempt->outcome->value)->values()->all();
}

describe('withdraw()', function (): void {
    it('withdraws a production sale whose attempts all ended with CertificateUnavailable, dispatches SaleWithdrawn once and keeps the attempts [R116, R117]', function (): void {
        $sale = unsentSale('1', null, 2);
        fakeEetEvents();

        expect(attemptOutcomesOf($sale))->toBe(['certificate_unavailable', 'certificate_unavailable'])
            ->and($sale->isWithdrawable())->toBeTrue();

        $returned = Eet::withdraw($sale);

        expect($returned)->toBeInstanceOf(Sale::class)
            ->and($returned->getKey())->toBe($sale->getKey())
            ->and($returned->status)->toBe(SaleStatus::Withdrawn)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn)
            ->and(attemptOutcomesOf($sale))->toBe(['certificate_unavailable', 'certificate_unavailable'])
            ->and(Http::recorded())->toHaveCount(0)
            ->and(freshSale($sale)->isLocked())->toBeFalse();
        Event::assertDispatchedTimes(SaleWithdrawn::class, 1);
        Event::assertDispatched(SaleWithdrawn::class, fn (SaleWithdrawn $event): bool => $event->sale->is($sale));
        Queue::assertPushed(ResubmitSale::class, 2);
    });

    it('withdraws through the WithdrawSale action as well [R116]', function (): void {
        $sale = Sale::factory()->unsent()->create();

        $returned = app(WithdrawSale::class)->handle($sale);

        expect($returned->status)->toBe(SaleStatus::Withdrawn)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
    });

    it('refuses a sale that is not withdrawable with SaleNotWithdrawable and changes nothing [R117, R116]', function (Closure $makeSale): void {
        /** @var Sale $sale */
        $sale = $makeSale();
        $status = freshSale($sale)->status;
        $attempts = attemptOutcomesOf($sale);
        fakeEetEvents();

        expect(freshSale($sale)->isWithdrawable())->toBeFalse();

        $exception = expectNotWithdrawable(fn (): Sale => Eet::withdraw(freshSale($sale)));

        expect($exception->saleId)->toBe($sale->getKey())
            ->and(freshSale($sale)->status)->toBe($status)
            ->and(attemptOutcomesOf($sale))->toBe($attempts)
            ->and(freshSale($sale)->isLocked())->toBeFalse();
        Event::assertNothingDispatched();
    })->with([
        'fresh Pending without an attempt' => [fn (): Sale => Sale::factory()->create()],
        'stuck Pending without an attempt' => [function (): Sale {
            $sale = Sale::factory()->create();
            DB::table('eet_sales')->where('id', $sale->getKey())->update(['created_at' => frozenNow()->subMinutes(5)->utc()]);

            return freshSale($sale);
        }],
        'Unconfirmed with a Timeout attempt' => [fn (): Sale => Sale::factory()->unconfirmed()->create()],
        'Unconfirmed with CertificateUnavailable and a later TransportError' => [function (): Sale {
            Http::preventStrayRequests();
            Http::fake(fn (Request $request): PromiseInterface => Create::rejectionFor(new ConnectException('cURL error 7: Failed to connect', $request->toPsrRequest())));
            $sale = register(cashRegister('CZ00000019', Environment::Production));
            importFixture(taxpayer('CZ00000019', Environment::Production), PRODUCTION_CERTIFICATE);
            Eet::resubmit(freshSale($sale));

            expect(attemptOutcomesOf($sale))->toBe(['certificate_unavailable', 'transport_error'])
                ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);

            return freshSale($sale);
        }],
        'Confirmed' => [fn (): Sale => Sale::factory()->confirmed()->create()],
        'Verified' => [function (): Sale {
            config()->set('laravel-eet-module.mode', 'verification');
            Eet::fake();

            return register(cashRegister());
        }],
        'Rejected' => [fn (): Sale => Sale::factory()->rejected()->create()],
        'Withdrawn' => [fn (): Sale => Sale::factory()->withdrawn()->create()],
    ]);

    it('throws SaleLocked while the lock is taken and changes nothing [R116]', function (): void {
        $sale = Sale::factory()->unsent()->create();
        fakeEetEvents();
        holdWithdrawLock($sale);

        try {
            Eet::withdraw(freshSale($sale));

            throw new AssertionFailedError('SaleLocked was not thrown.');
        } catch (SaleLocked $exception) {
            expect($exception->saleId)->toBe($sale->getKey());
        }

        expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
        Event::assertNothingDispatched();
    });

    it('throws SaleLocked, not SaleNotWithdrawable, for a confirmed sale whose lock is taken [R116]', function (): void {
        $sale = Sale::factory()->confirmed()->create();
        holdWithdrawLock($sale);

        expect(fn (): Sale => Eet::withdraw(freshSale($sale)))->toThrow(SaleLocked::class);
    });

    it('throws ActiveDatabaseTransaction inside a host transaction and changes nothing, even with a taken lock [R116, R72]', function (): void {
        $sale = Sale::factory()->unsent()->create();
        fakeEetEvents();

        expect(fn (): mixed => DB::transaction(fn (): Sale => Eet::withdraw(freshSale($sale))))->toThrow(ActiveDatabaseTransaction::class)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);

        holdWithdrawLock($sale);

        expect(fn (): mixed => DB::transaction(fn (): Sale => Eet::withdraw(freshSale($sale))))->toThrow(ActiveDatabaseTransaction::class)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
        Event::assertNothingDispatched();
    });

    it('validates lock_store and response_timeout_ms first, even inside a host transaction [R116, R68]', function (string $key, mixed $value): void {
        $sale = Sale::factory()->unsent()->create();
        config()->set('laravel-eet-module.'.$key, $value);

        try {
            DB::transaction(fn (): Sale => Eet::withdraw(freshSale($sale)));

            throw new AssertionFailedError('InvalidConfiguration was not thrown.');
        } catch (InvalidConfiguration $exception) {
            expect($exception->key)->toBe($key);
        }

        expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
    })->with([
        'unknown lock store' => ['lock_store', 'does-not-exist'],
        'response timeout below 2000 ms' => ['response_timeout_ms', 1999],
    ]);

    it('validates only lock_store and response_timeout_ms [R116, R68]', function (string $key, mixed $value): void {
        $sale = Sale::factory()->unsent()->create();
        config()->set('laravel-eet-module.'.$key, $value);

        expect(Eet::withdraw(freshSale($sale))->status)->toBe(SaleStatus::Withdrawn);
    })->with([
        'mode' => ['mode', 'dry-run'],
        'resubmission connection' => ['resubmission.connection', 'does-not-exist'],
        'warn before hours' => ['overdue.warn_before_hours', 0],
    ]);

    it('dispatches SaleWithdrawn after the commit and releases the lock only afterwards [R116, R39]', function (): void {
        $sale = Sale::factory()->unsent()->create();
        $baseline = DB::transactionLevel();
        $observed = [];
        Event::listen(SaleWithdrawn::class, function (SaleWithdrawn $event) use (&$observed): void {
            $observed[] = [
                DB::transactionLevel(),
                Sale::query()->findOrFail($event->sale->getKey())->status,
                Sale::query()->findOrFail($event->sale->getKey())->isLocked(),
            ];
        });

        Eet::withdraw($sale);

        expect($observed)->toBe([[$baseline, SaleStatus::Withdrawn, true]])
            ->and(freshSale($sale)->isLocked())->toBeFalse();
    });

    it('rethrows the same SaleWithdrawn listener exception after releasing the lock and keeps the sale Withdrawn [R116]', function (): void {
        $sale = Sale::factory()->unsent()->create();
        $thrown = new RuntimeException('Host listener failed');
        Event::listen(SaleWithdrawn::class, function () use ($thrown): void {
            throw $thrown;
        });

        try {
            Eet::withdraw($sale);

            throw new AssertionFailedError('The listener exception was not rethrown.');
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($thrown);
        }

        expect(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn)
            ->and(freshSale($sale)->isLocked())->toBeFalse();
    });
});

describe('isWithdrawable()', function (): void {
    it('is true for an unsent Unconfirmed sale and neither takes nor releases the lock [R117]', function (): void {
        $sale = Sale::factory()->unsent()->create();
        holdWithdrawLock($sale);

        expect(freshSale($sale)->isWithdrawable())->toBeTrue()
            ->and(freshSale($sale)->isLocked())->toBeTrue()
            ->and(Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get())->toBeFalse();
    });

    it('creates unsent() and withdrawn() factory sales with one CertificateUnavailable attempt and deadline_at by R109 [R117, R116, R109]', function (): void {
        $unsent = Sale::factory()->unsent()->create();
        $withdrawn = Sale::factory()->withdrawn()->create();

        foreach ([$unsent, $withdrawn] as $sale) {
            $attempts = attemptsOf($sale);

            expect($attempts)->toHaveCount(1)
                ->and($attempts->first()?->outcome)->toBe(AttemptOutcome::CertificateUnavailable)
                ->and($attempts->first()?->wasSent())->toBeFalse()
                ->and(CarbonImmutable::parse((string) freshSale($sale)->deadline_at)->equalTo(freshSale($sale)->occurredAt()->addHours(48)))->toBeTrue();
        }

        expect(freshSale($unsent)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(freshSale($unsent)->isWithdrawable())->toBeTrue()
            ->and(freshSale($withdrawn)->status)->toBe(SaleStatus::Withdrawn)
            ->and(freshSale($withdrawn)->isWithdrawable())->toBeFalse();
    });
});

describe('a withdrawn sale', function (): void {
    it('is never sent again by the job or eet:resubmit without --sale [R118, R43, R53]', function (): void {
        $sale = unsentSale();
        Eet::withdraw($sale);

        dispatch_sync(new ResubmitSale((int) $sale->getKey()));
        $this->artisan('eet:resubmit')->assertExitCode(0);

        expect(attemptsOf($sale))->toHaveCount(1)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn)
            ->and(Http::recorded())->toHaveCount(0);
    });

    it('is neither overdue nor before the deadline and triggers neither SaleOverdue nor SaleDeadlineApproaching [R118, R44, R110, R111]', function (): void {
        config()->set('laravel-eet-module.overdue.warn_before_hours', 6);
        config()->set('laravel-eet-module.response_signer.production.common_name', 'EET produkcni prostredi');
        fakeEetEvents();
        $sale = unsentSale('1', frozenNow());
        Eet::withdraw($sale);

        $this->travelTo(frozenNow()->addHours(45));

        expect(Sale::query()->deadlineWithin(6)->pluck('id')->all())->not->toContain($sale->getKey());
        $this->artisan('eet:status')->assertExitCode(0);
        $this->artisan('eet:resubmit')->assertExitCode(0);

        $this->travelTo(frozenNow()->addHours(49));

        expect(freshSale($sale)->isOverdue())->toBeFalse()
            ->and(Sale::query()->overdue()->pluck('id')->all())->not->toContain($sale->getKey());
        $this->artisan('eet:status')->assertExitCode(0);
        $this->artisan('eet:resubmit')->assertExitCode(0);
        dispatch_sync(new ResubmitSale((int) $sale->getKey()));

        Event::assertNotDispatched(SaleOverdue::class);
        Event::assertNotDispatched(SaleDeadlineApproaching::class);
        expect(freshSale($sale)->overdue_notified_at)->toBeNull();
    });

    it('appears in the counts of eet:status only and does not affect its exit code [R118, R54]', function (): void {
        config()->set('laravel-eet-module.response_signer.production.common_name', 'EET produkcni prostredi');
        Sale::factory()->withdrawn()->state(['occurred_at' => frozenNow()->subHours(72)->setTimezone('Europe/Prague')->format('Y-m-d\TH:i:sP')])->create();

        $this->artisan('eet:status')
            ->expectsOutputToContain(SaleStatus::Withdrawn->label())
            ->assertExitCode(0);
    });

    it('is returned unchanged by register() with the same data and nothing is sent; another EIČ registers a new sale [R118, R26]', function (): void {
        $sale = unsentSale('1', frozenNow());
        Eet::withdraw($sale);

        $again = register(cashRegister('CZ00000019', Environment::Production), saleData('1', frozenNow()));

        expect($again->getKey())->toBe($sale->getKey())
            ->and($again->status)->toBe(SaleStatus::Withdrawn)
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and(Sale::query()->count())->toBe(1);

        $other = register(cashRegister('CZ683555118', Environment::Production), saleData('1', frozenNow()));

        expect($other->getKey())->not->toBe($sale->getKey())
            ->and($other->eic)->toBe('CZ683555118')
            ->and($other->status)->not->toBe(SaleStatus::Withdrawn)
            ->and(Sale::query()->count())->toBe(2)
            ->and(Http::recorded())->toHaveCount(0);
    });

    it('becomes Confirmed and dispatches SaleConfirmed when a verified Potvrzeni of a running attempt arrives [R118, R67]', function (): void {
        useTestResponseCa();
        fakeEetEvents();
        fakeEetService(function (SoapMessage $message): EetResponse {
            // the host withdraws the sale while the attempt is running
            DB::table('eet_sales')->update(['status' => SaleStatus::Withdrawn->value]);

            return confirmationFor($message);
        });
        $sale = register(cashRegister());

        expect(lastAttempt($sale)->outcome)->toBe(AttemptOutcome::CertificateUnavailable);

        importFixture(taxpayer(), 'playground/CZ00000019.pem');
        Eet::resubmit(freshSale($sale));

        expect(freshSale($sale)->status)->toBe(SaleStatus::Confirmed)
            ->and(freshSale($sale)->confirmation_code)->toBe(lastAttempt($sale)->confirmation_code);
        Event::assertDispatched(SaleConfirmed::class, fn (SaleConfirmed $event): bool => $event->sale->is($sale));
    });

    it('can be reversed, because R49 does not check the status of the original [R118, R49]', function (): void {
        $sale = unsentSale('P-1', frozenNow()->subHour());
        Eet::withdraw($sale);

        $reversal = Eet::reverse(freshSale($sale), new ReversalData(cashRegister('CZ00000019', Environment::Production), 'S-1', frozenNow(), Amount::fromString('100.00')));

        expect($reversal->getKey())->not->toBe($sale->getKey())
            ->and($reversal->total_amount->toEetString())->toBe('-100.00')
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
    });

    it('is not sent by resubmit() under the fake either [R118, R115]', function (): void {
        $sale = Sale::factory()->withdrawn()->create();
        Eet::fake([FakeResponse::confirmed()]);

        expect(fn (): Sale => Eet::resubmit(freshSale($sale)))->toThrow(NothingToResubmit::class)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Withdrawn);
        Eet::assertNothingSent();
    });
});

it('translates SaleStatus::Withdrawn in cs and en [R58, R116]', function (string $locale): void {
    app()->setLocale($locale);

    expect(trans()->hasForLocale('laravel-eet-module::messages.sale_statuses.Withdrawn', $locale))->toBeTrue()
        ->and(SaleStatus::Withdrawn->label())->not->toBe('')
        ->and(SaleStatus::Withdrawn->label())->toBe(trans('laravel-eet-module::messages.sale_statuses.Withdrawn'));
})->with(['cs', 'en']);
