<?php

declare(strict_types=1);

namespace Tests\Support\Json;

use PHPUnit\Framework\Assert;

/**
 * Reads one value out of a decoded JSON document by an RFC 6901 pointer such as
 * `/data/0/key`. A step that is absent fails the test, so a missing field is reported as
 * missing rather than compared as null.
 */
final class JsonPointer
{
    public static function at(mixed $document, string $pointer): mixed
    {
        $value = $document;
        foreach ($pointer === '' ? [] : explode('/', substr($pointer, 1)) as $step) {
            $step = str_replace(['~1', '~0'], ['/', '~'], $step);
            Assert::assertIsArray($value, sprintf('%s does not lead through an object or array at "%s".', $pointer, $step));
            Assert::assertArrayHasKey($step, $value, sprintf('%s is absent.', $pointer));
            $value = $value[$step];
        }

        return $value;
    }

    public static function string(mixed $document, string $pointer): string
    {
        $value = self::at($document, $pointer);
        Assert::assertIsString($value, sprintf('%s is not a string.', $pointer));

        return $value;
    }

    /** @return array<array-key, mixed> */
    public static function array(mixed $document, string $pointer): array
    {
        $value = self::at($document, $pointer);
        Assert::assertIsArray($value, sprintf('%s is not an object or array.', $pointer));

        return $value;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(mixed $document, string $pointer): array
    {
        $rows = self::array($document, $pointer);
        Assert::assertTrue(array_is_list($rows), sprintf('%s is not an array.', $pointer));
        foreach ($rows as $row) {
            Assert::assertIsArray($row, sprintf('%s holds an item that is not an object.', $pointer));
        }

        /** @var list<array<string, mixed>> */
        return $rows;
    }
}
