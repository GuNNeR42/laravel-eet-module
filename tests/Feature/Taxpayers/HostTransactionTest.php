<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Exceptions\DuplicateCashRegister;
use Gunner42\LaravelEetModule\Exceptions\DuplicateRegistrationUnit;
use Gunner42\LaravelEetModule\Exceptions\DuplicateTaxpayer;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Models\CashRegisterCertificate;
use Gunner42\LaravelEetModule\Models\Taxpayer;
use Gunner42\LaravelEetModule\Tests\Support\Fixtures;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * R114: createTaxpayer(), createRegistrationUnit(), createCashRegister() and
 * importCertificate() write in their own savepoint inside a host transaction.
 *
 * The concurrent duplicate is simulated as the acceptance criteria describe:
 * a DB::listen() callback inserts the duplicate row right after the first
 * package query that reads the table (the existence check), i.e. outside of
 * the package savepoint, so the row survives when the savepoint is rolled back.
 * The row is a copy of a row the package itself stored before (and that was
 * deleted again), so its format is exactly the package's.
 */

beforeEach(function (): void {
    $this->travelTo(frozenNow());
});

/**
 * Takes a stored row out of the table and returns it without its id.
 *
 * @return array<string, mixed>
 */
function takeStoredRow(string $table, int $id): array
{
    $row = (array) DB::table($table)->where('id', $id)->first();
    unset($row['id']);
    DB::table($table)->where('id', $id)->delete();

    return $row;
}

/**
 * Inserts the row once, right after the first query that reads the table.
 * Returns a closure with the id of the inserted row (null = not inserted yet).
 *
 * @param  array<string, mixed>  $row
 * @return Closure(): ?int
 */
function insertConcurrentlyAfterFirstRead(string $table, array $row): Closure
{
    $insertedId = null;
    $done = false;

    DB::listen(function (QueryExecuted $query) use ($table, $row, &$insertedId, &$done): void {
        if ($done || ! str_starts_with(strtolower(ltrim($query->sql)), 'select') || ! str_contains($query->sql, $table)) {
            return;
        }

        $done = true;
        $insertedId = DB::table($table)->insertGetId($row);
    });

    return function () use (&$insertedId): ?int {
        return $insertedId;
    };
}

/**
 * Records the transaction events (class names) dispatched while the callback runs.
 *
 * @param  Closure(): void  $callback
 * @return list<class-string>
 */
function transactionEventsDuring(Closure $callback): array
{
    $events = [];
    $recording = true;
    $record = function (object $event) use (&$events, &$recording): void {
        if ($recording) {
            $events[] = $event::class;
        }
    };
    Event::listen(TransactionBeginning::class, $record);
    Event::listen(TransactionRolledBack::class, $record);

    try {
        $callback();
    } finally {
        $recording = false;
    }

    return $events;
}

/**
 * Runs the package call inside a host transaction after a host write, and
 * returns what the host observes inside and after its transaction.
 *
 * @param  Closure(): void  $hostWrite
 * @param  Closure(): mixed  $packageCall
 * @return array{levelBefore: int, levelAfter: int, events: list<class-string>, exception: ?Throwable, result: mixed, nextQuery: int}
 */
function inHostTransaction(Closure $hostWrite, Closure $packageCall): array
{
    return DB::transaction(function () use ($hostWrite, $packageCall): array {
        $hostWrite();
        $levelBefore = DB::transactionLevel();
        $exception = null;
        $result = null;

        $events = transactionEventsDuring(function () use ($packageCall, &$exception, &$result): void {
            try {
                $result = $packageCall();
            } catch (Throwable $caught) {
                $exception = $caught;
            }
        });

        return [
            'levelBefore' => $levelBefore,
            'levelAfter' => DB::transactionLevel(),
            'events' => $events,
            'exception' => $exception,
            'result' => $result,
            'nextQuery' => Taxpayer::query()->count(),
        ];
    });
}

