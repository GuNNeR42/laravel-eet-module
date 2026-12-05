---
name: laravel-eet-module-development
description: >
  Register sales with the Czech EET 2.0 service from Laravel applications using
  gunner42/laravel-eet-module: taxpayers, cash registers, certificates, sales,
  reversals, resubmission, monitoring and the test fake.
license: MIT
metadata:
  author: GuNNeR42
---

# EET 2.0 Module

Use this skill when a Laravel application registers sales with the Czech EET 2.0 service (`gunner42/laravel-eet-module`).

## Primary Goal

- register every sale through the `Eet` facade (or the Actions) and show the POK only when `hasValidConfirmationCode()` is true

## Workflow

### 1. Install and configure

- `composer require gunner42/laravel-eet-module`
- `php artisan vendor:publish --tag="laravel-eet-module-migrations"` and `php artisan migrate` (again after every upgrade; 2.0.0 adds `deadline_at` / `deadline_warned_at`)
- optionally `--tag="laravel-eet-module-config"` / `--tag="laravel-eet-module-lang"`
- make sure the cache store (`lock_store`, default store) supports atomic locks (redis, database, memcached, dynamodb, file) and the queue connection (`resubmission.connection`) is a real queue (not sync, deferred, background, null); otherwise operations throw `InvalidConfiguration` with the key
- keep `default_environment = playground` until the taxpayer has a production certificate

### 2. Set up taxpayers and certificates

```php
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Facades\Eet;

$taxpayer = Eet::createTaxpayer('CZ00000019', 'Firma s.r.o.', Environment::Playground);
$unit = Eet::createRegistrationUnit($taxpayer, 181);
$cashRegister = Eet::createCashRegister($unit, 'POKLADNA-1');
Eet::importCertificate($taxpayer, $contents, $password); // PKCS#12 or PEM
```

- CLI: `php artisan eet:certificate:import path.p12 --taxpayer=CZ00000019 [--password-stdin]`
- legacy CA EET `.p12` needs OpenSSL legacy support (`Eet::supportsLegacyPkcs12()`); otherwise convert to PEM (`openssl pkcs12 -legacy -in cert.p12 -out cert.pem`)
- for user input, import through `app(\Gunner42\LaravelEetModule\Actions\ImportCertificate::class)->handle(...)` instead of the facade (the facade frame holds the password)
- `Eet::changeEnvironment($taxpayer, Environment::Production)` affects only new sales; playground sales are not sent again, but `register()` with the same data after the switch creates a binding production sale
- before going live run `php artisan eet:verify EIC UNIT CASH-REGISTER` (or `Eet::verifyConnection()`) in production
- only a certificate of the message's environment signs (production ⇔ `$certificate->hasProductionPolicy()`, the pinned one too; a sale uses its stored environment); otherwise the attempt is `CertificateUnavailable` and retried. Importing a certificate of the other environment is allowed
- the create/import calls may run inside your `DB::transaction()`: a concurrent duplicate throws `Duplicate*` (import returns the stored certificate) and your transaction stays usable
- find a sale across environments with `Sale::query()->where('eic', …)->where('registration_unit_number', …)->where('cash_register_identifier', …)->where('sequence_number', …)`
- after the first production confirmation set `response_signer.production.common_name` from the stored `signer_subject` (`eet:status` shows it)

### 3. Renew certificates (production only)

```php
$renewal = Eet::renewCertificate($certificate); // CertificateRenewal|null (null = renewed elsewhere right now)
```

