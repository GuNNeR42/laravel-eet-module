<?php

declare(strict_types=1);

use Gunner42\LaravelEetModule\Enums\AttemptOutcome;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\Exceptions\SaleNotReopenable;
use Gunner42\LaravelEetModule\Facades\Eet;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Models\SubmissionAttempt;
use Gunner42\LaravelEetModule\Testing\FakeResponse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->travelTo(frozenNow());
    Queue::fake();
});

it('is reopenable without force after a rejection with code 4 or an AmbiguousError rejection [R108]', function (Closure $makeSale): void {
    /** @var Sale $sale */
    $sale = $makeSale();

    expect($sale->status)->toBe(SaleStatus::Rejected)
        ->and(freshSale($sale)->isReopenable())->toBeTrue();
})->with([
    'rejected with code 4' => fn (): Sale => Sale::factory()->rejected(4)->create(),
    'ambiguous rejection with code 8' => fn (): Sale => Sale::factory()->ambiguousRejected()->create(),
    'ambiguous rejection with code 0' => fn (): Sale => Sale::factory()->ambiguousRejected(0)->create(),
    'ambiguous rejection with an unknown code' => fn (): Sale => Sale::factory()->ambiguousRejected(999)->create(),
]);

it('is not reopenable without force after a rejection with code 2, 3, 6 or 7 [R108]', function (int $code): void {
    $sale = Sale::factory()->rejected($code)->create();

    expect(freshSale($sale)->isReopenable())->toBeFalse();
})->with([2, 3, 6, 7]);

it('is not reopenable in any other state than Rejected [R108]', function (Closure $makeSale): void {
    /** @var Sale $sale */
    $sale = $makeSale();

    expect(freshSale($sale)->isReopenable())->toBeFalse();
})->with([
    'unconfirmed' => fn (): Sale => Sale::factory()->unconfirmed()->create(),
    'confirmed' => fn (): Sale => Sale::factory()->confirmed()->create(),
    'pending' => fn (): Sale => Sale::factory()->create(),
    'overdue' => fn (): Sale => Sale::factory()->overdue()->create(),
    'playground' => fn (): Sale => Sale::factory()->playground()->create(),
]);

it('is not reopenable when a rejected sale has no rejecting attempt [R108]', function (): void {
    $sale = Sale::factory()->rejected(4)->create();
    DB::table('eet_sales')->where('id', $sale->getKey())->update(['rejecting_attempt_id' => null]);

    expect(freshSale($sale)->status)->toBe(SaleStatus::Rejected)
        ->and(freshSale($sale)->isReopenable())->toBeFalse()
        ->and(freshSale($sale)->rejectingAttempt)->toBeNull();
});

it('is no longer reopenable after the sale has been reopened [R108, R64]', function (): void {
    Eet::fake([FakeResponse::error(4), FakeResponse::timeout()]);
    $sale = register(cashRegister());

    expect(freshSale($sale)->isReopenable())->toBeTrue();

    Eet::resubmit(freshSale($sale));

    expect(freshSale($sale)->status)->toBe(SaleStatus::Unconfirmed)
        ->and(freshSale($sale)->isReopenable())->toBeFalse();
});

it('decides by the rejecting attempt, not by the last attempt [R108, R64, R67]', function (): void {
    $sale = Sale::factory()->rejected(3)->create();
    $rejecting = lastAttempt($sale);
    // a later attempt record with code 4 does not change the rejecting attempt (R64, R67)
    $later = $rejecting->replicate();
    $later->forceFill(['message_uuid' => testUuid(77), 'outcome' => AttemptOutcome::Rejected, 'error_code' => 4])->save();

    expect(freshSale($sale)->isReopenable())->toBeFalse()
        ->and(freshSale($sale)->rejectingAttempt?->getKey())->toBe($rejecting->getKey());
});

it('agrees with resubmit() without force [R108, R64]', function (int $code, bool $ambiguous): void {
    $sale = $ambiguous
        ? Sale::factory()->ambiguousRejected($code)->create()
        : Sale::factory()->rejected($code)->create();
    Eet::fake([FakeResponse::timeout()]);
    $reopenable = freshSale($sale)->isReopenable();

    try {
        Eet::resubmit(freshSale($sale));
        $reopened = true;
    } catch (SaleNotReopenable $exception) {
        expect($exception->errorCode)->toBe($code);
        $reopened = false;
    }

    expect($reopened)->toBe($reopenable)
        ->and($reopenable)->toBe($ambiguous || $code === 4);
})->with([
    'rejected 2' => [2, false],
    'rejected 3' => [3, false],
    'rejected 4' => [4, false],
    'rejected 6' => [6, false],
    'rejected 7' => [7, false],
    'ambiguous 0' => [0, true],
    'ambiguous 8' => [8, true],
    'ambiguous 999' => [999, true],
]);

it('returns the rejecting attempt as a BelongsTo relation [R108]', function (): void {
    $sale = Sale::factory()->rejected(4)->create();
    $sale = freshSale($sale);

    $attempt = $sale->rejectingAttempt;

    expect($sale->rejectingAttempt())->toBeInstanceOf(BelongsTo::class)
        ->and($attempt)->toBeInstanceOf(SubmissionAttempt::class)
        ->and($attempt?->getKey())->toBe($sale->rejecting_attempt_id)
        ->and($attempt?->outcome)->toBe(AttemptOutcome::Rejected)
        ->and($attempt?->error_code)->toBe(4);
});

it('returns the AmbiguousError attempt that rejected the sale after the R41 limit [R108, R41]', function (): void {
    $sale = Sale::factory()->ambiguousRejected(8)->create();

    expect(freshSale($sale)->rejectingAttempt?->outcome)->toBe(AttemptOutcome::AmbiguousError)
        ->and(freshSale($sale)->rejectingAttempt?->error_code)->toBe(8);
});

it('has no rejecting attempt for an unconfirmed or confirmed sale [R108]', function (Closure $makeSale): void {
    /** @var Sale $sale */
    $sale = $makeSale();

    expect(freshSale($sale)->rejectingAttempt()->first())->toBeNull()
        ->and(freshSale($sale)->rejectingAttempt)->toBeNull();
})->with([
    'unconfirmed' => fn (): Sale => Sale::factory()->unconfirmed()->create(),
    'confirmed' => fn (): Sale => Sale::factory()->confirmed()->create(),
]);

it('has no rejecting attempt after the sale has been reopened [R108, R64]', function (): void {
    Eet::fake([FakeResponse::error(4), FakeResponse::timeout()]);
    $sale = register(cashRegister());
    $rejecting = lastAttempt($sale);

    expect(freshSale($sale)->rejectingAttempt?->getKey())->toBe($rejecting->getKey());

    Eet::resubmit(freshSale($sale));

    expect(freshSale($sale)->rejectingAttempt()->first())->toBeNull()
        ->and(freshSale($sale)->rejectingAttempt)->toBeNull();
});
