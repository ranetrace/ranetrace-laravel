<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Analytics;

use InvalidArgumentException;
use Ranetrace\Laravel\Support\BatchConfig;
use Ranetrace\Laravel\Support\HourlyWarning;
use Ranetrace\Laravel\Support\InternalLogger;
use Throwable;

/**
 * The list of data center address ranges that the page-visit middleware does
 * not count visits from: matching an address against it, keeping this
 * machine's copy of it current, and storing a list downloaded from Ranetrace.
 *
 * The list has about ten thousand ranges and is read inside page views, so a
 * lookup never loads it. Each machine keeps a binary file that a lookup
 * searches in place: a fixed header, then the IPv4 ranges (8 bytes each),
 * then the IPv6 ranges (32 bytes each), every range a start and an end
 * address as `inet_pton()` writes them, sorted by start and merged where
 * ranges overlap or touch. Because those bytes are big-endian, comparing two
 * of them as byte strings orders them as addresses, so a lookup is a binary
 * search that reads about fifteen records with `fseek()` and `fread()`. The
 * snapshot bundled with the package is a file in the same format.
 *
 * The package's cache store carries the list between machines: the worker that
 * downloads it stores it there, base64-encoded because some stores (the
 * database store on MySQL) do not keep raw bytes in a text column intact, with
 * its version under a second, small key. A machine whose file is more than
 * SYNC_SECONDS old reads only that version, and reads the list itself only
 * when the version is not the one its file holds. So once per SYNC_SECONDS one
 * page view reads a few bytes from the cache, and every other page view reads
 * none.
 *
 * Reading never throws and answers "not listed" when in doubt: a visit lost to
 * a broken list is worse than a bot counted. Binary strings are measured and
 * cut with `mb_strlen()` and `mb_substr()` in the `8bit` encoding rather than
 * `strlen()` and `substr()`, which the repository's Pint `mb_str_functions`
 * rule would rewrite to count characters, and compared with `strcmp()`.
 *
 * @phpstan-type StoredList array{version: string, fetched_at: int, ipv4: string, ipv6: string}
 * @phpstan-type FileHeader array{version: string, fetched_at: int, ipv4_ranges: int, ipv6_ranges: int}
 */
final class DataCenterRanges
{
    /**
     * The cache key of the downloaded list, in `BatchConfig::cacheStore()`, so
     * the worker that downloads it and the web servers that copy it share it.
     */
    public const string CACHE_KEY = 'ranetrace:data_center_ranges';

    /**
     * The cache key holding the downloaded list's version alone, which is all
     * a machine reads to learn whether its copy is current.
     */
    public const string VERSION_KEY = 'ranetrace:data_center_ranges:version';

    /**
     * How long a downloaded list is kept in the cache store. Every refresh,
     * also one answered with "not modified", writes it again, so this only
     * clears out the list of an application that stopped refreshing.
     */
    public const int CACHE_SECONDS = 30 * 24 * 60 * 60;

    /**
     * How old this machine's file may be before the next lookup asks the
     * cache store for a newer version. The file's modification time is the
     * moment of the last check.
     */
    public const int SYNC_SECONDS = 600;

    /**
     * This machine's copy, under `storage_path()`.
     */
    public const string LOCAL_FILE = 'framework/cache/ranetrace-data-center-ranges.bin';

    /**
     * The API path the list is downloaded from.
     */
    public const string PATH = '/data-center-ranges';

    /**
     * The `{Feature}` segment of the User-Agent of the download.
     */
    public const string USER_AGENT_FEATURE = 'DataCenterRanges';

    /**
     * Seconds the download may take. The list is a few hundred kilobytes of
     * JSON, more than any batch answer.
     */
    public const int TIMEOUT_SECONDS = 30;

    /**
     * `describe()`: this machine's copy holds a downloaded list.
     */
    public const string SOURCE_DOWNLOADED = 'downloaded';

