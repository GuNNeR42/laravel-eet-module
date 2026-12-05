<div align="center">
    <h1>EET 2.0 Module</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/gunner42/laravel-eet-module"><img src="https://img.shields.io/packagist/v/gunner42/laravel-eet-module.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/gunner42/laravel-eet-module"><img src="https://img.shields.io/packagist/php-v/gunner42/laravel-eet-module.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/gunner42/laravel-eet-module"><img src="https://badge.laravel.cloud/badge/gunner42/laravel-eet-module?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/gunner42/laravel-eet-module/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/gunner42/laravel-eet-module/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/gunner42/laravel-eet-module"><img src="https://img.shields.io/packagist/dt/gunner42/laravel-eet-module.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Laravel package for the Czech electronic registration of sales (EET 2.0, interface v4): taxpayers, registration units, cash registers and cash register certificates in your database, signed data messages sent synchronously to the EET service, verified confirmations (POK), automatic resubmission, reversals and a test double for your own tests.

## Requirements

- PHP 8.3+, `ext-dom`, `ext-openssl`
- Laravel 12 or 13
- a cache store with atomic locks (`redis`, `database`, `memcached`, `dynamodb`, `file`) and a real queue connection (not `sync`, `deferred`, `background` or `null`)

## Installation

```bash
composer require gunner42/laravel-eet-module
php artisan vendor:publish --tag="laravel-eet-module-migrations"
php artisan migrate
```

When you upgrade the package, publish the migrations again and run `migrate`: version 2.0.0 adds a migration (`deadline_at`, `deadline_warned_at` on `eet_sales`) that computes the 48 h deadline of existing sales. Run it together with deploying the new code, so that no older release stores sales in the meantime.

```bash
php artisan vendor:publish --tag="laravel-eet-module-migrations"
php artisan migrate
```

Optionally publish the configuration and the translations (`cs`, `en`):

```bash
php artisan vendor:publish --tag="laravel-eet-module-config"
php artisan vendor:publish --tag="laravel-eet-module-lang"
```

`--tag="laravel-eet-module"` publishes all three. The package has no routes and no views.

## Configuration

The configuration lives in `config/laravel-eet-module.php`. Every value outside the valid values throws `InvalidConfiguration` with the key before anything is stored or sent.

| Key | Default | Notes |
|---|---|---|
| `default_environment` | `playground` | environment of new taxpayers (`playground`, `production`) |
| `mode` | `live` | `verification` sends `overeni="true"` (no legal effect) |
| `endpoints.playground` / `endpoints.production` | official endpoints | `https`, host from `endpoints.allowed_hosts.*`, port 443, no IP address |
| `endpoints.allowed_hosts.playground` / `.production` | `['pg.trzbyeet.gov.cz']` / `['trzbyeet.gov.cz']` | non-empty list of DNS names; IP addresses are never allowed |
| `response_timeout_ms` | `4000` | at least 2000 (legal minimum) |
| `response_max_bytes` | `65536` | larger responses are a transport error |
| `proxy` | `null` | `http(s)` proxy URL; `HTTP(S)_PROXY` from the environment is ignored |
| `timezone` | `Europe/Prague` | used for `dat_trzby` and `dat_odesl` |
| `minimum_occurred_at.*` | `2026-07-01 00:00` / `2026-11-01 00:00` | earliest sale per environment |
| `response_trust_store` | `null` | `null` = bundled I.CA certificates; or a PEM with your own CA |
| `response_trust_store_max_certificates` | `10` | maximum number of certificates in `response_trust_store` (at least 2) |
| `response_signer.*` | GFŘ identity | expected signer of confirmations; set `production.common_name` once you know it (see `eet:status`) |
| `response_clock_tolerance_seconds` | `600` | allowed difference of `dat_prij` |
| `lock_store` | `null` | cache store for the per-sale and per-certificate locks (default store) |
| `resubmission.connection`, `.queue`, `.backoff`, `.min_backoff`, `.max_ambiguous_attempts` | default connection, `[60, 300, 900, 3600]`, `30`, `3` | resubmission job |
| `verification.sequence_number` | `OVERENI` | `porad_cis` of `Eet::verifyConnection()` |
| `overdue.warn_before_hours` | `null` | `null` (off) or 1–47: dispatch `SaleDeadlineApproaching` this many hours before the 48 h deadline |
| `retention.raw_xml_days` | `null` | default age for `eet:prune` |
| `renewal.endpoint` | `https://ca.caeet.gov.cz/api` | CA EET API; `https`, host from `renewal.allowed_hosts`, port 443, no IP address |
| `renewal.allowed_hosts` | `['ca.caeet.gov.cz', 'ca.zkus.caeet.gov.cz', 'ca.test.caeet.gov.cz']` | non-empty list of DNS names |
| `renewal.days_before_expiry` | `21` | renewal window in days (1–365) |
| `renewal.max_wait_seconds` | `120` | how long one run waits for the issue of a certificate (0 = ask once) |
| `renewal.timeout_ms` | `10000` | timeout of one CA EET API call (at least 1000) |

