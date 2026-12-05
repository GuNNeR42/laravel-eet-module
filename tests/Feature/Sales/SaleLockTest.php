<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Actions\ResubmitSale as ResubmitSaleAction;
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Exceptions\ActiveDatabaseTransaction;
use Gunner42\LaravelEetModule\Exceptions\InvalidConfiguration;
use Gunner42\LaravelEetModule\Exceptions\NothingToResubmit;
use Gunner42\LaravelEetModule\Exceptions\SaleLocked;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Jobs\ResubmitSale;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

/**
 * Takes the R43 lock of the sale as a concurrent process would (R43 allows tests to do so).
 */
function holdSaleLock(Sale $sale, ?string $store = null): Lock
{
    $lock = Cache::store($store)->lock('laravel-eet-module:sale:'.$sale->getKey(), 120);

    expect($lock->get())->toBeTrue();

    return $lock;
}

function unconfirmedSaleForLock(string $sequenceNumber = '1'): Sale
{
    return register(cashRegister(), saleData($sequenceNumber));
}

/**
 * Calls the given resubmission and returns the thrown SaleLocked.
 *
 * @param  Closure(): mixed  $resubmission
 */
function expectSaleLocked(Closure $resubmission): SaleLocked
{
    try {
        $resubmission();
    } catch (SaleLocked $exception) {
        return $exception;
    }

    throw new AssertionFailedError('SaleLocked was not thrown.');
}

describe('isLocked()', function (): void {
    it('is true while another process holds the sale lock and false after it is released [R107]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();

        expect(freshSale($sale)->isLocked())->toBeFalse();

        $lock = holdSaleLock($sale);

        expect(freshSale($sale)->isLocked())->toBeTrue();

        $lock->release();

        expect(freshSale($sale)->isLocked())->toBeFalse();
    });

    it('neither acquires nor keeps the lock, so a following resubmit() sends the sale [R107]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        $sale = unconfirmedSaleForLock();

        expect(freshSale($sale)->isLocked())->toBeFalse()
            ->and(freshSale($sale)->isLocked())->toBeFalse()
            ->and(Eet::resubmit(freshSale($sale))->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });

    it('does not release a lock held by another process [R107]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        holdSaleLock($sale);

        freshSale($sale)->isLocked();

        expect(freshSale($sale)->isLocked())->toBeTrue()
            ->and(Cache::store()->lock('laravel-eet-module:sale:'.$sale->getKey(), 120)->get())->toBeFalse();
    });

    it('looks at the lock of this sale only [R107]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $locked = unconfirmedSaleForLock('1');
        $other = unconfirmedSaleForLock('2');
        holdSaleLock($locked);

        expect(freshSale($locked)->isLocked())->toBeTrue()
            ->and(freshSale($other)->isLocked())->toBeFalse();
    });

    it('looks into the configured lock store [R107, R43]', function (): void {
        // a private cache directory keeps parallel workers from sharing lock files
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eet-locks-'.bin2hex(random_bytes(8));
        config()->set('cache.stores.file.path', $directory);
        config()->set('cache.stores.file.lock_path', $directory);
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        $lock = holdSaleLock($sale, 'file');

        try {
            expect(freshSale($sale)->isLocked())->toBeFalse();

            config()->set('laravel-eet-module.lock_store', 'file');

            expect(freshSale($sale)->isLocked())->toBeTrue();
        } finally {
            $lock->forceRelease();
            File::deleteDirectory($directory);
        }
    });

    it('reads a database lock store and treats an expired lock row as free [R107, R43]', function (): void {
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
        config()->set('cache.stores.eet-database', ['driver' => 'database', 'table' => 'cache', 'lock_table' => 'cache_locks', 'connection' => null, 'lock_connection' => null]);
        config()->set('laravel-eet-module.lock_store', 'eet-database');
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        $sale = unconfirmedSaleForLock();

        expect(DB::table('cache_locks')->count())->toBe(0)
            ->and(freshSale($sale)->isLocked())->toBeFalse();

        holdSaleLock($sale, 'eet-database');

        expect(freshSale($sale)->isLocked())->toBeTrue();

        // the holder died: its row stays, but the lock expires after the TTL
        $this->travelTo(frozenNow()->addSeconds(121));

        expect(DB::table('cache_locks')->where('key', 'like', '%laravel-eet-module:sale:'.$sale->getKey())->count())->toBe(1)
            ->and(freshSale($sale)->isLocked())->toBeFalse()
            ->and(Eet::resubmit(freshSale($sale))->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });

    it('throws InvalidConfiguration with the key lock_store for an invalid lock store [R107, R68]', function (string $store): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        config()->set('cache.stores.eet-null', ['driver' => 'null']);
        config()->set('laravel-eet-module.lock_store', $store);

        try {
            freshSale($sale)->isLocked();

            throw new AssertionFailedError('InvalidConfiguration was not thrown.');
        } catch (InvalidConfiguration $exception) {
            expect($exception->key)->toBe('lock_store');
        }
    })->with(['unknown store' => 'does-not-exist', 'store without atomic locks' => 'eet-null']);

    it('validates only lock_store [R107, R68]', function (string $key, mixed $value): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        config()->set('laravel-eet-module.'.$key, $value);

        expect(freshSale($sale)->isLocked())->toBeFalse();
    })->with([
        'mode' => ['mode', 'dry-run'],
        'response timeout' => ['response_timeout_ms', 10],
        'resubmission connection' => ['resubmission.connection', 'does-not-exist'],
        'warn before hours' => ['overdue.warn_before_hours', 0],
    ]);
});

