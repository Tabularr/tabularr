<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Parsing\ReleaseKindVocabulary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReleaseKindVocabularyTest extends TestCase
{
    /** @return iterable<string, array{0: string|null, 1: string|null}> */
    public static function values(): iterable
    {
        yield 'null' => [null, null];
        yield 'blank' => ['  ', null];
        yield 'Lidarr casing' => ['EP', 'EP'];
        yield 'tag casing' => ['broadcast', 'Broadcast'];
        yield 'slash inside a type' => ['Mixtape/Street', 'Mixtape/Street'];
        yield 'space inside a type' => ['audio drama', 'Audio drama'];
        yield 'MediaInfo join' => ['album / compilation', 'Album'];
        yield 'semicolon join' => ['album; live', 'Album'];
        yield 'comma join' => ['Single, Remixes', 'Single'];
        yield 'unknown first part' => ['bootleg / ep', 'EP'];
        yield 'no known part' => ['ELEAS', 'Other'];
    }

    #[DataProvider('values')]
    public function testCanonicalMapsEveryValueIntoTheClosedSet(?string $raw, ?string $expected): void
    {
        self::assertSame($expected, ReleaseKindVocabulary::canonical($raw));
    }

    public function testEveryStoredSpellingIsItsOwnCanonicalForm(): void
    {
        foreach (ReleaseKindVocabulary::CANONICAL as $spelling) {
            self::assertSame($spelling, ReleaseKindVocabulary::canonical($spelling));
        }
    }
}
