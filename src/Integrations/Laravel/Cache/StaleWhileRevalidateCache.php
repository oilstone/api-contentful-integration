<?php

namespace Oilstone\ApiContentfulIntegration\Integrations\Laravel\Cache;

use Carbon\Carbon;
use DateInterval;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Psr\SimpleCache\CacheInterface;

/**
 * Keeps serving an expired value while a single request refreshes it.
 *
 * Without this, every request that finds a query expired calls the Contentful API at the same
 * moment. Each value is stored with the time it goes stale and kept for a further grace period.
 * Once stale, the first request to take the refresh lock is told the value is missing, so the
 * Contentful SDK fetches and saves a fresh copy; every other request is given the stale copy until
 * the fresh one is saved, the lock expires or the grace period ends.
 *
 * Values written before this was in place, or without a TTL, are stored and returned unchanged.
 */
class StaleWhileRevalidateCache implements CacheInterface
{
    protected const MARKER = '__contentful_swr';

    /**
     * @var array<string, Lock>
     */
    protected array $refreshing = [];

    public function __construct(
        protected Repository $store,
        protected int $graceSeconds,
        protected int $lockSeconds = 30,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->store->get($key);

        if ($entry === null) {
            return $default;
        }

        if (! is_array($entry) || ! array_key_exists(static::MARKER, $entry)) {
            return $entry;
        }

        if (isset($this->refreshing[$key])) {
            return $default;
        }

        if ($entry['stale_at'] > Carbon::now()->getTimestamp()) {
            return $entry['value'];
        }

        $lock = $this->lock($key);

        if ($lock === null || $lock->get()) {
            if ($lock !== null) {
                $this->refreshing[$key] = $lock;
            }

            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $seconds = $this->toSeconds($ttl);

        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $saved = $seconds === null || $this->graceSeconds <= 0
            ? $this->store->set($key, $value, $seconds)
            : $this->store->set($key, [
                static::MARKER => true,
                'value' => $value,
                'stale_at' => Carbon::now()->getTimestamp() + $seconds,
            ], $seconds + $this->graceSeconds);

        $this->release($key);

        return $saved;
    }

    public function delete(string $key): bool
    {
        $this->release($key);

        return $this->store->delete($key);
    }

    public function clear(): bool
    {
        foreach (array_keys($this->refreshing) as $key) {
            $this->release($key);
        }

        return $this->store->clear();
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /**
     * @param  iterable<string, mixed>  $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $saved = true;

        foreach ($values as $key => $value) {
            $saved = $this->set($key, $value, $ttl) && $saved;
        }

        return $saved;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $deleted = true;

        foreach ($keys as $key) {
            $deleted = $this->delete($key) && $deleted;
        }

        return $deleted;
    }

    public function has(string $key): bool
    {
        return $this->store->has($key);
    }

    protected function lock(string $key): ?Lock
    {
        $store = $this->store->getStore();

        return $store instanceof LockProvider
            ? $store->lock('contentful.swr.' . sha1($key), $this->lockSeconds)
            : null;
    }

    protected function release(string $key): void
    {
        if (isset($this->refreshing[$key])) {
            $this->refreshing[$key]->release();
            unset($this->refreshing[$key]);
        }
    }

    protected function toSeconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $now = Carbon::now();

            return $now->copy()->add($ttl)->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }
}
