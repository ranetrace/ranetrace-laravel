<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\Event;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Support\BatchConfig;

function storeTestRanges(): void
{
    expect(DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'], ['2001:db8:1::/48'])))->toBeTrue();
}

/**
 * Write this machine's copy as a list file holding $ipv4, with a fresh
 * modification time.
 *
 * @param  list<string>  $ipv4
 */
function writeLocalDataCenterCopy(array $ipv4, string $version, int $fetchedAt): void
{
    $packed = DataCenterRanges::pack(dataCenterRangeList($ipv4, [], $version));

    @mkdir(dirname(localDataCenterCopyPath()), 0755, true);
    file_put_contents(localDataCenterCopyPath(), DataCenterRanges::fileContents($version, $fetchedAt, $packed['ipv4'], $packed['ipv6']));
}

/**
 * The header and the length of a list file, read the way a test can check
 * that it is whole.
 *
 * @return array{version: string, whole: bool}
 */
function inspectListFile(string $contents): array
{
    if (mb_strlen($contents, '8bit') < 88) {
        return ['version' => '', 'whole' => false];
    }

    $header = unpack('a8magic/Z64version/Jfetched_at/Nipv4/Nipv6', $contents);

    return [
        'version' => $header['version'],
        'whole' => $header['magic'] === "RNTRDCR\x01" && mb_strlen($contents, '8bit') === 88 + $header['ipv4'] * 8 + $header['ipv6'] * 32,
    ];
}

test('the first and last address of a range are inside it and the addresses next to it are not', function (string $address, bool $isInside): void {
    storeTestRanges();

    expect(DataCenterRanges::contains($address))->toBe($isInside);
})->with([
    'the IPv4 address before the range' => ['203.0.112.255', false],
    'the first IPv4 address' => ['203.0.113.0', true],
    'an IPv4 address inside' => ['203.0.113.77', true],
    'the last IPv4 address' => ['203.0.113.255', true],
    'the IPv4 address after the range' => ['203.0.114.0', false],
    'the IPv6 address before the range' => ['2001:db8:0:ffff:ffff:ffff:ffff:ffff', false],
    'the first IPv6 address' => ['2001:db8:1::', true],
    'the last IPv6 address' => ['2001:db8:1:ffff:ffff:ffff:ffff:ffff', true],
    'the IPv6 address after the range' => ['2001:db8:2::', false],
    'an IPv4-mapped IPv6 address inside the IPv4 range' => ['::ffff:203.0.113.10', true],
    'an IPv4-mapped IPv6 address outside it' => ['::ffff:203.0.114.10', false],
    'the lowest IPv4 address, below every range' => ['0.0.0.0', false],
    'the lowest IPv6 address, below every range' => ['::', false],
]);

test('overlapping and adjacent ranges are merged into one, in any order', function (): void {
    DataCenterRanges::store(dataCenterRangeList(['10.0.1.0/24', '10.0.0.128/25', '10.0.0.0/24', '10.0.0.0/30']));

    expect(DataCenterRanges::contains('10.0.0.0'))->toBeTrue()
        ->and(DataCenterRanges::contains('10.0.1.255'))->toBeTrue()
        ->and(DataCenterRanges::contains('10.0.2.0'))->toBeFalse()
        ->and(DataCenterRanges::contains('9.255.255.255'))->toBeFalse()
        ->and(DataCenterRanges::describe()['ipv4_ranges'])->toBe(1);
});

test('ranges with a gap between them stay apart', function (): void {
    DataCenterRanges::store(dataCenterRangeList(['10.0.0.0/24', '10.0.1.128/25']));

    expect(DataCenterRanges::contains('10.0.1.0'))->toBeFalse()
        ->and(DataCenterRanges::contains('10.0.1.127'))->toBeFalse()
        ->and(DataCenterRanges::contains('10.0.1.128'))->toBeTrue()
        ->and(DataCenterRanges::describe()['ipv4_ranges'])->toBe(2);
});

test('host bits in a range are ignored', function (): void {
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.77/24']));

    expect(DataCenterRanges::contains('203.0.113.0'))->toBeTrue()
        ->and(DataCenterRanges::contains('203.0.113.255'))->toBeTrue();
});

test('a lookup in ten thousand ranges answers what a check of every range answers', function (): void {
    mt_srand(20261217);

    $starts = [];
    while (count($starts) < 10_000) {
        $starts[mt_rand(0, 0xFFFFFF) << 8] = true;
    }

    $cidrs = array_map(static fn (int $start): string => long2ip($start).'/24', array_keys($starts));
    DataCenterRanges::store(dataCenterRangeList($cidrs));

    $mismatches = [];

    for ($probe = 0; $probe < 5_000; $probe++) {
        // Half the probes are inside a listed /24, half anywhere, both with
        // first bytes above 0x7F as often as below.
        $address = $probe % 2 === 0
            ? array_keys($starts)[mt_rand(0, 9_999)] + mt_rand(0, 255)
            : mt_rand(0, 0xFFFFFFFF);

        $expected = isset($starts[$address & 0xFFFFFF00]);

        if (DataCenterRanges::contains(long2ip($address)) !== $expected) {
            $mismatches[] = long2ip($address);
        }
    }

    expect($mismatches)->toBe([]);
});

test('the bundled snapshot is a whole list file', function (): void {
    $snapshot = inspectListFile((string) file_get_contents(DataCenterRanges::bundledPath()));

    expect($snapshot['whole'])->toBeTrue()
        ->and($snapshot['version'])->toMatch('/^[a-f0-9]{8,64}$/');
});

test('with nothing downloaded the bundled snapshot is copied to this machine and answers', function (): void {
    expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
        ->and(DataCenterRanges::contains('1.1.1.1'))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED_COPY)
        ->and(DataCenterRanges::downloadedVersion())->toBeNull()
        ->and(inspectListFile((string) file_get_contents(localDataCenterCopyPath()))['whole'])->toBeTrue();
});