it('throws DuplicateTaxpayer for a concurrent duplicate inside a host transaction and rolls back only its own savepoint [R114, R2]', function (): void {
    $row = takeStoredRow('eet_taxpayers', (int) Eet::createTaxpayer('CZ00000019', 'Concurrent', Environment::Playground)->getKey());
    $inserted = fn (): ?int => null;

    $observed = inHostTransaction(
        function () use ($row, &$inserted): void {
            Eet::createTaxpayer('CZ683555118', 'Host write before the call', Environment::Playground);
            // registered after the host write, so the duplicate follows the existence check of the call under test
            $inserted = insertConcurrentlyAfterFirstRead('eet_taxpayers', $row);
        },
        fn (): Taxpayer => Eet::createTaxpayer('CZ00000019', 'Mine', Environment::Playground),
    );

    expect($inserted())->not->toBeNull()
        ->and($observed['exception'])->toBeInstanceOf(DuplicateTaxpayer::class)
        ->and($observed['levelAfter'])->toBe($observed['levelBefore'])
        ->and($observed['events'])->toContain(TransactionBeginning::class)
        ->and($observed['events'])->toContain(TransactionRolledBack::class)
        ->and($observed['nextQuery'])->toBe(2)
        ->and(Taxpayer::query()->where('eic', 'CZ683555118')->exists())->toBeTrue()
        ->and(Taxpayer::query()->where('eic', 'CZ00000019')->sole()->getKey())->toBe($inserted());
});

it('throws DuplicateRegistrationUnit for a concurrent duplicate inside a host transaction and rolls back only its own savepoint [R114, R4]', function (): void {
    $taxpayer = taxpayer();
    $row = takeStoredRow('eet_registration_units', (int) Eet::createRegistrationUnit($taxpayer, 181, 'Concurrent')->getKey());
    $inserted = insertConcurrentlyAfterFirstRead('eet_registration_units', $row);

    $observed = inHostTransaction(
        function (): void {
            Eet::createTaxpayer('CZ683555118', 'Host write before the call', Environment::Playground);
        },
        fn (): mixed => Eet::createRegistrationUnit($taxpayer, 181, 'Mine'),
    );

    expect($inserted())->not->toBeNull()
        ->and($observed['exception'])->toBeInstanceOf(DuplicateRegistrationUnit::class)
        ->and($observed['levelAfter'])->toBe($observed['levelBefore'])
        ->and($observed['events'])->toContain(TransactionBeginning::class)
        ->and($observed['events'])->toContain(TransactionRolledBack::class)
        ->and($observed['nextQuery'])->toBe(2)
        ->and(Taxpayer::query()->where('eic', 'CZ683555118')->exists())->toBeTrue()
        ->and($taxpayer->registrationUnits()->where('number', 181)->sole()->getKey())->toBe($inserted());
});

it('throws DuplicateCashRegister for a concurrent duplicate inside a host transaction and rolls back only its own savepoint [R114, R7]', function (): void {
    $taxpayer = taxpayer();
    $unit = Eet::createRegistrationUnit($taxpayer, 181);
    $row = takeStoredRow('eet_cash_registers', (int) Eet::createCashRegister($unit, 'POKLADNA-1', 'Concurrent')->getKey());
    $inserted = insertConcurrentlyAfterFirstRead('eet_cash_registers', $row);

    $observed = inHostTransaction(
        function (): void {
            Eet::createTaxpayer('CZ683555118', 'Host write before the call', Environment::Playground);
        },
        fn (): mixed => Eet::createCashRegister($unit, 'POKLADNA-1', 'Mine'),
    );

    expect($inserted())->not->toBeNull()
        ->and($observed['exception'])->toBeInstanceOf(DuplicateCashRegister::class)
        ->and($observed['levelAfter'])->toBe($observed['levelBefore'])
        ->and($observed['events'])->toContain(TransactionBeginning::class)
        ->and($observed['events'])->toContain(TransactionRolledBack::class)
        ->and($observed['nextQuery'])->toBe(2)
        ->and(Taxpayer::query()->where('eic', 'CZ683555118')->exists())->toBeTrue()
        ->and($unit->cashRegisters()->where('identifier', 'POKLADNA-1')->sole()->getKey())->toBe($inserted());
});