The `file` lock store does not work across several servers.

The CN of the production signing certificate of the EET service is not published yet. Until `response_signer.production.common_name` is set, every production confirmation must be signed by the GFŘ `organizationIdentifier` with a CN without "playground", and `eet:status` reports this. After the first production confirmation, take the CN from the stored `signer_subject` of that attempt (`eet:status` prints the subject and the fingerprint) and set it in the configuration.

## Usage

### Taxpayers, registration units and cash registers

```php
use Gunner42\LaravelEetModule\Enums\Environment;
use Gunner42\LaravelEetModule\Facades\Eet;

$taxpayer = Eet::createTaxpayer('CZ00000019', 'Firma s.r.o.', Environment::Playground);
$unit = Eet::createRegistrationUnit($taxpayer, 181, 'Prodejna Brno');
$cashRegister = Eet::createCashRegister($unit, 'POKLADNA-1', 'Pokladna 1');

Eet::changeEnvironment($taxpayer, Environment::Production); // applies to new sales only
```

These four calls may run inside a database transaction of your application. The insert runs in its own savepoint, so a duplicate created concurrently by another process throws `DuplicateTaxpayer`, `DuplicateRegistrationUnit` or `DuplicateCashRegister` (`importCertificate()` returns the concurrently stored certificate) and your transaction stays open and usable, also on PostgreSQL.

### Going live

- Before production use, check the connection in production with `php artisan eet:verify` or `Eet::verifyConnection()` (verification mode: nothing is stored or registered).
- After `changeEnvironment()`, sales created in the playground are not sent again by themselves: they stay in the playground. Calling `register()` again with the same data creates a new, **binding** sale in production. A playground POK does not fulfil the filing obligation.
- A sale is identified per environment. To find it regardless of the environment, query the model:

```php
use Gunner42\LaravelEetModule\Models\Sale;

$sales = Sale::query()
    ->where('eic', 'CZ00000019')
    ->where('registration_unit_number', 181)
    ->where('cash_register_identifier', 'POKLADNA-1')
    ->where('sequence_number', '2027/0001')
    // ->where('occurred_at', $sale->occurred_at) // optionally the stored EET timestamp
    ->get(); // one sale per environment at most
```

### Cash register certificates

```php
$certificate = Eet::importCertificate($taxpayer, file_get_contents($path), $password);
```

Or from the command line (the password is asked as a hidden question, or read from the first line of standard input):

```bash
php artisan eet:certificate:import /path/to/certificate.p12 --taxpayer=CZ00000019
printf '%s\n' "$PASSWORD" | php artisan eet:certificate:import /path/to/certificate.p12 --password-stdin --no-interaction
```

PKCS#12 and PEM (certificate, optionally encrypted key and chain) are accepted. The key is stored encrypted with the Laravel encrypter (`APP_KEY`); the password is never stored. A certificate is selected at every attempt: the pinned certificate of the cash register, otherwise a valid certificate whose CN equals the taxpayer EIČ with the latest `validTo`.

Only a certificate of the environment the message goes to is used: a production sale (and `verifyConnection()` of a production taxpayer) is signed only by a production certificate (`$certificate->hasProductionPolicy()`, policy `1.2.203.19122063.10.1.…`), a playground sale only by any other certificate. This applies to the pinned certificate too. The environment of a sale is the one stored when it was registered, not the current environment of the taxpayer. When no certificate of that environment is available, the attempt ends with `CertificateUnavailable` and is retried: since 2.2.0 a production sale with only a playground certificate stays `Unconfirmed` instead of being sent and rejected with code 4. Importing a certificate of the other environment is allowed (e.g. before `changeEnvironment()`) and does not change the environment of the taxpayer.

The PKCS#12 files issued by CA EET use a legacy format (RC2-40, 3DES) that OpenSSL 3 reads only with the legacy provider. `Eet::supportsLegacyPkcs12()` tells whether your runtime can read them. Otherwise convert the file to PEM once:

