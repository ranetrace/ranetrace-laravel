<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Workbench\App\Console\BundleDataCenterRangesCommand;

/**
 * Run the workbench's `data-center-ranges:bundle` on $payload written as JSON,
 * with the snapshot going to $output, this test's storage by default.
 *
 * @param  array<string, mixed>  $payload
 * @return array{0: int, 1: string, 2: string} The exit code, the output and the snapshot path.
 */
function bundleDataCenterRanges(array $payload, ?string $output = null): array
{
    $source = storage_path('data-center-ranges.json');
    $output ??= storage_path('data-center-ranges.bin');
    file_put_contents($source, json_encode($payload));

    app(Kernel::class)->registerCommand(new BundleDataCenterRangesCommand);

    return [...artisanRun('data-center-ranges:bundle', ['list' => $source, '--output' => $output]), $output];
}

test('it writes a snapshot the package searches as a list', function (): void {
    [$exitCode, $output, $snapshotPath] = bundleDataCenterRanges(dataCenterRangeList(['203.0.113.0/24', '203.0.112.0/24'], ['2001:db8:1::/48']));

    // A fresh copy on this machine is searched as it is, so the snapshot is
    // read exactly as the bundled one would be.
    mkdir(dirname(localDataCenterCopyPath()), 0755, true);
    copy($snapshotPath, localDataCenterCopyPath());

    $this->freezeTime();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('version 0123456789abcdef, 1 IPv4 and 1 IPv6 ranges after merging')
        ->and(DataCenterRanges::contains('203.0.112.1'))->toBeTrue()
        ->and(DataCenterRanges::contains('2001:db8:1::1'))->toBeTrue()
        ->and(DataCenterRanges::describe())->toMatchArray([
            'source' => DataCenterRanges::SOURCE_DOWNLOADED,
            'version' => '0123456789abcdef',
            'ipv4_ranges' => 1,
            'ipv6_ranges' => 1,
            'age_seconds' => now()->getTimestamp() - strtotime('2026-12-17T06:00:00+00:00'),
        ]);
});

test('it refuses a list the package would refuse and writes nothing', function (array $payload, string $reason): void {
    [$exitCode, $output, $snapshotPath] = bundleDataCenterRanges($payload);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($reason)
        ->and(is_file($snapshotPath))->toBeFalse();
})->with([
    'an over-broad range' => [dataCenterRangeList(['0.0.0.0/0']), 'An ipv4 entry is broader than /8'],
    'no generated_at' => [array_diff_key(dataCenterRangeList(['203.0.113.0/24']), ['generated_at' => true]), 'generated_at is missing or is not a date'],
    'a relative date' => [[...dataCenterRangeList(['203.0.113.0/24']), 'generated_at' => 'tomorrow'], 'generated_at is missing or is not a date'],
    'an impossible date' => [[...dataCenterRangeList(['203.0.113.0/24']), 'generated_at' => '2026-13-45T06:00:00+00:00'], 'generated_at is missing or is not a date'],
]);

test('it exits 1 and says so when the snapshot cannot be written', function (): void {
    $target = storage_path('no-such-directory/data-center-ranges.bin');

    [$exitCode, $output] = bundleDataCenterRanges(dataCenterRangeList(['203.0.113.0/24']), $target);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain("{$target} could not be written.")
        ->not->toContain('Wrote')
        ->and(is_file($target))->toBeFalse();
});