    /**
     * `describe()`: this machine's copy holds the bundled snapshot.
     */
    public const string SOURCE_BUNDLED_COPY = 'bundled_copy';

    /**
     * `describe()`: the bundled snapshot is read from the package, because
     * this machine has no usable copy.
     */
    public const string SOURCE_BUNDLED = 'bundled';

    /**
     * `describe()`: there is no list to search.
     */
    public const string SOURCE_NONE = 'none';

    /**
     * Bytes per packed range: a start and an end address.
     */
    public const int IPV4_RECORD_BYTES = 8;

    public const int IPV6_RECORD_BYTES = 32;

    /**
     * The most ranges a downloaded list may hold, IPv4 and IPv6 together.
     */
    private const int MAX_ENTRIES = 200_000;

    /**
     * The broadest prefix a downloaded list may name per family. No cloud
     * network is that large, and a broader entry is how one mistake in the
     * list would stop counting a large share of real visitors.
     */
    private const int BROADEST_IPV4_PREFIX = 8;

    private const int BROADEST_IPV6_PREFIX = 16;

    /**
     * Held for an hour after the warning that this machine cannot keep a
     * copy.
     */
    private const string UNWRITABLE_WARNING_CLAIM_KEY = 'ranetrace:data_center_ranges:unwritable_warned';

    private const string VERSION_PATTERN = '/^[a-f0-9]{8,64}$/D';

    /**
     * The first eight bytes of a list file: a name, and the format number in
     * the last byte.
     */
    private const string FILE_MAGIC = "RNTRDCR\x01";

    /**
     * The magic, the version NUL-padded to 64 bytes, `fetched_at` as an
     * unsigned 64-bit integer and the two range counts as unsigned 32-bit
     * integers, all big-endian: the format `unpack()` reads it with, and the
     * one `pack()` writes it with.
     */
    private const string HEADER_FORMAT = 'a8magic/Z64version/Jfetched_at/Nipv4_ranges/Nipv6_ranges';

    private const string HEADER_PACK_FORMAT = 'a8a64JNN';

    private const int HEADER_BYTES = 88;

