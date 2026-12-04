<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\PresetNote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file's version that is not one says why, and a whole number written another way says how to write it. */
final class PresetNoteTest extends TestCase
{
    #[DataProvider('versions')]
    public function testAVersionThatIsNotOneSaysWhy(mixed $version, string $message): void
    {
        self::assertSame($message, PresetNote::notAVersion($version, 'a tag set'));
    }

    /** @return array<string, array{mixed, string}> */
    public static function versions(): array
    {
        return [
            'one with a point'   => [1.0, 'The version of a tag set is written as a whole number, 1, not as 1.0.'],
            'two with a point'   => [2.0, 'The version of a tag set is written as a whole number, 2, not as 2.0.'],
            'one as text'        => ['1', 'The version of a tag set is written as a whole number, 1, not as the text “1”.'],
            'a half'             => [1.5, '“1.5” is not the version of a tag set.'],
            'zero with a point'  => [0.0, '“0” is not the version of a tag set.'],
            'below zero'         => [-1.0, '“-1” is not the version of a tag set.'],
            'too large'          => [1e9, '“1000000000” is not the version of a tag set.'],
            'text with a zero'   => ['01', '“01” is not the version of a tag set.'],
            'text with a point'  => ['1.0', '“1.0” is not the version of a tag set.'],
            'text with a space'  => [' 1', '“1” is not the version of a tag set.'],
            'nothing'            => [null, '“” is not the version of a tag set.'],
            'a word'             => ['x', '“x” is not the version of a tag set.'],
        ];
    }
}