describe('resubmit() with a taken lock', function (): void {
    it('throws SaleLocked with the sale ID for an unconfirmed sale and sends, records, schedules and dispatches nothing [R107, R45]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        $sale = unconfirmedSaleForLock();
        fakeEetEvents();
        Queue::fake();
        holdSaleLock($sale);

        $exception = expectSaleLocked(fn (): Sale => Eet::resubmit(freshSale($sale)));

        expect($exception->saleId)->toBe($sale->getKey())
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
            ->and(attemptsOf($sale))->toHaveCount(1);
        Eet::assertSentCount(1);
        Queue::assertNothingPushed();
        Event::assertNothingDispatched();
    });

    it('throws SaleLocked from the ResubmitSale action as well [R107]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        $sale = unconfirmedSaleForLock();
        holdSaleLock($sale);

        $exception = expectSaleLocked(fn (): mixed => app(ResubmitSaleAction::class)->handle(freshSale($sale)));

        expect($exception->saleId)->toBe($sale->getKey())
            ->and(attemptsOf($sale))->toHaveCount(1);
        Eet::assertSentCount(1);
    });

    it('throws SaleLocked in any state of the sale because the lock is taken before the state is checked [R107, R45]', function (Closure $makeSale, bool $force): void {
        /** @var Sale $sale */
        $sale = $makeSale();
        $attempts = attemptsOf($sale)->count();
        $status = freshSale($sale)->status;
        Eet::fake([FakeResponse::confirmed()]);
        fakeEetEvents();
        holdSaleLock($sale);

        $exception = expectSaleLocked(fn (): Sale => Eet::resubmit(freshSale($sale), force: $force));

        expect($exception->saleId)->toBe($sale->getKey())
            ->and(freshSale($sale)->status)->toBe($status)
            ->and(freshSale($sale)->reopened_at)->toBeNull()
            ->and(attemptsOf($sale))->toHaveCount($attempts);
        Eet::assertNothingSent();
        Queue::assertNothingPushed();
        Event::assertNothingDispatched();
    })->with([
        'confirmed' => [fn (): Sale => Sale::factory()->confirmed()->create(), false],
        'fresh pending' => [fn (): Sale => Sale::factory()->create(), false],
        'stuck pending' => [function (): Sale {
            $sale = Sale::factory()->create();
            DB::table('eet_sales')->where('id', $sale->getKey())->update(['created_at' => frozenNow()->subMinutes(5)->utc()]);

            return $sale;
        }, false],
        'rejected with code 4' => [fn (): Sale => Sale::factory()->rejected(4)->create(), false],
        'rejected with code 3 without force' => [fn (): Sale => Sale::factory()->rejected(3)->create(), false],
        'rejected with code 3 with force' => [fn (): Sale => Sale::factory()->rejected(3)->create(), true],
    ]);

    it('throws NothingToResubmit for a confirmed sale while the lock is free and leaves it unchanged [R107, R45, R115]', function (): void {
        Eet::fake();
        $sale = register(cashRegister());

        expect(fn (): Sale => Eet::resubmit(freshSale($sale)))->toThrow(NothingToResubmit::class)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Confirmed)
            ->and(freshSale($sale)->confirmation_code)->toBe($sale->confirmation_code)
            ->and(attemptsOf($sale))->toHaveCount(1)
            ->and(freshSale($sale)->isLocked())->toBeFalse();
    });

    it('validates the configuration before it looks at the lock [R107, R68]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        holdSaleLock($sale);
        config()->set('laravel-eet-module.mode', 'dry-run');

        try {
            Eet::resubmit(freshSale($sale));

            throw new AssertionFailedError('InvalidConfiguration was not thrown.');
        } catch (InvalidConfiguration $exception) {
            expect($exception->key)->toBe('mode');
        }
    });

    it('checks for an open database transaction before it looks at the lock [R107, R72]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        holdSaleLock($sale);

        expect(fn (): mixed => DB::transaction(fn (): Sale => Eet::resubmit(freshSale($sale))))
            ->toThrow(ActiveDatabaseTransaction::class)
            ->and(attemptsOf($sale))->toHaveCount(1);
    });

    it('sends the sale once the lock has been released [R107, R45]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
        $sale = unconfirmedSaleForLock();
        $lock = holdSaleLock($sale);

        expectSaleLocked(fn (): Sale => Eet::resubmit(freshSale($sale)));
        $lock->release();

        expect(Eet::resubmit(freshSale($sale))->status)->toBe(SaleStatus::Confirmed)
            ->and(attemptsOf($sale))->toHaveCount(2);
    });
});

describe('automatic resubmission with a taken lock', function (): void {
    it('lets the job skip the sale silently without an exception [R107, R43]', function (): void {
        Eet::fake([FakeResponse::timeout()]);
        $sale = unconfirmedSaleForLock();
        Queue::fake();
        holdSaleLock($sale);

        dispatch_sync(new ResubmitSale((int) $sale->getKey()));

        expect(SubmissionAttempt::query()->where('sale_id', $sale->getKey())->count())->toBe(1)
            ->and(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed);
        Queue::assertNothingPushed();
    });

    it('lets eet:resubmit without --sale skip the sale without an exception [R107, R53]', function (): void {
        Eet::fake([FakeResponse::timeout(), FakeResponse::timeout()]);
        $locked = register(cashRegister('CZ00000019', Environment::Playground), saleData('1'));
        $free = register(cashRegister('CZ00000019', Environment::Playground), saleData('2'));
        holdSaleLock($locked);

        $this->artisan('eet:resubmit')
            ->expectsOutputToContain((string) $locked->getKey())
            ->assertExitCode(0);

        expect(attemptsOf($locked))->toHaveCount(1)
            ->and(attemptsOf($free))->toHaveCount(2)
            ->and(freshSale($free)->status)->toBe(SaleStatus::Confirmed);
    });
});
