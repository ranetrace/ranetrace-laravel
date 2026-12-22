<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Services;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Query\Builder;
use Ranetrace\Laravel\Support\BatchConfig;

/**
 * Deletes the expired rows Ranetrace left in a `database` cache store.
 *
 * Laravel deletes an expired row of that store only when its key is read again.
 * Ranetrace writes keys nobody reads twice, such as one per page view for the
 * analytics beacon, so without this its rows stay in the application's table
 * for good. Every other store expires its own keys.
 */
class ExpiredCacheRows
{
    /**
     * The cache key a run claims before it deletes, and for how long.
     */
    public const string CLAIM_KEY = 'ranetrace:expired_cache_rows:deleted';

    public const int CLAIM_SECONDS = 600;

    /**
     * What every key this deletes starts with, after the store's own prefix.
     */
    public const string KEY_PREFIX = 'ranetrace:';

    protected const int ROWS_PER_BATCH = 1000;

    protected const int BATCHES_PER_RUN = 10;

    /**
     * Delete at most one run's worth of rows, unless another run did so within
     * the claim. May throw what the store throws.
     *
     * @return int How many rows were deleted.
     */
    public function delete(): int
    {
        $repository = BatchConfig::cacheStore();
        $store = $repository->getStore();
        $table = config('cache.stores.'.BatchConfig::cacheStoreName().'.table');

        if (! $store instanceof DatabaseStore || ! is_string($table) || $table === '') {
            return 0;
        }

        if (! $repository->add(self::CLAIM_KEY, now()->getTimestamp(), self::CLAIM_SECONDS)) {
            return 0;
        }

        $expired = $store->getConnection()->table($table)->where('expiration', '<=', now()->getTimestamp());
        $deleted = 0;
        $lastKey = '';

        for ($batch = 0; $batch < self::BATCHES_PER_RUN; $batch++) {
            $keys = $this->nextKeys($expired, $store->getPrefix().self::KEY_PREFIX, $lastKey);

            if ($keys === []) {
                break;
            }

            // By key, so no lock is taken on the rows between them, such as a
            // buffer. The expiry is asked again, for a key written meanwhile.
            $deleted += $expired->clone()->whereIn('key', $keys)->delete();
            $lastKey = end($keys);
        }

        return $deleted;
    }

    /**
     * The next keys that start with the prefix, in order. The database compares
     * them without regard to case in most collations, so each is compared again.
     *
     * @return list<string>
     */
    protected function nextKeys(Builder $expired, string $prefix, string $lastKey): array
    {
        $column = $expired->getGrammar()->wrap('key');
        $pattern = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $expired->clone()
            ->whereRaw("{$column} like ? escape '!'", [$pattern])
            ->where('key', '>', $lastKey)
            ->orderBy('key')
            ->limit(self::ROWS_PER_BATCH)
            ->pluck('key')
            ->filter(fn (string $key): bool => str_starts_with($key, $prefix))
            ->values()
            ->all();
    }
}
