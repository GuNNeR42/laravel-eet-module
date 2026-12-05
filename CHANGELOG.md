# Release Notes

## [Unreleased](https://github.com/gunner42/laravel-eet-module/compare/v2.2.0...main)

## [v2.2.0](https://github.com/gunner42/laravel-eet-module/compare/v2.1.0...v2.2.0) - 2026-12-05

### Breaking

- `Eet::resubmit()` and `Actions\ResubmitSale::handle()` throw the new `NothingToResubmit` exception (`int $saleId`, `SaleStatus $status`) when the sale has nothing to send under its lock (`Confirmed`, `Verified`, `Withdrawn` or a fresh `Pending`), instead of returning the sale unchanged (#15). A returned sale now always carries the attempt made by that call. The resubmission job and `eet:resubmit` without `--sale` skip such a sale silently; `eet:resubmit --sale=ID` prints `Sale {ID} skipped: nothing to resubmit ({status}).` without affecting the exit code. Released as a minor version despite this change.

### Added

- Withdrawing a sale that never reached EET (#18): `Eet::withdraw(Sale): Sale`, `Actions\WithdrawSale`, the final status `SaleStatus::Withdrawn`, the `SaleWithdrawn` event, the `SaleNotWithdrawable` exception (`int $saleId`), `Sale::isWithdrawable()` and the `eet:withdraw {sale} {--force}` command (asks for confirmation; exit 0 when withdrawn, 1 otherwise). Only an `Unconfirmed` sale whose attempts all ended with `CertificateUnavailable` (nothing was sent) can be withdrawn; it throws `SaleLocked` while an attempt holds the sale lock and `ActiveDatabaseTransaction` inside a database transaction. A withdrawn sale is never sent, is excluded from overdue and deadline checks and only counts in `eet:status`. Withdrawing does not fulfil the obligation to register the sale: register it again with a new sequence number. `register()` with the same data returns the withdrawn sale.
- Sale factory states `unsent()` and `withdrawn()`.
- README: looking up a sale by its identity, verifying the production connection with `eet:verify` before going live, and why `register()` after `changeEnvironment()` creates a binding production sale (#16).

### Changed

- A certificate is selected for signing only from the environment the message goes to (#14): a production sale (and `verifyConnection()` of a production taxpayer) is signed only by a production certificate (`hasProductionPolicy()`), a playground sale only by another certificate. This applies to the pinned certificate too. A production sale with only a playground certificate now ends with `CertificateUnavailable` and is retried, instead of being sent and rejected with code 4. Importing a certificate of the other environment is still allowed.

### Fixed

- `createTaxpayer()`, `createRegistrationUnit()`, `createCashRegister()` and `importCertificate()` called inside a host database transaction no longer leave it unusable after a duplicate (#17): the insert runs in a savepoint, so the host can catch `Duplicate*` and continue. A concurrency error during the certificate import no longer exposes the certificate or the encrypted private key in the exception message.

### Upgrade

- No migration is needed.
- Code that calls `Eet::resubmit()` must catch `NothingToResubmit`.
- Production taxpayers need a production certificate (`hasProductionPolicy()`). Without one, production sales stay `Unconfirmed` with `CertificateUnavailable` attempts until one is imported; `eet:status` lists them once they are overdue.

## [v2.1.0](https://github.com/gunner42/laravel-eet-module/compare/v2.0.0...v2.1.0) - 2026-12-03

### Changed

- An exception thrown by a host event listener no longer prevents scheduling the next `ResubmitSale` job (#10). After an attempt the package commits the result, dispatches the events, releases the sale lock, schedules the job and only then rethrows the first listener exception unchanged. The events after the failing one are skipped for that attempt; `SaleOverdue` and `SaleDeadlineApproaching` follow on the next check. If scheduling fails as well, the scheduling exception is thrown and the listener exception is reported.
- `register()` and `reverse()` dispatch `SalePreflightWarned` after the attempt, following the status event, so the sale is no longer `Pending` in the listener and a throwing listener can no longer stop the sale from being sent. Validation warnings and `CertificateEicMismatch` arrive in one event. With a taken sale lock the event is dispatched right away and the sale stays `Pending` (#10).
- `register()`, `reverse()` and `resubmit()` may throw a listener exception after the sale was stored and sent. Retry with the same data, which returns the stored sale, never with a new sequence number (#10).
- The `ResubmitSale` job reports a listener exception and ends successfully, so a worker does not retry it and no second job chain is started; it no longer appears in `failed_jobs`. Other exceptions are still thrown (#10).
- `eet:resubmit` and `eet:status` report a listener exception (and `eet:status` any exception of the overdue/deadline check), print `Sale {id} failed with an unexpected error; see the application log.`, continue with the other sales and exit with 1 (#10).

### Fixed

- Package models no longer throw a `TypeError` when the host application calls `Date::use(CarbonImmutable::class)`; model dates now go through the host's `Date` factory (#11).

## [v2.0.0](https://github.com/gunner42/laravel-eet-module/compare/v1.0.1...v2.0.0) - 2026-11-30

### Breaking

- `Eet::resubmit()` and `Actions\ResubmitSale::handle()` throw the new `SaleLocked` exception (`int $saleId`) when another attempt holds the sale lock, instead of returning the sale unchanged (#6). A returned unchanged sale now only means there was nothing to send. The resubmission job and `eet:resubmit` without `--sale` still skip a locked sale silently; `eet:resubmit --sale` lists it as skipped without affecting the exit code.

### Added

- `Sale::isLocked()` reports whether an attempt holds the sale lock right now, without taking it (#6).
- `Sale::isReopenable()` tells whether a rejected sale can be reopened without `force`, and `Sale::rejectingAttempt()` returns the attempt that rejected it (#7).
- `eet_sales.deadline_at` (`occurredAt` + 48 h) and `deadline_warned_at` columns, the `Sale::query()->overdue()` and `->deadlineWithin(int $hours)` scopes, and the `SaleDeadlineApproaching` event, fired once per sale when the new `overdue.warn_before_hours` config key (default `null` = off, 1–47) is set (#8).

### Changed

- Reopening a rejected sale and the `eet:status` note use `Sale::isReopenable()`; the note no longer marks a sale as reopenable based on the error code alone.

### Upgrade

- Re-publish the migrations (`php artisan vendor:publish --tag="laravel-eet-module-migrations"`) and run `php artisan migrate` together with deploying 2.0.0. The new migration adds the deadline columns and fills `deadline_at` for existing sales. Rolling it back drops `deadline_warned_at`, so an already sent warning can be sent again.
- Code that calls `Eet::resubmit()` must catch `SaleLocked`.

## [v1.0.1](https://github.com/gunner42/laravel-eet-module/compare/v1.0.0...v1.0.1) - 2026-11-17

### Changed

- The Composer package description and keywords describe the package (shown on Packagist).
- Vulnerabilities are reported through GitHub private vulnerability reporting (see `SECURITY.md`).

### Removed

- The README no longer contains the installation guide for the former private repository; install the package from Packagist with `composer require gunner42/laravel-eet-module`.

## [v1.0.0](https://github.com/gunner42/laravel-eet-module/commits/v1.0.0) - 2026-11-17

First release: the client side of EET 2.0 (interface v4) for Laravel 12 and 13: taxpayers, registration units, cash registers and cash register certificates, signed data messages sent to the EET service, verified confirmations (POK), automatic resubmission, reversals and a test double.

### Added

- Automated renewal of the cash register certificate via the CA EET API (JWT RS256): `Eet::renewCertificate()`, `Actions\RenewCertificate` and the `eet:certificate:renew {--taxpayer=*} {--certificate=*} {--dry-run}` command (schedule it daily in the host application). Only production certificates in the renewal window are renewed; the successor is verified against the stored certificate chain and the cash registers are switched to it in the same transaction.
- New `eet_certificate_renewals` table, `CertificateRenewal` model, `RenewalStatus` / `RenewalProblem` enums, `CertificateNotRenewable` exception and `CertificateRenewed` / `CertificateRenewalFailed` events.
- New `renewal.*` config keys (endpoint, allowed hosts, `days_before_expiry` 21, `max_wait_seconds` 120, `timeout_ms` 10000).
- `eet:status` reports certificates in the renewal window without a successor and failed renewals.

### Changed

- Importing a PKCS#12 file without a private key now reports `MissingPrivateKey` instead of `Unreadable`.
- A failed database write of a certificate (import or renewal) throws a `QueryException` without query bindings, so the message no longer contains the certificate PEM or the encrypted private key.