test('a downloaded list replaces the bundled snapshot rather than adding to it', function (): void {
    storeTestRanges();

    expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_DOWNLOADED);
});

test('a new version in the cache store is picked up once the copy is ten minutes old, and not before', function (): void {
    storeTestRanges();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue();

    DataCenterRanges::store(dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'));
    touch(localDataCenterCopyPath(), time() - DataCenterRanges::SYNC_SECONDS + 5);

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(DataCenterRanges::contains('198.51.100.10'))->toBeFalse();

    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
        ->and(DataCenterRanges::contains('198.51.100.10'))->toBeTrue()
        ->and(DataCenterRanges::describe()['version'])->toBe('fedcba9876543210');
});

test('a copy dated in the future is checked for a newer version at the next lookup', function (): void {
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');

    DataCenterRanges::store(dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'));
    touch(localDataCenterCopyPath(), time() + 3600);

    expect(DataCenterRanges::contains('198.51.100.10'))->toBeTrue()
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
        ->and(DataCenterRanges::describe()['version'])->toBe('fedcba9876543210');
});

test('a lookup on a fresh copy does not touch the cache store', function (): void {
    storeTestRanges();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue();

    useBatchCacheStoreThatThrows();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(DataCenterRanges::contains('2001:db8:1::5'))->toBeTrue()
        ->and(internalLogText())->not->toContain('cache backend unavailable');
});

test('a check on a copy that is due reads the version alone when the version is unchanged', function (): void {
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');

    $reads = [];
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$reads): void {
        $reads[] = $event->key;
    });

    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and($reads)->toBe([DataCenterRanges::VERSION_KEY]);
});

