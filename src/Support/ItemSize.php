<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Support;

use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

/**
 * The size of a captured item, for the limits on what is kept and sent.
 *
 * That is its size as stored text, unless it takes far more memory than such a
 * text usually does. PHP gives every array that is not empty 376 bytes or
 * more, where its text is about ten: a few kilobytes that anyone can post to
 * the JavaScript error route become megabytes once they are read back.
 */
final class ItemSize
{
    /**
     * The memory a byte of size stands for. Items as applications capture them
     * take 2 to 6 bytes per byte of text, so for those the text decides. What
     * a process with 128 MB can hold decides that it is no higher: see
     * {@see RanetraceBatchBuffer::MAX_BUFFER_BYTES}.
     */
    private const int MEMORY_PER_BYTE = 8;

    /**
     * What PHP takes for an array that is not empty: a header, and for each
     * place in its table a bucket of 32 bytes and two hashes of 4. The table
     * has 8 places or a larger power of two.
     */
    private const int ARRAY_BYTES = 56;

    private const int ARRAY_PLACE_BYTES = 40;

    private const int MIN_ARRAY_PLACES = 8;

    /**
     * What a string takes besides its text: a header and the byte that ends it.
     */
    private const int STRING_BYTES = 25;

    /**
     * @param  array<array-key, mixed>  $value
     * @param  int  $storedBytes  The length of $value as serialized.
     */
    public static function of(array $value, int $storedBytes): int
    {
        return max($storedBytes, intdiv(self::memory($value), self::MEMORY_PER_BYTE));
    }

    /**
     * The bytes $value takes in memory once it is read back from a store, which
     * is more than it may take now: PHP shares and packs what it builds itself.
     */
    public static function memory(mixed $value): int
    {
        if (is_string($value)) {
            $length = mb_strlen($value, '8bit');

            // PHP keeps one copy of each string of a single byte.
            return $length < 2 ? 0 : self::allocated($length + self::STRING_BYTES);
        }

        if (! is_array($value) || $value === []) {
            return 0;
        }

        $places = self::MIN_ARRAY_PLACES;

        while ($places < count($value)) {
            $places *= 2;
        }

        $bytes = self::ARRAY_BYTES + self::allocated($places * self::ARRAY_PLACE_BYTES);

        foreach ($value as $key => $element) {
            $bytes += (is_string($key) ? self::memory($key) : 0) + self::memory($element);
        }

        return $bytes;
    }

    /**
     * What PHP's allocator hands out for $bytes: whole pages above 3 KB, and
     * below that the next of its fixed sizes, which are 8 apart up to 64 and
     * then four to each doubling.
     */
    private static function allocated(int $bytes): int
    {
        $step = match (true) {
            $bytes > 3_072 => 4_096,
            $bytes <= 64 => 8,
            default => 2 ** ((int) log($bytes - 1, 2) - 2),
        };

        return intdiv($bytes + $step - 1, $step) * $step;
    }
}