- schedule `Schedule::command('eet:certificate:renew')->daily();` — renews production certificates within `renewal.days_before_expiry` (default 21) days of expiry and continues unfinished renewals; `--certificate=ID` renews manually (also after `Failed`), `--dry-run` only lists (and reports certificates that cannot be renewed)
- the result is the renewal state (`RenewalStatus`) and `problem` (`RenewalProblem`), not an exception; `CertificateNotRenewable` only when a new renewal cannot start (playground, invalid, unusable key, already renewed)
- on success the successor (same CN, issuer DN and AKI, production policy, signature verified by the issuer from the stored chain) is stored for the same taxpayer and pinned cash registers switch to it; listen to `CertificateRenewed` / `CertificateRenewalFailed` (queueable, `SerializesModels`)
- CA EET API calls dispatch no HTTP client events; test them with `Http::fake()`
- config: `renewal.endpoint`, `renewal.allowed_hosts`, `renewal.days_before_expiry`, `renewal.max_wait_seconds`, `renewal.timeout_ms`
- import production certificates with their chain (DIS+ PKCS#12 has it; PEM: append the issuing CA); without the issuer in the stored chain the renewal fails with `CertificateMismatch`
- a legacy PKCS#12 from CA EET needs `Eet::supportsLegacyPkcs12()`; otherwise the renewal fails with `CertificateUnreadable` / `unsupported_legacy_format`

### 4. Register sales

```php
use Gunner42\LaravelEetModule\Data\SaleData;
use Gunner42\LaravelEetModule\ValueObjects\Amount;

$sale = Eet::register($cashRegister, new SaleData('2027/0001', now(), Amount::fromString('100.00')));
$pok = $sale->hasValidConfirmationCode() ? $sale->confirmation_code : null;
```

- the result is the sale in its status (`Confirmed`, `Verified`, `Rejected`, `Unconfirmed`), not an exception; unconfirmed sales are resubmitted by the queued `ResubmitSale` job
- an exception from a host event listener is passed on by `register()`, `reverse()` and `resubmit()` and may come after the sale was stored and sent; any exception that is not a package domain exception may come after the sale exists, so retry with the same data (returns the stored sale), never with a new sequence number
- call outside of database transactions (`ActiveDatabaseTransaction` otherwise)
- validation errors: `InvalidSaleData` (`field`, `problem`), `DuplicateSequenceNumber`
- reversal: `Eet::reverse($sale, new ReversalData($cashRegister, 'S-1', now(), Amount::fromString('100.00')))`
- reopen a rejected sale: `Eet::resubmit($sale)` (codes 2, 3, 6, 7 need `force: true`); `$sale->isReopenable()` says whether it works without force, `$sale->rejectingAttempt` holds the code and text
- `Eet::resubmit()` throws `NothingToResubmit` (`saleId`, `status`) when there is nothing to send under the lock (`Confirmed`, `Verified`, `Withdrawn`, fresh `Pending`; BREAKING in 2.2.0, before it returned the sale); the job and `eet:resubmit` skip such sales silently
- `Eet::resubmit()` throws `SaleLocked` (`saleId`) while another attempt for the sale is running (since 2.0.0; nothing is changed); `$sale->isLocked()` only shows that state, e.g. "sending in progress"

- withdraw an unsent sale (`Unconfirmed`, all attempts `CertificateUnavailable`, `$sale->isWithdrawable()`) with `Eet::withdraw($sale)` or `php artisan eet:withdraw ID [--force]`: status `Withdrawn`, event `SaleWithdrawn`, never sent again; `SaleNotWithdrawable` / `SaleLocked` otherwise
- withdrawal does not fulfil the filing obligation: register the sale again (also after 48 h); `register()` with the same data returns the `Withdrawn` sale and sends nothing, so register again only with another EIČ, environment or sequence number; reversing a withdrawn sale registers a negative sale without a positive one; residual risk: any failure between sending and storing the attempt (process crash, database error) or an attempt past the lock TTL may have reached EET although the sale looks unsent / stays `Withdrawn`

### 5. React and monitor

- listen to `SaleConfirmed`, `SaleRejected`, `SaleUnconfirmed`, `SaleOverdue`, `SaleDeadlineApproaching`, `SaleReopened`, `SaleWithdrawn`, `SaleVerified`, `SalePreflightWarned` (`Gunner42\LaravelEetModule\Events`)
- use `ShouldQueue` listeners for mails and other slow side effects: a synchronous listener of a sale event runs under the sale's lock (TTL `response_timeout_ms` + 30 s), and a throwing listener stops the other listeners of the event and is passed on to the caller (the job reports it; `eet:resubmit` and `eet:status` exit with 1)
- set `overdue.warn_before_hours` (1–47, default `null` = off) to get `SaleDeadlineApproaching` once per sale before the 48 h deadline
- list sales that need attention with `Sale::query()->overdue()` and `Sale::query()->deadlineWithin($hours)` (1–47; disjoint with `overdue()`)
- schedule `eet:resubmit`, `eet:status` (exit code 1 = attention needed, incl. certificates in the renewal window without a successor and failed renewals) and `eet:certificate:renew` daily; optionally `eet:prune --days=N`
- check the connection with `Eet::verifyConnection($cashRegister)` or `php artisan eet:verify EIC UNIT CASH-REGISTER`

### 6. Test the application

```php
use Gunner42\LaravelEetModule\Testing\FakeResponse;

Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);
// ... code under test ...
Eet::assertSentCount(1);
```

- `FakeResponse::confirmed()`, `::error(int|ErrorCode)`, `::timeout()`, `::transportError()`, `::raw($xml)`
- certificate renewal calls the CA EET API through the Laravel HTTP client: fake it with `Http::fake()` and `Sleep::fake()`
- factories: `Sale::factory()->confirmed()`, `->unconfirmed()`, `->rejected()`, `->ambiguousRejected()`, `->playground()`, `->overdue()`, `->unsent()`, `->withdrawn()`

## Rules, References, and Templates

Read before executing:

- `README.md` of the package
- `config/laravel-eet-module.php`

## Examples

- a POS controller registers the sale, prints the POK when `hasValidConfirmationCode()` is true, otherwise prints the receipt with the unique sale code and lets the queue resubmit
- an admin page lists `Rejected` production sales and offers "send again" through `Eet::resubmit($sale)`

## Anti-patterns

- never pass floats for amounts; use `Amount::fromString()` or `Amount::fromHalere()`
- do not call `register()` or `renewCertificate()` inside `DB::transaction()`
- do not try to renew playground certificates or store the downloaded PKCS#12 yourself
- do not treat a POK of a test sale (`is_test`) as valid; use `hasValidConfirmationCode()`
- do not automate `--force` reopening in a loop
- do not call `isLocked()` before `resubmit()` to avoid `SaleLocked`; catch `SaleLocked` (and `NothingToResubmit`) instead
- do not treat `withdraw()` as a storno or as fulfilled registration; storno is `reverse()`, a withdrawn sale must be registered again
- do not print EET error texts without escaping them
- do not use `Eet::fake()` outside of tests (it throws)