test('an unusable copy falls through to the bundled snapshot and is replaced at the next check', function (Closure $damage): void {
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');

    $damage(localDataCenterCopyPath());
    touch(localDataCenterCopyPath());

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
        ->and(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED);

    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(DataCenterRanges::describe())->toMatchArray(['source' => DataCenterRanges::SOURCE_DOWNLOADED, 'version' => '0123456789abcdef']);
})->with([
    'cut short inside a range' => [fn (string $path) => file_put_contents($path, mb_substr((string) file_get_contents($path), 0, -3, '8bit'))],
    'cut short inside the header' => [fn (string $path) => file_put_contents($path, mb_substr((string) file_get_contents($path), 0, 40, '8bit'))],
    'one byte too many' => [fn (string $path) => file_put_contents($path, "\0", FILE_APPEND)],
    'empty' => [fn (string $path) => file_put_contents($path, '')],
    'another format number' => [fn (string $path) => file_put_contents($path, "RNTRDCR\x02".mb_substr((string) file_get_contents($path), 8, null, '8bit'))],
    'text' => [fn (string $path) => file_put_contents($path, str_repeat('not a list ', 20))],
    'a version that is not hex' => [fn (string $path) => file_put_contents($path, substr_replace((string) file_get_contents($path), 'Z', 8, 1))],
    'no IPv4 ranges' => [fn (string $path) => file_put_contents($path, DataCenterRanges::fileContents('0123456789abcdef', time(), '', str_repeat("\x20", 32)))],
]);

test('a bundled snapshot made after the copy was fetched replaces it', function (): void {
    writeLocalDataCenterCopy(['198.51.100.0/24'], 'aaaaaaaaaaaaaaaa', 1_000_000);
    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
        ->and(DataCenterRanges::contains('198.51.100.10'))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED_COPY);
});

test('a copy fetched after the bundled snapshot was made is kept', function (): void {
    writeLocalDataCenterCopy(['198.51.100.0/24'], 'aaaaaaaaaaaaaaaa', time());
    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains('198.51.100.10'))->toBeTrue()
        ->and(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeFalse();
});

test('a downloaded list fetched before the copy was made does not replace it', function (): void {
    $this->travelTo('2020-01-01 00:00:00');
    storeTestRanges();
    $this->travelBack();

    writeLocalDataCenterCopy(['198.51.100.0/24'], 'aaaaaaaaaaaaaaaa', time());
    expireLocalDataCenterCopy();

    expect(DataCenterRanges::contains('198.51.100.10'))->toBeTrue()
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeFalse();
});

test('an old downloaded copy is kept after its cache entry expires', function (): void {
    $this->freezeTime();
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');

    $this->travel(DataCenterRanges::CACHE_SECONDS + 1)->seconds();
    expireLocalDataCenterCopy();

    expect(DataCenterRanges::downloadedVersion())->toBeNull()
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeTrue();
});

test('a machine that cannot write its copy answers from the bundled snapshot, throws nothing and warns once an hour', function (): void {
    $this->freezeTime();
    storeTestRanges();
    $directory = dirname(localDataCenterCopyPath());
    mkdir($directory, 0755, true);
    chmod($directory, 0555);

    try {
        expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
            ->and(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
            ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED)
            ->and(is_file(localDataCenterCopyPath()))->toBeFalse()
            ->and(mb_substr_count(internalLogText(), 'cannot be kept on this machine'))->toBe(1);

        $this->travel(3600)->seconds();
        DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS);

        expect(mb_substr_count(internalLogText(), 'cannot be kept on this machine'))->toBe(2);
    } finally {
        chmod($directory, 0755);
    }
});

test('a copy this machine cannot touch but can replace is taken over', function (): void {
    storeTestRanges();
    $path = localDataCenterCopyPath();
    mkdir(dirname($path), 0755, true);
    symlink(dirname($path).'/no-such-directory/copy.bin', $path);

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(is_link($path))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_DOWNLOADED)
        ->and(glob($path.'.*.tmp'))->toBe([])
        ->and(internalLogText())->not->toContain('cannot be kept on this machine');
});

