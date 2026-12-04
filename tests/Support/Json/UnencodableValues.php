<?php

declare(strict_types=1);

namespace Tests\Support\Json;

/** Supplies values JSON cannot encode without losing information. */
final class UnencodableValues
{
    /**
     * The values no stored JSON holds either, which keeps the bytes of text that is not UTF-8.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unstorable(): iterable
    {
        foreach (self::values() as $name => $value) {
            if ($name !== 'invalid UTF-8') {
                yield $name => $value;
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function values(): iterable
    {
        yield 'infinity' => [['value' => INF]];
        yield 'invalid UTF-8' => [['value' => "/media/invalid\xFF.mkv"]];
        $recursive = [];
        $recursive['self'] = &$recursive;
        yield 'recursion' => [$recursive];
    }
}
