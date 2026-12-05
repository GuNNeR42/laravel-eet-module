<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Services;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;

/**
 * A failed write of a certificate is rethrown without its bindings, which
 * hold the PEM and the encrypted private key (R15, R103, Q75).
 *
 * @internal
 */
final class QueryErrors
{
    public static function withoutBindings(QueryException $exception): QueryException
    {
        // the message is built from the previous exception, so the driver exception is kept as the
        // cause; the original QueryException would bring the bindings back through its message
        return new QueryException($exception->getConnectionName(), $exception->getSql(), [], $exception->getPrevious() ?? $exception);
    }

    /**
     * Keeps the class, so a retry of the host still works, but takes the
     * message and the previous chain from the QueryException without bindings.
     */
    public static function deadlockWithoutBindings(DeadlockException $exception): DeadlockException
    {
        $previous = $exception->getPrevious();
        $code = is_int($exception->getCode()) ? $exception->getCode() : 0;

        if (! $previous instanceof QueryException) {
            return new DeadlockException('A concurrency error occurred while storing the certificate.', $code);
        }

        $clean = self::withoutBindings($previous);

        return new DeadlockException($clean->getMessage(), $code, $clean);
    }
}
