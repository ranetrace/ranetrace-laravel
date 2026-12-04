<?php

declare(strict_types=1);

/*
 * An mbstring function called without an encoding uses the host's
 * `mb_internal_encoding()`. On a host that set it to anything but UTF-8 the
 * package then counts bytes for characters and cuts strings inside one,
 * which can cost a captured item its JSON encoding and so the item itself.
 * This holds every call in `src` to naming its encoding. Pint turns
 * `strlen()` into `mb_strlen()` without an encoding, so a new call can arrive
 * without anyone writing it.
 *
 * The guard is a copy of the one in `ranetrace/ranetrace-php`, whose suite
 * holds the tests of the guard itself: a change to one belongs in both.
 */

/**
 * The mbstring functions that take an encoding, each with the position of
 * that parameter, counted from zero. For `mb_convert_encoding` it is the
 * encoding converted from, which defaults to the host's as the others do.
 */
const MBSTRING_ENCODING_POSITIONS = [
    'mb_strlen' => 1, 'mb_strtolower' => 1, 'mb_strtoupper' => 1, 'mb_scrub' => 1, 'mb_check_encoding' => 1,
    'mb_ucfirst' => 1, 'mb_lcfirst' => 1, 'mb_strwidth' => 1, 'mb_ord' => 1, 'mb_chr' => 1,
    'mb_trim' => 2, 'mb_rtrim' => 2, 'mb_ltrim' => 2, 'mb_substr_count' => 2, 'mb_str_split' => 2, 'mb_convert_case' => 2,
    'mb_convert_kana' => 2, 'mb_encode_numericentity' => 2, 'mb_decode_numericentity' => 2, 'mb_convert_encoding' => 2,
    'mb_substr' => 3, 'mb_strcut' => 3, 'mb_strpos' => 3, 'mb_strrpos' => 3, 'mb_stripos' => 3, 'mb_strripos' => 3,
    'mb_strstr' => 3, 'mb_strrchr' => 3, 'mb_stristr' => 3, 'mb_strrichr' => 3,
    'mb_str_pad' => 4, 'mb_strimwidth' => 4,
];

/**
 * Every call of such a function in $source that names no encoding, as
 * `function:line`. A call names one by passing the literal `'UTF-8'` or
 * `'8bit'` as the encoding argument, by name or in its place: the same words
 * as another argument, such as a needle, name nothing, and a null or a
 * variable leaves the choice to the host. A first-class callable
 * (`mb_rtrim(...)`) can name none, and neither can a call made through the
 * function's name in a string or through an alias from `use function`, so
 * the string and the alias are reported in its place.
 *
 * @return list<string>
 */
function mbstringCallsWithoutAnEncoding(string $source): array
{
    $tokens = array_values(array_filter(
        token_get_all($source),
        static fn (array|string $token): bool => ! is_array($token) || $token[0] !== T_WHITESPACE,
    ));
    $found = [];

    foreach ($tokens as $index => $token) {
        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_CONSTANT_ENCAPSED_STRING
            && isset(MBSTRING_ENCODING_POSITIONS[mb_ltrim(mb_substr($token[1], 1, -1, 'UTF-8'), '\\', encoding: 'UTF-8')])) {
            $found[] = $token[1].':'.$token[2];

            continue;
        }

        $name = in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) ? mb_ltrim($token[1], '\\', encoding: 'UTF-8') : null;

        if ($name === null || ! isset(MBSTRING_ENCODING_POSITIONS[$name])) {
            continue;
        }

        if (is_array($tokens[$index + 1] ?? null) && $tokens[$index + 1][0] === T_AS) {
            $found[] = $token[1].':'.$token[2];

            continue;
        }

        if (($tokens[$index + 1] ?? null) !== '(') {
            continue;
        }

        $parameter = new ReflectionFunction($name)->getParameters()[MBSTRING_ENCODING_POSITIONS[$name]]->getName();

        $depth = 0;
        $named = null;
        $arguments = [[]];

        for ($position = $index + 1; isset($tokens[$position]); $position++) {
            $current = $tokens[$position];

            // An interpolation opens with a token of its own and closes with a plain `}`.
            if (in_array($current, ['(', '[', '{'], true) || (is_array($current) && in_array($current[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($current, [')', ']', '}'], true) && --$depth === 0) {
                break;
            }

            if ($depth !== 1 || $position === $index + 1) {
                continue;
            }

            if ($current === ',') {
                $arguments[] = [];

                continue;
            }

            if (is_array($current) && $current[0] === T_STRING && $current[1] === $parameter && ($tokens[$position + 1] ?? null) === ':') {
                $named = array_key_last($arguments);
                $position++;

                continue;
            }

            $arguments[array_key_last($arguments)][] = is_array($current) ? $current[1] : $current;
        }

        $encoding = $arguments[$named ?? MBSTRING_ENCODING_POSITIONS[$name]] ?? [];

        if (! (count($encoding) === 1 && in_array(mb_trim($encoding[0], '\'"', encoding: 'UTF-8'), ['UTF-8', '8bit'], true))) {
            $found[] = $token[1].':'.$token[2];
        }
    }

    return $found;
}

test('every mbstring call in src names its encoding', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS));
    $found = [];

    foreach ($files as $file) {
        foreach (mbstringCallsWithoutAnEncoding((string) file_get_contents($file->getPathname())) as $call) {
            $found[] = $file->getFilename().' '.$call;
        }
    }

    expect($found)->toBe([]);
});

test('each listed position is the encoding parameter in PHP\'s own signature', function (): void {
    $names = [];

    foreach (MBSTRING_ENCODING_POSITIONS as $function => $position) {
        $names[$function] = new ReflectionFunction($function)->getParameters()[$position]->getName();
    }

    expect(array_filter($names, static fn (string $name): bool => $name !== 'encoding'))->toBe(['mb_convert_encoding' => 'from_encoding']);
});
