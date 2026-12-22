<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Ranetrace\Laravel\Support\SwitchConfig;

/*
 * `SwitchConfig` holds the one rule for a setting that switches something on
 * or off. These tests take the settings from `config/ranetrace.php` itself, so
 * one added there is held to the rule the day it lands.
 */

/**
 * Every setting that is true or false by default, as its config key and that
 * default.
 *
 * @return array<string, bool>
 */
function switchesInTheConfigFile(): array
{
    return array_filter(Arr::dot(['ranetrace' => require dirname(__DIR__, 2).'/config/ranetrace.php']), is_bool(...));
}

/**
 * The first argument of every `config()` call in $source that names one of
 * $switches, with `*` for each part that is not written out, such as a
 * variable. An argument that ends in such a part says nothing about which
 * setting it reads, and is passed over.
 *
 * @param  list<string>  $switches
 * @return list<string>
 */
function switchesReadThroughConfig(string $source, array $switches): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
    $found = [];

    foreach ($tokens as $index => $token) {
        if (! is_array($token) || ! in_array($token[1], ['config', '\config'], true) || ($tokens[$index + 1] ?? null) !== '(') {
            continue;
        }

        $argument = '';

        for ($position = $index + 2; isset($tokens[$position]) && ! in_array($tokens[$position], [',', ')'], true); $position++) {
            $argument .= match (true) {
                in_array($tokens[$position], ['.', '"'], true) => '',
                ! is_array($tokens[$position]) => '*',
                $tokens[$position][0] === T_CONSTANT_ENCAPSED_STRING => mb_substr($tokens[$position][1], 1, -1, 'UTF-8'),
                $tokens[$position][0] === T_ENCAPSED_AND_WHITESPACE => $tokens[$position][1],
                default => '*',
            };
        }

        $argument = (string) preg_replace('/\*+/', '*', $argument);

        if (! str_ends_with($argument, '*') && array_any($switches, static fn (string $switch): bool => Str::is($argument, $switch))) {
            $found[] = $argument;
        }
    }

    return $found;
}

test('every on/off setting of the config file is known, with its default and its environment variable', function (): void {
    $switches = switchesInTheConfigFile();

    expect(array_column(array_map(
        static fn (string $key, array $switch): array => [$key, $switch['default']],
        array_keys(SwitchConfig::SWITCHES),
        SwitchConfig::SWITCHES,
    ), 1, 0))->toEqualCanonicalizing($switches)
        ->and(array_keys(SwitchConfig::SWITCHES))->toEqualCanonicalizing(array_keys($switches));

    foreach (SwitchConfig::SWITCHES as $key => ['variable' => $variable]) {
        $_SERVER[$variable] = 'marker';

        try {
            $configured = Arr::get(['ranetrace' => require dirname(__DIR__, 2).'/config/ranetrace.php'], $key);
        } finally {
            unset($_SERVER[$variable]);
        }

        expect($configured)->toBe('marker', "{$key} is not read from {$variable}");
    }
});

test('no on/off setting is read past SwitchConfig, in src or in a view', function (): void {
    $switches = array_keys(switchesInTheConfigFile());
    $root = dirname(__DIR__, 2);
    $found = [];

    foreach ([...File::allFiles($root.'/src'), ...File::allFiles($root.'/resources/views')] as $file) {
        $source = str_ends_with($file->getFilename(), '.blade.php')
            ? Blade::compileString($file->getContents())
            : $file->getContents();

        foreach (switchesReadThroughConfig($source, $switches) as $read) {
            $found[] = $file->getFilename().' '.$read;
        }
    }

    expect($found)->toBe([]);
});

test('the guard sees a switch however its key is written, and no other setting', function (string $call, array $expected): void {
    $switches = ['ranetrace.enabled', 'ranetrace.errors.queue'];

    expect(switchesReadThroughConfig("<?php {$call};", $switches))->toBe($expected);
})->with([
    'whole' => ["config('ranetrace.errors.queue', true)", ['ranetrace.errors.queue']],
    'interpolated' => ['config("ranetrace.{$feature}.queue")', ['ranetrace.*.queue']],
    'concatenated' => ["config(\$path.'.queue', true)", ['*.queue']],
    'the master switch' => ["\\config('ranetrace.enabled')", ['ranetrace.enabled']],
    'the queue of a connection' => ['config("queue.connections.{$name}.queue")', []],
    'another setting' => ["config('ranetrace.errors.queue_name')", []],
    'a key that is a variable' => ['config($key)', []],
    'the helper' => ["SwitchConfig::isOn('ranetrace.errors.queue')", []],
]);

test('a setting the config leaves out has its default, and null is off', function (): void {
    config(['ranetrace' => ['events' => ['queue' => null]]]);

    expect(SwitchConfig::isOn('ranetrace.enabled'))->toBeTrue()
        ->and(SwitchConfig::isOn('ranetrace.errors.enabled'))->toBeTrue()
        ->and(SwitchConfig::isOn('ranetrace.logging.enabled'))->toBeFalse()
        ->and(SwitchConfig::isOn('ranetrace.events.queue'))->toBeFalse();
});

test('the values for the core keep a switch the config leaves out left out', function (): void {
    // The core has its own default for it, and reads its environment variable.
    expect(SwitchConfig::normalize(['key' => 'k', 'errors' => ['capture_source' => 'off', 'timeout' => 10]]))
        ->toBe(['key' => 'k', 'errors' => ['capture_source' => false, 'timeout' => 10]]);
});
