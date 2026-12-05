<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Actions;

use Gunner42\LaravelEetModule\Data\ParsedCertificate;
use Gunner42\LaravelEetModule\Models\CashRegisterCertificate;
use Gunner42\LaravelEetModule\Models\Taxpayer;
use Gunner42\LaravelEetModule\Services\CertificateReader;
use Gunner42\LaravelEetModule\Services\QueryErrors;
use Gunner42\LaravelEetModule\Services\X509;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Imports a cash register certificate of a taxpayer (R9–R15, R70). The key
 * is encrypted by the Laravel encrypter before it reaches Eloquent, the
 * password is never stored, and exceptions raised during the import carry no
 * arguments in their trace (R15). The insert runs in its own savepoint, so a
 * concurrent import leaves a host transaction usable and the concurrently
 * stored record is returned (R13, R114).
 */
final class ImportCertificate
{
    public function __construct(private readonly CertificateReader $reader) {}

    public function handle(Taxpayer $taxpayer, #[SensitiveParameter] string $contents, #[SensitiveParameter] ?string $password = null): CashRegisterCertificate
    {
        $previous = ini_set('zend.exception_ignore_args', '1');

        try {
            return $this->import($taxpayer, $this->reader->read($contents, $password));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }

            X509::clearErrors();
        }
    }

    private function import(Taxpayer $taxpayer, ParsedCertificate $parsed): CashRegisterCertificate
    {
        $existing = $this->existing($taxpayer, $parsed->fingerprint);

        if ($existing !== null) {
            return $existing;
        }

        $certificate = CashRegisterCertificate::fromParsed($taxpayer, $parsed);

        try {
            DB::transaction(static fn (): bool => $certificate->save());
        } catch (UniqueConstraintViolationException $exception) {
            // a locking read sees the latest committed row also under REPEATABLE READ (R13, R114)
            return $this->existing($taxpayer, $parsed->fingerprint, true) ?? throw QueryErrors::withoutBindings($exception);
        } catch (QueryException $exception) {
            throw QueryErrors::withoutBindings($exception);
        } catch (DeadlockException $exception) {
            // thrown instead of a QueryException for a concurrency error inside the host transaction (R15)
            throw QueryErrors::deadlockWithoutBindings($exception);
        }

        return $certificate;
    }

    private function existing(Taxpayer $taxpayer, string $fingerprint, bool $locking = false): ?CashRegisterCertificate
    {
        $query = $taxpayer->certificates()->where('fingerprint_sha256', $fingerprint);

        return ($locking ? $query->sharedLock() : $query)->first();
    }
}