```bash
openssl pkcs12 -legacy -in certificate.p12 -out certificate.pem
```

In code that handles user input, call the import through the action (`app(\Gunner42\LaravelEetModule\Actions\ImportCertificate::class)->handle(...)`) or the manager (`app(\Gunner42\LaravelEetModule\Eet::class)->importCertificate(...)`) rather than the facade, and set `zend.exception_ignore_args=On`: the stack frame of a facade call holds its plain arguments.

### Certificate renewal

A cash register certificate is valid for 366 days. The package renews **production** certificates (certificate policy `1.2.203.19122063.10.1.…`) through the CA EET API before they expire; playground certificates are never renewed.

```php
$renewal = Eet::renewCertificate($certificate); // CertificateRenewal, or null while another process renews it
```

One call takes as many steps as it can: it asks for unfinished requests, submits the request for a successor, waits for the issue (at most `renewal.max_wait_seconds`), downloads the PKCS#12, checks it (same CN, later `validTo`, serial number and validity as announced by CA EET, production policy, same issuer DN and authority key identifier, and a signature verified by the issuer certificate from the stored chain of the renewed certificate; otherwise `CertificateMismatch`), stores the successor, switches every cash register pinned to the old certificate to the successor in the same transaction and acknowledges the download. Each API call is authenticated with a short-lived RS256 token signed by the key of the renewed certificate. CA EET API calls dispatch no Laravel HTTP client events (`RequestSending`, `ResponseReceived`, `ConnectionFailed`), so loggers such as Telescope never see the token or the PKCS#12; `Http::fake()` still answers and records them. The result of the API is the state of the renewal (`RenewalStatus`: `Requesting`, `InProcess`, `Downloading`, `Acknowledging`, `Completed`, `Failed`) and its `problem` (`RenewalProblem`), never an exception. An unfinished renewal continues on the next call.