it('returns the concurrently imported certificate inside a host transaction and keeps the host transaction at the same level [R114, R13]', function (): void {
    $taxpayer = taxpayer();
    $row = takeStoredRow('eet_cash_register_certificates', (int) importFixture($taxpayer, 'playground/CZ00000019.pem')->getKey());
    $inserted = insertConcurrentlyAfterFirstRead('eet_cash_register_certificates', $row);

    $observed = inHostTransaction(
        function (): void {
            Eet::createTaxpayer('CZ683555118', 'Host write before the call', Environment::Playground);
        },
        fn (): CashRegisterCertificate => Eet::importCertificate($taxpayer, Fixtures::read('playground/CZ00000019.pem')),
    );

    expect($inserted())->not->toBeNull()
        ->and($observed['exception'])->toBeNull()
        ->and($observed['result'])->toBeInstanceOf(CashRegisterCertificate::class)
        ->and($observed['result']?->getKey())->toBe($inserted())
        ->and($observed['levelAfter'])->toBe($observed['levelBefore'])
        ->and($observed['events'])->toContain(TransactionBeginning::class)
        ->and($observed['events'])->toContain(TransactionRolledBack::class)
        ->and($observed['nextQuery'])->toBe(2)
        ->and(Taxpayer::query()->where('eic', 'CZ683555118')->exists())->toBeTrue()
        ->and(CashRegisterCertificate::query()->where('taxpayer_id', $taxpayer->getKey())->count())->toBe(1);
});

it('rethrows a concurrency error of the certificate insert inside a host transaction as DeadlockException without the PEM or the encrypted key anywhere in its chain [R15, R114]', function (): void {
    $taxpayer = taxpayer();
    $row = takeStoredRow('eet_cash_register_certificates', (int) importFixture($taxpayer, 'playground/CZ00000019.pem')->getKey());
    insertConcurrentlyAfterFirstRead('eet_cash_register_certificates', $row);
    // Laravel treats the unique violation as a concurrency error (as a deadlock or
    // lock timeout would be) and throws DeadlockException out of the savepoint
    app()->instance(ConcurrencyErrorDetector::class, new class implements ConcurrencyErrorDetector
    {
        public function causedByConcurrencyError(Throwable $e): bool
        {
            return $e instanceof QueryException && str_contains($e->getMessage(), 'eet_cash_register_certificates');
        }
    });

    $observed = inHostTransaction(
        function (): void {
            Eet::createTaxpayer('CZ683555118', 'Host write before the call', Environment::Playground);
        },
        fn (): CashRegisterCertificate => Eet::importCertificate($taxpayer, Fixtures::read('playground/CZ00000019.pem')),
    );

    $exception = $observed['exception'];
    $secrets = [
        'certificate PEM body' => substr(str_replace(["\n", "\r"], '', (string) preg_replace('/-----[A-Z ]+-----/', '', Fixtures::certificate('playground/CZ00000019.pem'))), 0, 64),
        'private key PEM body' => substr(str_replace(["\n", "\r"], '', (string) preg_replace('/-----[A-Z ]+-----/', '', Fixtures::read('playground/CZ00000019.key.pem'))), 0, 64),
        'Laravel encrypted payload' => 'eyJpdiI6',
        'stored ciphertext' => (string) $row['private_key'],
    ];

    expect($exception)->toBeInstanceOf(DeadlockException::class)
        ->and($observed['levelAfter'])->toBe($observed['levelBefore'])
        ->and(Taxpayer::query()->where('eic', 'CZ683555118')->exists())->toBeTrue();

    for ($link = $exception; $link instanceof Throwable; $link = $link->getPrevious()) {
        $texts = [$link->getMessage()];

        if ($link instanceof QueryException) {
            expect($link->getBindings())->toBe([], 'A '.$link::class.' in the chain carries bindings.');
            $texts[] = $link->getSql();
        }

        foreach ($secrets as $name => $secret) {
            foreach ($texts as $text) {
                expect(str_replace(["\n", "\r", '\\/'], ['', '', '/'], $text))->not->toContain($secret, "The {$name} leaked into ".$link::class.'.');
            }
        }
    }
});
