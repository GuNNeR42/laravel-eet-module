<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Services;

use Carbon\CarbonImmutable;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Atomic cache locks in the configured lock_store (R43, R104).
 */
final class LockStore
{
    /**
     * The acquired lock, or null when another process holds it.
     */
    public function acquire(string $key, int $seconds): ?Lock
    {
        $lock = $this->store()->lock($key, $seconds);

        return $lock->get() ? $lock : null;
    }

    /**
     * Whether any process holds the lock now; never acquires, releases or
     * extends it (R107).
     */
    public function isHeld(string $key): bool
    {
        $lock = $this->store()->lock($key);

        // Laravel >= 13.40
        if (method_exists($lock, 'isLocked')) {
            return $lock->isLocked() === true;
        }

        if (! $lock instanceof CacheLock) {
            throw new LogicException('The lock store does not report the owner of a lock.');
        }

        // older DatabaseLock::getCurrentOwner() ignores the expiration of a row left by a dead holder
        if ($lock instanceof DatabaseLock) {
            return DB::connection($lock->getConnectionName())
                ->table((string) self::read($lock, 'table'))
                ->where('key', self::read($lock, 'name'))
                ->where('expiration', '>', CarbonImmutable::now()->getTimestamp())
                ->exists();
        }

        // older MemcachedLock reports a missing key as false
        $owner = (new ReflectionMethod($lock, 'getCurrentOwner'))->invoke($lock);

        return $owner !== null && $owner !== false;
    }

    /**
     * A protected property of a lock (Laravel 12 has no public accessor).
     */
    private static function read(CacheLock $lock, string $property): mixed
    {
        return (new ReflectionProperty($lock, $property))->getValue($lock);
    }

    private function store(): LockProvider
    {
        $storeName = config('laravel-eet-module.lock_store');
        $store = Cache::store(is_string($storeName) ? $storeName : null)->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('The lock store does not provide atomic locks.');
        }

        return $store;
    }
}