test('a machine that cannot write its copy, with a cache store that cannot hold the warning claim, answers and writes no warning', function (): void {
    $directory = dirname(localDataCenterCopyPath());
    mkdir($directory, 0755, true);
    chmod($directory, 0555);
    useBatchCacheStoreThatThrows();

    try {
        expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
            ->and(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
            ->and(internalLogText())
            ->not->toContain('cannot be kept on this machine')
            ->not->toContain('Data center range lookup failed');
    } finally {
        chmod($directory, 0755);
    }
});

test('a copy that cannot be replaced is still searched, leaves no temporary file and is logged', function (): void {
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');
    DataCenterRanges::store(dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'));
    $directory = dirname(localDataCenterCopyPath());
    chmod($directory, 0555);

    try {
        expireLocalDataCenterCopy();

        expect(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
            ->and(DataCenterRanges::contains('198.51.100.10'))->toBeFalse()
            ->and(glob(localDataCenterCopyPath().'.*.tmp'))->toBe([])
            ->and(internalLogText())->toContain('This machine\'s copy of the data center range list could not be replaced');
    } finally {
        chmod($directory, 0755);
    }
});

test('a cache store that cannot be read leaves the bundled snapshot in use and throws nothing', function (): void {
    useBatchCacheStoreThatThrows();

    expect(DataCenterRanges::contains(TENCENT_CLOUD_ADDRESS))->toBeTrue()
        ->and(DataCenterRanges::contains('1.1.1.1'))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED_COPY)
        ->and(DataCenterRanges::downloadedVersion())->toBeNull()
        ->and(internalLogText())->toContain('A data center range cache entry could not be read from the cache store {"key":"ranetrace:data_center_ranges:version"');
});

test('a cache store that cannot be written refuses the list without throwing', function (): void {
    useBatchCacheStoreThatThrows();

    expect(DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'])))->toBeFalse()
        ->and(DataCenterRanges::renew())->toBeFalse()
        ->and(internalLogText())->toContain('The data center range list could not be written to the cache store');
});

test('a cached list of the wrong shape is a miss', function (mixed $cached): void {
    BatchConfig::cacheStore()->put(DataCenterRanges::CACHE_KEY, $cached, 60);
    BatchConfig::cacheStore()->put(DataCenterRanges::VERSION_KEY, '0123456789abcdef', 60);

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED_COPY)
        ->and(DataCenterRanges::downloadedVersion())->toBeNull();
})->with([
    'a string' => ['203.0.113.0/24'],
    'a list of CIDR strings' => [['203.0.113.0/24']],
    'the API payload itself' => [dataCenterRangeList(['203.0.113.0/24'])],
    'an entry without fetched_at' => [['version' => '0123456789abcdef', 'ipv4' => base64_encode(str_repeat("\xcb", 8)), 'ipv6' => '']],
    'a fetched_at that is not a number' => [['version' => '0123456789abcdef', 'fetched_at' => 'yesterday', 'ipv4' => base64_encode(str_repeat("\xcb", 8)), 'ipv6' => '']],
    'a version that is not hex' => [['version' => 'not-a-version', 'fetched_at' => 1, 'ipv4' => base64_encode(str_repeat("\xcb", 8)), 'ipv6' => '']],
    'raw bytes instead of base64' => [['version' => '0123456789abcdef', 'fetched_at' => 1, 'ipv4' => "\xcb\x00\x71\x00\xcb\x00\x71\xff", 'ipv6' => '']],
    'no IPv4 ranges' => [['version' => '0123456789abcdef', 'fetched_at' => 1, 'ipv4' => '', 'ipv6' => '']],
]);

test('a cached family cut short inside a range is a miss rather than a partial list', function (string $family, int $cut): void {
    DataCenterRanges::store(dataCenterRangeList(['192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24'], ['2001:db8:1::/48', '2001:db8:9::/48']));

    $cached = BatchConfig::cacheStore()->get(DataCenterRanges::CACHE_KEY);
    $cached[$family] = mb_substr($cached[$family], 0, mb_strlen($cached[$family]) - $cut);
    BatchConfig::cacheStore()->put(DataCenterRanges::CACHE_KEY, $cached, DataCenterRanges::CACHE_SECONDS);

    expect(DataCenterRanges::contains('203.0.113.10'))->toBeFalse()
        ->and(DataCenterRanges::describe()['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED_COPY)
        ->and(DataCenterRanges::downloadedVersion())->toBeNull();
})->with([
    'IPv4 by one character' => ['ipv4', 1],
    'IPv4 by four characters' => ['ipv4', 4],
    'IPv6 by four characters' => ['ipv6', 4],
    'IPv6 by sixteen characters' => ['ipv6', 16],
]);

test('a refused list leaves the current list in place and logs why', function (array $payload, string $reason): void {
    storeTestRanges();

    expect(DataCenterRanges::store($payload))->toBeFalse()
        ->and(DataCenterRanges::downloadedVersion())->toBe('0123456789abcdef')
        ->and(BatchConfig::cacheStore()->get(DataCenterRanges::VERSION_KEY))->toBe('0123456789abcdef')
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(DataCenterRanges::contains('2001:db8:1::5'))->toBeTrue()
        ->and(internalLogText())
        ->toContain('A downloaded data center range list was refused, so the current list stays in place')
        ->toContain($reason);
})->with([
    'no version' => [array_diff_key(dataCenterRangeList(['198.51.100.0/24']), ['version' => true]), 'The version is missing'],
    'a version in capitals' => [dataCenterRangeList(['198.51.100.0/24'], [], 'ABCDEF0123456789'), 'The version is missing'],
    'a version of seven characters' => [dataCenterRangeList(['198.51.100.0/24'], [], 'abcdef0'), 'The version is missing'],
    'a version with a newline after it' => [dataCenterRangeList(['198.51.100.0/24'], [], "abcdef0123456789\n"), 'The version is missing'],
    'no IPv4 key' => [array_diff_key(dataCenterRangeList(['198.51.100.0/24']), ['ipv4' => true]), 'The ipv4 ranges are missing'],
    'no IPv6 key' => [array_diff_key(dataCenterRangeList(['198.51.100.0/24']), ['ipv6' => true]), 'The ipv6 ranges are missing'],
    'IPv4 ranges keyed by name' => [dataCenterRangeList(['tencent' => '198.51.100.0/24']), 'The ipv4 ranges are missing or are not a list'],
    'IPv6 ranges as one string' => [[...dataCenterRangeList(['198.51.100.0/24']), 'ipv6' => '2001:db8::/32'], 'The ipv6 ranges are missing or are not a list'],
    'no IPv4 ranges' => [dataCenterRangeList([], ['2001:db8:9::/48']), 'The list holds no IPv4 ranges'],
    'a range that is not a string' => [dataCenterRangeList([3_405_803_776]), 'An ipv4 entry is not a CIDR range of that family: int'],
    'an address without a prefix' => [dataCenterRangeList(['198.51.100.0']), 'An ipv4 entry is not a CIDR range'],
    'text' => [dataCenterRangeList(['not-a-range']), 'An ipv4 entry is not a CIDR range'],
    'a range with whitespace around it' => [dataCenterRangeList([' 198.51.100.0/24']), 'An ipv4 entry is not a CIDR range'],
    'an IPv4 prefix over 32' => [dataCenterRangeList(['198.51.100.0/33']), 'An ipv4 entry has a prefix longer than the address'],
    'an IPv6 prefix over 128' => [dataCenterRangeList(['198.51.100.0/24'], ['2001:db8::/129']), 'An ipv6 entry has a prefix longer than the address'],
    'an IPv6 range among the IPv4 ranges' => [dataCenterRangeList(['2001:db8::/32']), 'An ipv4 entry is not a CIDR range'],
    'an IPv4 range among the IPv6 ranges' => [dataCenterRangeList(['198.51.100.0/24'], ['198.51.100.0/24']), 'An ipv6 entry is not a CIDR range'],
    'an IPv4 range broader than /8' => [dataCenterRangeList(['198.0.0.0/7']), 'An ipv4 entry is broader than /8'],
    'an IPv6 range broader than /16' => [dataCenterRangeList(['198.51.100.0/24'], ['2000::/15']), 'An ipv6 entry is broader than /16'],
    'one valid range and one over-broad range' => [dataCenterRangeList(['198.51.100.0/24', '0.0.0.0/0']), 'An ipv4 entry is broader than /8'],
    'one valid range and one malformed range' => [dataCenterRangeList(['198.51.100.0/24', '198.51.100.0/24x']), 'An ipv4 entry is not a CIDR range'],
]);

test('a list of more than 200,000 ranges is refused', function (): void {
    storeTestRanges();

    $payload = dataCenterRangeList(
        array_fill(0, 100_001, '198.51.100.0/24'),
        array_fill(0, 100_000, '2001:db8:9::/48'),
    );

    expect(DataCenterRanges::store($payload))->toBeFalse()
        ->and(DataCenterRanges::downloadedVersion())->toBe('0123456789abcdef')
        ->and(internalLogText())->toContain('The list holds 200001 ranges, more than the 200000 allowed.');
});

test('the broadest and the narrowest allowed prefixes are taken', function (): void {
    expect(DataCenterRanges::store(dataCenterRangeList(['198.0.0.0/8', '203.0.113.7/32'], ['2000::/16', '2001:db8::1/128'])))->toBeTrue()
        ->and(DataCenterRanges::contains('198.255.255.255'))->toBeTrue()
        ->and(DataCenterRanges::contains('2000:ffff::1'))->toBeTrue()
        ->and(DataCenterRanges::contains('203.0.113.7'))->toBeTrue()
        ->and(DataCenterRanges::contains('203.0.113.8'))->toBeFalse()
        ->and(DataCenterRanges::contains('2001:db8::1'))->toBeTrue()
        ->and(DataCenterRanges::contains('2001:db8::2'))->toBeFalse();
});

test('a list without IPv6 ranges is taken and matches no IPv6 address', function (): void {
    expect(DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'])))->toBeTrue()
        ->and(DataCenterRanges::contains('2001:db8:1::5'))->toBeFalse()
        ->and(DataCenterRanges::contains('203.0.113.10'))->toBeTrue()
        ->and(DataCenterRanges::describe()['ipv6_ranges'])->toBe(0);
});

test('anything that is not a plain IP address is counted rather than matched', function (?string $ip): void {
    DataCenterRanges::store(dataCenterRangeList(['203.0.113.0/24'], ['fe80::/16', '2001:db8:1::/48']));

    expect(DataCenterRanges::contains($ip))->toBeFalse();
})->with([
    'null' => [null],
    'an empty string' => [''],
    'text' => ['not-an-ip'],
    'an IPv4 address with a port' => ['203.0.113.10:443'],
    'an IPv6 address in brackets' => ['[2001:db8:1::5]'],
    'an IPv6 address with a zone id' => ['fe80::1%eth0'],
    'an IPv4 address with whitespace' => [' 203.0.113.10'],
    'an IPv4 address with a prefix' => ['203.0.113.10/32'],
]);

test('renewing a downloaded list keeps it in the cache store for another 30 days', function (): void {
    $this->freezeTime();
    storeTestRanges();

    $this->travel(29)->days();

    expect(DataCenterRanges::renew())->toBeTrue()
        ->and(BatchConfig::cacheStore()->get(DataCenterRanges::CACHE_KEY)['fetched_at'])->toBe(now()->getTimestamp());

    $this->travel(29)->days();

    expect(DataCenterRanges::downloadedVersion())->toBe('0123456789abcdef')
        ->and(BatchConfig::cacheStore()->get(DataCenterRanges::VERSION_KEY))->toBe('0123456789abcdef');

    $this->travel(86_401)->seconds();

    expect(DataCenterRanges::downloadedVersion())->toBeNull()
        ->and(DataCenterRanges::renew())->toBeFalse();
});

test('the description names the copy on this machine and the download the api last confirmed', function (): void {
    $this->freezeTime();
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');
    $this->travel(3)->hours();
    DataCenterRanges::renew();
    $this->travel(1)->hours();

    expect(DataCenterRanges::describe())->toBe([
        'source' => DataCenterRanges::SOURCE_DOWNLOADED,
        'version' => '0123456789abcdef',
        'ipv4_ranges' => 1,
        'ipv6_ranges' => 1,
        'age_seconds' => 4 * 3600,
        'downloaded' => ['version' => '0123456789abcdef', 'confirmed_seconds_ago' => 3600],
    ]);
});

test('describing the list makes no copy on a machine that has none', function (): void {
    storeTestRanges();

    $description = DataCenterRanges::describe();

    expect($description['source'])->toBe(DataCenterRanges::SOURCE_BUNDLED)
        ->and(file_exists(localDataCenterCopyPath()))->toBeFalse();
});

test('describing the list leaves a copy that is due for a check as it is', function (): void {
    storeTestRanges();
    DataCenterRanges::contains('203.0.113.10');
    DataCenterRanges::store(dataCenterRangeList(['198.51.100.0/24'], [], 'fedcba9876543210'));
    expireLocalDataCenterCopy();
    clearstatcache();
    $checkedAt = filemtime(localDataCenterCopyPath());

    $description = DataCenterRanges::describe();

    clearstatcache();

    expect($description['version'])->toBe('0123456789abcdef')
        ->and($description['downloaded']['version'])->toBe('fedcba9876543210')
        ->and(filemtime(localDataCenterCopyPath()))->toBe($checkedAt);
});

test('the cache store holds plain values only, never an object', function (): void {
    storeTestRanges();

    $cached = BatchConfig::cacheStore()->get(DataCenterRanges::CACHE_KEY);

    expect(array_keys($cached))->toBe(['version', 'fetched_at', 'ipv4', 'ipv6'])
        ->and($cached['fetched_at'])->toBeInt()
        ->and($cached['ipv4'])->toMatch('/^[A-Za-z0-9+\/=]+$/')
        ->and($cached['ipv6'])->toMatch('/^[A-Za-z0-9+\/=]+$/')
        ->and(BatchConfig::cacheStore()->get(DataCenterRanges::VERSION_KEY))->toBe('0123456789abcdef');
});

test('two machines replacing the copy with different versions at once leave a whole file every time', function (): void {
    $small = dataCenterRangeList(['203.0.113.0/24'], [], 'aaaaaaaaaaaaaaaa');
    $large = dataCenterRangeList(
        array_map(static fn (int $index): string => "10.{$index}.0.0/16", range(0, 199)),
        array_map(static fn (int $index): string => sprintf('2001:db8:%x::/48', $index * 2), range(0, 99)),
        'bbbbbbbbbbbbbbbb',
    );

    // A copy is replaced only by a list fetched at or after its own, so the
    // clock stands still: both machines then store a list of the same
    // second, and each keeps replacing the other's.
    $this->freezeTime();
    writeLocalDataCenterCopy(['203.0.113.0/24'], 'aaaaaaaaaaaaaaaa', now()->getTimestamp());

    // Each child is a machine with its own cache store (the array store is
    // per process) holding its own version, so every check it makes finds
    // the other machine's version in the file and replaces it.
    $children = [];

    foreach ([$small, $large] as $payload) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            // Killed rather than left to return, so neither a throw nor the
            // end of the loop hands the forked process back to Pest.
            try {
                DataCenterRanges::store($payload);

                for ($round = 0; $round < 300; $round++) {
                    expireLocalDataCenterCopy();
                    DataCenterRanges::contains('203.0.113.10');
                }
            } finally {
                posix_kill(getmypid(), SIGKILL);
            }
        }

        $children[] = $pid;
    }

    $torn = 0;
    $versions = [];

    while ($children !== []) {
        $file = inspectListFile((string) file_get_contents(localDataCenterCopyPath()));
        $torn += $file['whole'] ? 0 : 1;
        $versions[$file['version']] = true;

        foreach ($children as $index => $pid) {
            if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                unset($children[$index]);
            }
        }
    }

    expect($torn)->toBe(0)
        ->and($versions)->toHaveKey('bbbbbbbbbbbbbbbb')
        ->and(inspectListFile((string) file_get_contents(localDataCenterCopyPath()))['whole'])->toBeTrue()
        ->and(glob(localDataCenterCopyPath().'.*.tmp'))->toBe([]);
})->skip(! function_exists('pcntl_fork'), 'Needs pcntl to run two processes at once.');
