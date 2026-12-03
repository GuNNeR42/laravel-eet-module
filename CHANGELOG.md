# Release Notes

## [Unreleased](https://github.com/gunner42/laravel-eet-module/compare/v2.0.0...main)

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