- Import the certificate **with its certificate chain** (the PKCS#12 from DIS+ contains it; for PEM append the issuing CA certificate). Without the issuer of the renewed certificate in the stored chain the successor cannot be verified and the renewal fails closed with `CertificateMismatch` (`eet:status` reports it).
- `CertificateNotRenewable` (`problem`: `NotProductionCertificate`, `CertificateNotValid`, `CertificateUnusable`, `AlreadyRenewed`) when a new renewal cannot start; `ActiveDatabaseTransaction` inside a database transaction.
- Temporary problems (`TemporaryError`, `UnknownPendingRequest`) keep the state; the next run tries again while the certificate is valid. `UnknownPendingRequest` means CA EET has an unfinished request the package does not know (e.g. from DIS+); finish it there or wait until it ends.
- Final problems end in `Failed` and dispatch `CertificateRenewalFailed`; automatic renewal of that certificate stops. Renew it again manually with `Eet::renewCertificate()` or `eet:certificate:renew --certificate=ID`; a request already issued by CA EET is taken over (the PKCS#12 can be downloaded for 30 days).
- `$certificate->successor()`, `->predecessor()`, `->latestRenewal()`, `->renewals()`, `->hasProductionPolicy()` and `->isInRenewalWindow()` describe the state. The old certificate is kept.

Schedule the command daily (`--dry-run` lists what it would process and reports certificates that cannot be renewed; `--certificate=ID` together with `--taxpayer` rejects a certificate of another taxpayer); it processes certificates in the renewal window (`renewal.days_before_expiry`, default 21 days) and continues active renewals:

```php
Schedule::command('eet:certificate:renew')->daily();
```

The downloaded PKCS#12 and its password are never stored, logged or cached. If CA EET delivers the legacy PKCS#12 format and your runtime cannot read it (`Eet::supportsLegacyPkcs12()` is `false`), the renewal fails with `CertificateUnreadable` (`problem_detail` = `unsupported_legacy_format`) without acknowledging the download; enable the OpenSSL legacy provider and renew manually within 30 days.

### Registering a sale

```php
use Gunner42\LaravelEetModule\Data\SaleData;
use Gunner42\LaravelEetModule\Enums\SaleStatus;
use Gunner42\LaravelEetModule\ValueObjects\Amount;

$sale = Eet::register($cashRegister, new SaleData(
    sequenceNumber: '2027/0001',
    occurredAt: now(),
    totalAmount: Amount::fromString('3264.50'),
));

if ($sale->hasValidConfirmationCode()) {
    echo $sale->confirmation_code; // POK for the receipt
}
```

The result of the submission is not an exception: the sale is returned as `Confirmed`, `Verified`, `Rejected` or `Unconfirmed`. Unconfirmed sales are resubmitted by the queued `ResubmitSale` job with the configured backoff until the EET service confirms or rejects them. Registering the same data twice returns the existing sale unchanged, in whatever status it has (including `Withdrawn`); check the status of the returned sale.

An exception thrown by one of your event listeners is passed on by `register()`, `reverse()` and `resubmit()`, and it may come after the sale was stored and sent. Any exception that is not a domain exception of this package may therefore come after the sale exists: retry with the same data (same sequence number and time), which returns the stored sale, never with a new sequence number. A listener exception also stops the other listeners of the same event, and a synchronous listener of a sale event runs while the sale's lock is held (TTL `response_timeout_ms` + 30 s), so implement mails, webhooks and other slow side effects as `ShouldQueue` listeners. The `ResubmitSale` job reports a listener exception and ends successfully; `eet:resubmit` and `eet:status` report it and exit with 1.

`register()`, `reverse()` and `resubmit()` refuse to run inside an open database transaction of your application (`ActiveDatabaseTransaction`): a rollback would delete the record of a sale the EET service already accepted.

Amounts are `Amount` value objects in halere; floats are never accepted. Local warnings (sale in the future, unusual registration unit number, certificate CN differing from the EIČ) are stored in `$sale->preflightWarnings()`; warnings of the EET service in `$sale->warnings()`.

### Reversals

```php
use Gunner42\LaravelEetModule\Data\ReversalData;

$reversal = Eet::reverse($sale, new ReversalData($cashRegister, '2027/0002', now(), Amount::fromString('3264.50')));
```

### Resubmitting

`Eet::resubmit($sale)` makes one immediate attempt for an unconfirmed or stuck sale. When the sale has nothing to send under its lock (`Confirmed`, `Verified`, `Withdrawn` or a fresh `Pending`), it throws `NothingToResubmit` (`$exception->saleId`, `$exception->status`) and changes nothing; typically another process confirmed the sale in the meantime. **Breaking in 2.2.0:** until 2.1 such a sale was returned unchanged. The queued job and `eet:resubmit` without `--sale` skip it silently; `eet:resubmit --sale=ID` prints `Sale {ID} skipped: nothing to resubmit ({status}).`. When another attempt for the sale is running right now, it throws `SaleLocked` (`$exception->saleId`) and changes nothing. **Breaking in 2.0.0:** until 1.x the sale was returned unchanged. The queued job and `eet:resubmit` without `--sale` skip a locked sale silently; `eet:resubmit --sale=ID` lists it as skipped.

`$sale->isLocked()` tells whether an attempt is running at this moment (for display only, e.g. "sending in progress"); it never takes the lock.

### Withdrawing an unsent sale

A sale that will never get a certificate (e.g. a production sale of a taxpayer that has only a playground certificate) can be withdrawn when no message was sent for it:

```php
if ($sale->isWithdrawable()) {          // Unconfirmed and every attempt is CertificateUnavailable
    $sale = Eet::withdraw($sale);       // status Withdrawn, dispatches SaleWithdrawn
}
```

```bash
php artisan eet:withdraw 42           # prints the sale and asks for confirmation
php artisan eet:withdraw 42 --force   # without the question
```

`withdraw()` runs under the sale's lock and checks again under it: `SaleNotWithdrawable` (`saleId`) when the sale is not `Unconfirmed` or any attempt may have reached the EET service (also `Timeout` or `TransportError`), `SaleLocked` while an attempt is running, `ActiveDatabaseTransaction` inside a database transaction. A `Withdrawn` sale is never sent again, is never overdue and is counted by `eet:status` without affecting its exit code. A verified confirmation of an attempt that was already running still turns it into `Confirmed`.

- Withdrawing does **not** fulfil the filing obligation: register the sale again (the obligation remains after 48 h), typically as a new sale with the current taxpayer data.
- `register()` with the same data in the same environment returns the withdrawn sale unchanged and sends nothing. Check the returned status and register again only with another EIČ, environment or sequence number.
- Reversing a withdrawn sale (`reverse()`) registers a negative sale without a positive one; the package does not prevent it.
- Residual risks: any failure between sending a message and storing its attempt (a process crash, or a database error while storing the attempt) leaves no attempt record, so such a sale can look unsent although the message may have reached the EET service; an attempt that outlives the lock TTL (`response_timeout_ms` + 30 s) can store a sent outcome after the withdrawal and the sale stays `Withdrawn` although the message may have reached the EET service.

### Rejected sales

A sale rejected with code 4 or after repeated ambiguous errors can be reopened with `Eet::resubmit($sale)` or `php artisan eet:resubmit --sale=ID`; `$sale->isReopenable()` tells whether that works without force, and `$sale->rejectingAttempt` is the attempt with the code and text of the rejection. Codes 2, 3, 6 and 7 need `force: true` / `--force`. Do not automate `--force` in a loop: it bypasses the limit of ambiguous errors.

### The 48 h deadline

Every sale stores `deadline_at` (`occurredAt` + 48 h). `$sale->isOverdue()` is true for a live production sale that is still unconfirmed (or stuck) after it. For lists use the scopes:

```php
Sale::query()->overdue()->get();           // past the deadline
Sale::query()->deadlineWithin(6)->get();   // deadline ends within 6 h (1–47), not yet past it
```

### Verifying the connection

```php
$result = Eet::verifyConnection($cashRegister); // nothing is stored
```

```bash
php artisan eet:verify CZ00000019 181 POKLADNA-1
```

### Events

`SaleConfirmed`, `SaleVerified`, `SaleRejected`, `SaleUnconfirmed`, `SaleOverdue` (more than 48 h unconfirmed in production), `SaleDeadlineApproaching` (once per sale, `overdue.warn_before_hours` before the deadline; a sale first checked after the deadline only gets `SaleOverdue`), `SaleReopened`, `SaleWithdrawn` and `SalePreflightWarned` in `Gunner42\LaravelEetModule\Events`, dispatched after the database write is committed. After an attempt the order is: the status event, one `SalePreflightWarned` with all new local warnings, `SaleOverdue` or `SaleDeadlineApproaching`; then, after a retryable outcome and once the sale's lock is released, the resubmission is scheduled. Certificate renewal dispatches `CertificateRenewed` (`certificate`, `successor`, `renewal`) and `CertificateRenewalFailed` (`certificate`, `renewal`, `problem`), also after the commit; both use `SerializesModels`, so they can be queued.

### Artisan commands

| Command | Purpose |
|---|---|
| `eet:certificate:import {path} {--taxpayer=} {--password-stdin}` | import a certificate |
| `eet:certificate:renew {--taxpayer=*} {--certificate=*} {--dry-run}` | renew certificates in the renewal window; exits with 1 after a failed renewal or a temporary problem |
| `eet:verify {eic} {registration-unit} {cash-register}` | verification message |
| `eet:resubmit {--sale=*} {--force}` | resubmit now, reopen given sales |
| `eet:status` | monitoring (sales, configuration, certificates in the renewal window without a successor, failed renewals); exits with 1 when something needs attention |
| `eet:prune {--days=}` | delete the raw XML of old attempts |
| `eet:withdraw {sale} {--force}` | withdraw an unsent sale after a confirmation; exits with 1 when nothing was withdrawn |

The package schedules nothing itself. Schedule the safety nets in your application:

```php
Schedule::command('eet:resubmit')->everyFifteenMinutes();
Schedule::command('eet:status')->hourly();
Schedule::command('eet:certificate:renew')->daily();
```

## Testing your application

```php
use Gunner42\LaravelEetModule\Data\SaleMessage;
use Gunner42\LaravelEetModule\Testing\FakeResponse;

Eet::fake([FakeResponse::timeout(), FakeResponse::confirmed()]);

$sale = Eet::register($cashRegister, $data); // Unconfirmed
Eet::resubmit($sale);                        // Confirmed

Eet::assertSent(fn (SaleMessage $message): bool => $message->totalAmount === '3264.50');
Eet::assertSentCount(2);
```

Under the fake nothing is sent and no certificate is needed; sales are marked `is_fake`. `Eet::fake()` and `Eet::createMessageUuidsUsing()` throw outside of tests. The factories `Sale::factory()->confirmed()`, `->unconfirmed()`, `->rejected()`, `->ambiguousRejected()`, `->playground()`, `->overdue()`, `->unsent()` and `->withdrawn()` create sales with their attempts.

## Security notes

- Error and warning texts from the EET service may contain HTML characters; escape them when displaying them.
- Middleware registered with `Http::globalMiddleware()` does not apply to the requests to the EET service and the CA EET API; `Http::fake()` does.
- The data is kept permanently; the EIČ of a natural person may contain the birth number (GDPR). The package does not delete personal data.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to EET 2.0 Module! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [GuNNeR42](https://github.com/gunner42)
- [All Contributors](../../contributors)

## License

EET 2.0 Module is open-sourced software licensed under the [MIT license](LICENSE.md).
