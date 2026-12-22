<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * The tables Laravel's own migrations make for the `database` queue and the
 * `database` cache store, in SQLite databases in memory.
 */
final class DatabaseTables
{
    /**
     * Make $connection a database of its own, and the default one.
     */
    public static function useConnection(string $connection = 'app'): void
    {
        self::addConnection($connection);
        Config::set('database.default', $connection);
    }

    public static function addConnection(string $connection): void
    {
        Config::set("database.connections.{$connection}", ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    /**
     * Make `database` on $connection the default queue.
     */
    public static function useQueue(string $connection = 'app', bool $isAfterCommit = false): void
    {
        Schema::connection($connection)->create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Config::set('queue.default', 'database');
        Config::set('queue.connections.database', [
            'driver' => 'database',
            'connection' => $connection,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => $isAfterCommit,
        ]);
    }

    /**
     * Make a `database` store on $connection the one Ranetrace buffers in.
     */
    public static function useCacheStore(string $connection = 'app', string $prefix = 'app-cache-', bool $hasLocksTable = true): void
    {
        Schema::connection($connection)->create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        if ($hasLocksTable) {
            Schema::connection($connection)->create('cache_locks', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->string('owner');
                $table->bigInteger('expiration')->index();
            });
        }

        Config::set('cache.stores.ranetrace_database', [
            'driver' => 'database',
            'connection' => $connection,
            'table' => 'cache',
            'lock_connection' => $connection,
            'lock_table' => 'cache_locks',
            'prefix' => $prefix,
        ]);
        Config::set('ranetrace.batch.cache_driver', 'ranetrace_database');
    }
}
