<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ranetrace\Laravel\Analytics\DataCenterRanges;
use Ranetrace\Laravel\Support\Endpoints;
use Ranetrace\Php\Http\Heartbeat;
use Workbench\App\Console\ReleaseCheckCommand;

/**
 * The workbench's `release:check`, run as a release session runs it, against
 * a faked API that counts the items of each batch as processed, or as failed
 * for the endpoint path named in $refuses, answers the heartbeat with
 * $heartbeatStatus, and answers the data center list request with
 * $listStatus and, on a 200, with $list (a valid list when null), and the key
 * check with $keyStatus.
 *
 * @param  array<string, mixed>|null  $list
 * @return array{0: int, 1: string}
 */
function releaseCheckRun(string $refuses = '', ?string $keyFile = null, int $heartbeatStatus = 200, int $listStatus = 200, ?array $list = null, int $keyStatus = 200): array
{
    $list ??= dataCenterRangeList(['203.0.113.0/24', '198.51.100.0/24'], ['2001:db8:1::/48']);

    Http::fake(function (Request $request) use ($refuses, $heartbeatStatus, $listStatus, $list, $keyStatus) {
        if ($request->method() === 'HEAD') {
            return Http::response('', $keyStatus, ['Ranetrace-API-Version' => '1.0']);
        }

        if (str_ends_with($request->url(), Heartbeat::PATH)) {
            return $heartbeatStatus === 200
                ? Http::response(['success' => true])
                : Http::response(['success' => false, 'error' => ['message' => 'Heartbeat refused']], $heartbeatStatus);
        }

        if (str_ends_with($request->url(), DataCenterRanges::PATH)) {
            return $listStatus === 200
                ? Http::response($list)
                : Http::response(['success' => false, 'error' => ['message' => 'Data center list refused']], $listStatus);
        }

        $items = count(array_values($request->data())[0] ?? []);
        $counter = $refuses !== '' && str_ends_with($request->url(), $refuses) ? 'failed' : 'processed';

        return Http::response(['success' => true, 'items' => ['received' => $items, 'processed' => 0, $counter => $items]]);
    });

    if ($keyFile === null) {
        $keyFile = storage_path('release-check-key');
        file_put_contents($keyFile, "release-check-key-12345\n");
    }

    app(Kernel::class)->registerCommand(new ReleaseCheckCommand);

    return artisanRun('release:check', ['key-file' => $keyFile]);
}

test('it sends items of all five types and the heartbeat, asks for the data center list, and exits 0 when the api takes every one', function (): void {
    [$exitCode, $output] = releaseCheckRun();

    expect($output)->toMatch('/^  errors +\d+ sent, \d+ accepted$/m')
        ->toMatch('/^  events +\d+ sent, \d+ accepted$/m')
        ->toMatch('/^  logs +\d+ sent, \d+ accepted$/m')
        ->toMatch('/^  javascript_errors +\d+ sent, \d+ accepted$/m')
        ->toMatch('/^  page_visits +\d+ sent, \d+ accepted$/m')
        ->toMatch('/^  heartbeat +accepted$/m')
        ->toMatch('/^  data center list +version 0123456789abcdef, 2 IPv4 and 1 IPv6 ranges$/m')
        ->toMatch('/^  key check +accepted \(the API answered 200\)$/m')
        ->toContain('The API took every item of every type, the heartbeat and the key, and served a data center list this commit takes.')
        ->not->toContain('refused')
        ->and($exitCode)->toBe(0);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer release-check-key-12345'));
});

test('it sends the heartbeat the queued job sends, with the release check key', function (): void {
    releaseCheckRun();

    $heartbeat = Heartbeat::forPackage(Endpoints::SDK, Endpoints::PACKAGE);

    Http::assertSentCount(8);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), Heartbeat::PATH)
        && $request->data() === $heartbeat->body()
        && $request->hasHeader('User-Agent', $heartbeat->userAgent())
        && $request->hasHeader('Authorization', 'Bearer release-check-key-12345'));
});

test('it exits 1 and says not to tag when the api does not take the heartbeat', function (int $status): void {
    [$exitCode, $output] = releaseCheckRun(heartbeatStatus: $status);

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^  heartbeat +refused: the API answered '.$status.' \(Heartbeat refused\)$/m')
        ->toContain('Do not tag')
        ->not->toMatch('/\d+ refused$/m');
})->with([
    'an api without the endpoint' => [404],
    'an api that refuses the body' => [422],
]);

test('it exits 1 and says not to tag when the api has no data center list endpoint', function (): void {
    [$exitCode, $output] = releaseCheckRun(listStatus: 404);

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^  data center list +refused: the API answered 404 \(Data center list refused\)$/m')
        ->toMatch('/^  heartbeat +accepted$/m')
        ->toContain('Do not tag');
});

test('it exits 1 and says not to tag when the api serves a data center list this commit refuses', function (): void {
    [$exitCode, $output] = releaseCheckRun(list: dataCenterRangeList(['198.51.100.0/24', '0.0.0.0/0']));

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^  data center list +refused by this commit: An ipv4 entry is broader than \/8/m')
        ->toContain('Do not tag');
});

test('it exits 1 and says not to tag when the api does not say it takes the key', function (): void {
    [$exitCode, $output] = releaseCheckRun(keyStatus: 404);

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^  key check +unexpected \(the API answered 404\)$/m')
        ->toContain('Do not tag');
});

test('it asks for the whole data center list with a get, with the release check key', function (): void {
    releaseCheckRun();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), DataCenterRanges::PATH)
        && $request->method() === 'GET'
        && ! $request->hasHeader('If-None-Match')
        && $request->hasHeader('Authorization', 'Bearer release-check-key-12345'));
});

test('it exits 1 and says not to tag when the api refuses the items of one type', function (string $path, string $type): void {
    [$exitCode, $output] = releaseCheckRun($path);

    expect($exitCode)->toBe(1)
        ->and($output)->toMatch('/^  '.$type.' +(\d+) sent, 0 accepted, \1 refused$/m')
        ->toContain('Do not tag')
        ->and(mb_substr_count($output, ' refused'))->toBe(1);
})->with([
    'errors' => ['/errors/store', 'errors'],
    'events' => ['/events/store', 'events'],
    'logs' => ['/logs/store', 'logs'],
    'javascript errors' => ['/javascript-errors/store', 'javascript_errors'],
    'page visits' => ['/page-visits/store', 'page_visits'],
]);

test('it exits 1 without sending when the key file is missing', function (): void {
    [$exitCode, $output] = releaseCheckRun(keyFile: sys_get_temp_dir().'/no-such-release-check-key');

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('No readable key file at [');

    Http::assertNothingSent();
});

test('it never prints the key', function (): void {
    [, $output] = releaseCheckRun();

    expect($output)->not->toContain('release-check-key-12345');
});