    /**
     * The first twelve bytes of an IPv4-mapped IPv6 address (`::ffff:a.b.c.d`).
     */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * Whether the address is inside a listed range. False for anything that
     * is not a plain IPv4 or IPv6 address, and for any failure to read the
     * list, so the visit is counted.
     */
    public static function contains(?string $ip): bool
    {
        try {
            $address = self::addressBytes($ip);

            if ($address === null) {
                return false;
            }

            foreach (self::filesToSearch() as $path) {
                $answer = self::searchFile($path, $address);

                if ($answer !== null) {
                    return $answer;
                }
            }

            return false;
        } catch (Throwable $e) {
            InternalLogger::warning('Data center range lookup failed, so the visit is counted', [
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Validate a list in the shape the API serves and make it the one every
     * machine copies.
     *
     * A list that fails any check replaces nothing: it is logged and the list
     * in place stays.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function store(array $payload): bool
    {
        try {
            $packed = self::pack($payload);
        } catch (InvalidArgumentException $e) {
            InternalLogger::warning('A downloaded data center range list was refused, so the current list stays in place', [
                'reason' => $e->getMessage(),
            ]);

            return false;
        }

        return self::write([...$packed, 'fetched_at' => now()->getTimestamp()]);
    }

    /**
     * Keep the downloaded list for another full lifetime, for an answer that
     * says it is still current. False, and logged, when there is no downloaded
     * list to keep or it cannot be written again.
     */
    public static function renew(): bool
    {
        $stored = self::readStored();

        if ($stored === null) {
            InternalLogger::warning('The API said the data center range list is current, but there is no downloaded list to keep');

            return false;
        }

        return self::write([...$stored, 'fetched_at' => now()->getTimestamp()]);
    }

    /**
     * The version of the downloaded list in the cache store, or null when
     * there is none to name (no download yet, the list itself gone, or a store
     * that cannot be read). The list is read rather than the version key, so
     * a version is never named for a list that is no longer there.
     */
    public static function downloadedVersion(): ?string
    {
        return self::readStored()['version'] ?? null;
    }

    /**
     * For diagnostics: the list in this machine's copy as it is now, or the
     * bundled snapshot when there is no usable copy, and the downloaded list
     * in the cache store.
     *
     * It reads and writes nothing. The diagnostic command runs as whoever
     * types it, and a copy that user created or replaced is a file the web
     * server's user may not be able to write. So the copy is not checked for
     * a newer version here, and `downloaded` can name a version the next
     * lookup has yet to copy.
     *
     * `age_seconds` counts from when the list was downloaded, or for the
     * bundled snapshot from when it was made. The API confirming that a list
     * is still current moves `confirmed_seconds_ago` only.
     *
     * @return array{source: self::SOURCE_*, version: string|null, ipv4_ranges: int, ipv6_ranges: int, age_seconds: int|null, downloaded: array{version: string, confirmed_seconds_ago: int}|null}
     */
    public static function describe(): array
    {
        $downloaded = null;

        try {
            $now = now()->getTimestamp();
            $stored = self::readStored();

            if ($stored !== null) {
                $downloaded = ['version' => $stored['version'], 'confirmed_seconds_ago' => max(0, $now - $stored['fetched_at'])];
            }

            $bundled = self::readHeaderOf(self::bundledPath());
            $copy = self::readHeaderOf(self::localPath());
            $header = $copy ?? $bundled;

            if ($header !== null) {
                return [
                    'source' => match (true) {
                        $copy === null => self::SOURCE_BUNDLED,
                        $copy['version'] === ($bundled['version'] ?? null) => self::SOURCE_BUNDLED_COPY,
                        default => self::SOURCE_DOWNLOADED,
                    },
                    'version' => $header['version'],
                    'ipv4_ranges' => $header['ipv4_ranges'],
                    'ipv6_ranges' => $header['ipv6_ranges'],
                    'age_seconds' => max(0, $now - $header['fetched_at']),
                    'downloaded' => $downloaded,
                ];
            }
        } catch (Throwable $e) {
            InternalLogger::warning('The data center range list could not be described', ['exception' => $e->getMessage()]);
        }

        return ['source' => self::SOURCE_NONE, 'version' => null, 'ipv4_ranges' => 0, 'ipv6_ranges' => 0, 'age_seconds' => null, 'downloaded' => $downloaded];
    }

    /**
     * Validate a list in the shape the API serves and pack each family into
     * its binary records, without touching the cache or a file.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array{version: string, ipv4: string, ipv6: string}
     *
     * @throws InvalidArgumentException With the reason, when the list is refused.
     */
    public static function pack(array $payload): array
    {
        $version = $payload['version'] ?? null;

        if (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException('The version is missing or is not 8 to 64 lower-case hex characters.');
        }

        foreach (['ipv4', 'ipv6'] as $family) {
            if (! isset($payload[$family]) || ! is_array($payload[$family]) || ! array_is_list($payload[$family])) {
                throw new InvalidArgumentException("The {$family} ranges are missing or are not a list.");
            }
        }

        $total = count($payload['ipv4']) + count($payload['ipv6']);

        if ($total > self::MAX_ENTRIES) {
            throw new InvalidArgumentException("The list holds {$total} ranges, more than the ".self::MAX_ENTRIES.' allowed.');
        }

        if ($payload['ipv4'] === []) {
            throw new InvalidArgumentException('The list holds no IPv4 ranges.');
        }

        return [
            'version' => $version,
            'ipv4' => self::packFamily($payload['ipv4'], 'ipv4'),
            'ipv6' => self::packFamily($payload['ipv6'], 'ipv6'),
        ];
    }

    /**
     * The contents of a list file, the format of this machine's copy and of
     * the bundled snapshot, from the packed families `pack()` returns.
     */
    public static function fileContents(string $version, int $fetchedAt, string $ipv4, string $ipv6): string
    {
        return pack(
            self::HEADER_PACK_FORMAT,
            self::FILE_MAGIC,
            $version,
            $fetchedAt,
            intdiv(mb_strlen($ipv4, '8bit'), self::IPV4_RECORD_BYTES),
            intdiv(mb_strlen($ipv6, '8bit'), self::IPV6_RECORD_BYTES),
        ).$ipv4.$ipv6;
    }

    /**
     * The snapshot that ships with the package.
     */
    public static function bundledPath(): string
    {
        return dirname(__DIR__, 2).'/resources/data-center-ranges.bin';
    }

    /**
     * The files to search, in order: this machine's copy, checked for a newer
     * version first when that is due, then the bundled snapshot. When no copy
     * can be kept here, the bundled snapshot alone.
     *
     * @return list<string>
     */
    private static function filesToSearch(): array
    {
        return self::syncIfDue()
            ? [self::localPath(), self::bundledPath()]
            : [self::bundledPath()];
    }

    /**
     * Bring this machine's copy up to date when it is missing or more than
     * SYNC_SECONDS old. The file is touched first, so the requests that
     * arrive while one of them checks see a recent file and search it as it
     * is (an empty file just created falls through to the bundled snapshot).
     * False when no copy can be kept here.
     */
    private static function syncIfDue(): bool
    {
        $path = self::localPath();
        $modifiedAt = @filemtime($path);

        if ($modifiedAt !== false && abs(time() - $modifiedAt) < self::SYNC_SECONDS) {
            return true;
        }

        if (! self::markChecked($path) && ! self::takeOver($path)) {
            self::warnUnwritable($path);

            return false;
        }

        self::sync($path);

        return true;
    }

    /**
     * Replace this machine's copy with the newest list in reach: the
     * downloaded list in the cache store when its version is not the copy's,
     * or the bundled snapshot when it was made after the copy's list was
     * fetched (a package update that ships a newer snapshot). A copy that is
     * missing or unusable is replaced by whichever of the two there is.
     */
    private static function sync(string $path): void
    {
        $current = self::readHeaderOf($path);
        $newest = $current;
        $contents = null;

        $cachedVersion = self::readCachedVersion();

        if ($cachedVersion !== null && $cachedVersion !== ($current['version'] ?? null)) {
            $downloaded = self::readStored();

            if ($downloaded !== null && ($newest === null || $downloaded['fetched_at'] >= $newest['fetched_at'])) {
                $newest = ['version' => $downloaded['version'], 'fetched_at' => $downloaded['fetched_at']];
                $contents = self::fileContents($downloaded['version'], $downloaded['fetched_at'], $downloaded['ipv4'], $downloaded['ipv6']);
            }
        }

        $bundled = self::readHeaderOf(self::bundledPath());

        if ($bundled !== null
            && $bundled['version'] !== ($newest['version'] ?? null)
            && ($newest === null || $bundled['fetched_at'] > $newest['fetched_at'])) {
            $contents = @file_get_contents(self::bundledPath());
        }

        if (is_string($contents)) {
            self::replaceFile($path, $contents);
        }
    }

    /**
     * Write the new copy beside the file and rename it over the file, so a
     * lookup in another process opens either the old file or the new one,
     * never one half written.
     */
    private static function replaceFile(string $path, string $contents): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (@file_put_contents($temporary, $contents) !== mb_strlen($contents, '8bit') || ! @rename($temporary, $path)) {
            @unlink($temporary);

            InternalLogger::warning('This machine\'s copy of the data center range list could not be replaced', [
                'path' => $path,
            ]);
        }
    }

    /**
     * Create the directory and the file when they are missing, and move the
     * file's modification time to now, the moment of this check.
     */
    private static function markChecked(string $path): bool
    {
        $directory = dirname($path);

        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        return @touch($path);
    }

    /**
     * Make the copy this process's own when it cannot be touched but its
     * directory can be written: a file another user of this machine created.
     * Renaming a new file over it needs the directory only. The new file
     * starts empty, like one just created, and `sync()` fills it: what is at
     * the path is never read, since it may be a link to a file that is not a
     * list.
     */
    private static function takeOver(string $path): bool
    {
        if (! is_writable(dirname($path))) {
            return false;
        }

        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (@touch($temporary) && @rename($temporary, $path)) {
            return true;
        }

        @unlink($temporary);

        return false;
    }

    /**
     * Warn at most once an hour that no copy can be kept on this machine,
     * which means the bundled snapshot is searched and downloaded lists never
     * reach it.
     */
    private static function warnUnwritable(string $path): void
    {
        HourlyWarning::write(
            self::UNWRITABLE_WARNING_CLAIM_KEY,
            'The data center range list cannot be kept on this machine because its file cannot be written, so the bundled snapshot is used',
            ['path' => $path],
        );
    }

    /**
     * Binary search for the last range starting at or before the address, then
     * whether the address is at or before that range's end. The ranges are
     * merged, so no earlier range can hold an address this one does not. Null
     * when the file is missing or unusable.
     */
    private static function searchFile(string $path, string $address): ?bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $header = self::readHeader($handle);

            if ($header === null) {
                return null;
            }

            $addressBytes = mb_strlen($address, '8bit');
            $recordBytes = 2 * $addressBytes;
            [$offset, $count] = $addressBytes === 4
                ? [self::HEADER_BYTES, $header['ipv4_ranges']]
                : [self::HEADER_BYTES + $header['ipv4_ranges'] * self::IPV4_RECORD_BYTES, $header['ipv6_ranges']];
            $low = 0;
            $high = $count - 1;
            $candidate = -1;

            while ($low <= $high) {
                $middle = ($low + $high) >> 1;
                $start = self::readAt($handle, $offset + $middle * $recordBytes, $addressBytes);

                if ($start === null) {
                    return null;
                }

                if (strcmp($start, $address) <= 0) {
                    $candidate = $middle;
                    $low = $middle + 1;
                } else {
                    $high = $middle - 1;
                }
            }

            if ($candidate < 0) {
                return false;
            }

            $end = self::readAt($handle, $offset + $candidate * $recordBytes + $addressBytes, $addressBytes);

            return $end === null ? null : strcmp($address, $end) <= 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    private static function readAt($handle, int $offset, int $length): ?string
    {
        if (fseek($handle, $offset) !== 0) {
            return null;
        }

        $bytes = fread($handle, $length);

        return is_string($bytes) && mb_strlen($bytes, '8bit') === $length ? $bytes : null;
    }

    /**
     * @return FileHeader|null
     */
    private static function readHeaderOf(string $path): ?array
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            return self::readHeader($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The header of an open list file, or null when the file is not one
     * whole: a wrong magic or format number, a malformed version, no IPv4
     * ranges, or a length that is not exactly the header plus the ranges it
     * counts.
     *
     * @param  resource  $handle
     * @return FileHeader|null
     */
    private static function readHeader($handle): ?array
    {
        $bytes = fread($handle, self::HEADER_BYTES);
        $stat = fstat($handle);

        if (! is_string($bytes) || mb_strlen($bytes, '8bit') !== self::HEADER_BYTES || $stat === false) {
            return null;
        }

        $header = unpack(self::HEADER_FORMAT, $bytes);

        if ($header === false
            || $header['magic'] !== self::FILE_MAGIC
            || preg_match(self::VERSION_PATTERN, $header['version']) !== 1
            || $header['ipv4_ranges'] < 1
            || $stat['size'] !== self::HEADER_BYTES + $header['ipv4_ranges'] * self::IPV4_RECORD_BYTES + $header['ipv6_ranges'] * self::IPV6_RECORD_BYTES) {
            return null;
        }

        return [
            'version' => $header['version'],
            'fetched_at' => $header['fetched_at'],
            'ipv4_ranges' => $header['ipv4_ranges'],
            'ipv6_ranges' => $header['ipv6_ranges'],
        ];
    }

    private static function localPath(): string
    {
        return storage_path(self::LOCAL_FILE);
    }

    /**
     * The downloaded list in the cache store, with its families decoded to
     * binary, when it has the right shape.
     *
     * @return StoredList|null
     */
    private static function readStored(): ?array
    {
        return self::decode(self::readCacheEntry(self::CACHE_KEY));
    }

    /**
     * The raw value under the key, or null when the store cannot be read. A
     * broken store is logged and treated as a miss.
     */
    private static function readCacheEntry(string $key): mixed
    {
        try {
            return BatchConfig::cacheStore()->get($key);
        } catch (Throwable $e) {
            InternalLogger::warning('A data center range cache entry could not be read from the cache store', [
                'key' => $key,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private static function readCachedVersion(): ?string
    {
        $version = self::readCacheEntry(self::VERSION_KEY);

        return is_string($version) && preg_match(self::VERSION_PATTERN, $version) === 1 ? $version : null;
    }

    /**
     * A cached list with its families decoded to binary, or null when it is
     * not exactly what `write()` stores. An entry of another shape, such as
     * one an older or newer package version wrote, or a value cut short inside
     * a range, is a miss rather than a partial list.
     *
     * @return StoredList|null
     */
    private static function decode(mixed $value): ?array
    {
        if (! is_array($value)
            || ! is_string($value['version'] ?? null)
            || preg_match(self::VERSION_PATTERN, $value['version']) !== 1
            || ! is_int($value['fetched_at'] ?? null)
            || ! is_string($value['ipv4'] ?? null)
            || ! is_string($value['ipv6'] ?? null)) {
            return null;
        }

        $ipv4 = base64_decode($value['ipv4'], true);
        $ipv6 = base64_decode($value['ipv6'], true);

        if ($ipv4 === false || $ipv6 === false || $ipv4 === ''
            || mb_strlen($ipv4, '8bit') % self::IPV4_RECORD_BYTES !== 0
            || mb_strlen($ipv6, '8bit') % self::IPV6_RECORD_BYTES !== 0) {
            return null;
        }

        return [
            'version' => $value['version'],
            'fetched_at' => $value['fetched_at'],
            'ipv4' => $ipv4,
            'ipv6' => $ipv6,
        ];
    }

    /**
     * Store the list, its families base64-encoded, then its version: a machine
     * that sees the new version finds the list it names. A store can refuse a
     * write without throwing (Memcached for an item over its size limit), and
     * that is logged like a store that throws.
     *
     * @param  StoredList  $list
     */
    private static function write(array $list): bool
    {
        try {
            $store = BatchConfig::cacheStore();
            $cached = [
                'version' => $list['version'],
                'fetched_at' => $list['fetched_at'],
                'ipv4' => base64_encode($list['ipv4']),
                'ipv6' => base64_encode($list['ipv6']),
            ];

            if ($store->put(self::CACHE_KEY, $cached, self::CACHE_SECONDS)
                && $store->put(self::VERSION_KEY, $list['version'], self::CACHE_SECONDS)) {
                return true;
            }

            $context = ['reason' => 'The cache store refused the write'];
        } catch (Throwable $e) {
            $context = ['exception' => $e->getMessage()];
        }

        InternalLogger::error('The data center range list could not be written to the cache store', $context);

        return false;
    }

    /**
     * The address as `inet_pton()` bytes, 4 for IPv4 and 16 for IPv6, with an
     * IPv4-mapped IPv6 address turned into its IPv4 bytes, or null for
     * anything else. `filter_var()` comes first because `inet_pton()` accepts
     * an IPv6 address with a zone id (`fe80::1%eth0`) and drops the zone.
     */
    private static function addressBytes(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $bytes = inet_pton($ip);

        if ($bytes === false) {
            return null;
        }

        if (mb_strlen($bytes, '8bit') === 16 && str_starts_with($bytes, self::IPV4_MAPPED_PREFIX)) {
            return mb_substr($bytes, 12, 4, '8bit');
        }

        return $bytes;
    }

    /**
     * One family's ranges, validated, merged and packed.
     *
     * @param  list<mixed>  $entries
     *
     * @throws InvalidArgumentException
     */
    private static function packFamily(array $entries, string $family): string
    {
        $ranges = [];

        foreach ($entries as $entry) {
            $ranges[] = self::parseRange($entry, $family);
        }

        usort($ranges, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        $merged = [];

        foreach ($ranges as [$start, $end]) {
            $last = array_key_last($merged);

            if ($last !== null) {
                $afterLast = self::nextAddress($merged[$last][1]);

                if ($afterLast === null || strcmp($start, $afterLast) <= 0) {
                    if (strcmp($end, $merged[$last][1]) > 0) {
                        $merged[$last][1] = $end;
                    }

                    continue;
                }
            }

            $merged[] = [$start, $end];
        }

        return implode('', array_map(static fn (array $range): string => $range[0].$range[1], $merged));
    }

    /**
     * The first and last address of one CIDR entry, as bytes. Host bits in
     * the address are ignored, so `10.0.0.7/8` is `10.0.0.0/8`.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException
     */
    private static function parseRange(mixed $entry, string $family): array
    {
        $isIpv4 = $family === 'ipv4';

        if (! is_string($entry) || preg_match('/^([0-9A-Fa-f:.]+)\/(\d{1,3})$/D', $entry, $matches) !== 1
            || filter_var($matches[1], FILTER_VALIDATE_IP, $isIpv4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6) === false) {
            throw new InvalidArgumentException("An {$family} entry is not a CIDR range of that family: ".self::describeEntry($entry));
        }

        $prefix = (int) $matches[2];
        $addressBytes = $isIpv4 ? 4 : 16;
        $broadest = $isIpv4 ? self::BROADEST_IPV4_PREFIX : self::BROADEST_IPV6_PREFIX;

        if ($prefix > $addressBytes * 8) {
            throw new InvalidArgumentException("An {$family} entry has a prefix longer than the address: {$entry}");
        }

        if ($prefix < $broadest) {
            throw new InvalidArgumentException("An {$family} entry is broader than /{$broadest}: {$entry}");
        }

        $address = (string) inet_pton($matches[1]);
        $start = '';
        $end = '';

        for ($index = 0; $index < $addressBytes; $index++) {
            $maskBits = max(0, min(8, $prefix - $index * 8));
            $mask = (0xFF << (8 - $maskBits)) & 0xFF;
            $byte = ord($address[$index]) & $mask;

            $start .= chr($byte);
            $end .= chr($byte | (~$mask & 0xFF));
        }

        return [$start, $end];
    }

    /**
     * The address right after this one, or null after the last address of the
     * family.
     */
    private static function nextAddress(string $address): ?string
    {
        for ($index = mb_strlen($address, '8bit') - 1; $index >= 0; $index--) {
            if ($address[$index] !== "\xff") {
                $address[$index] = chr(ord($address[$index]) + 1);

                return $address;
            }

            $address[$index] = "\0";
        }

        return null;
    }

    /**
     * An entry as a log line can carry it: a string cut to a readable length,
     * anything else by its type.
     */
    private static function describeEntry(mixed $entry): string
    {
        return is_string($entry) ? (string) json_encode(mb_substr($entry, 0, 64, 'UTF-8')) : get_debug_type($entry);
    }
}
