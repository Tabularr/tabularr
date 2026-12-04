<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Release;

use App\Library\Release\MediaTokenSpellings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTokenSpellingsTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function words(): array
    {
        return [
            'a listed word' => ['bluray', 'BluRay'],
            'a lowercase spelling' => ['x265', 'x265'],
            'an audio codec with channels' => ['ddp5', 'DDP5'],
            'the longer codec of two prefixes' => ['eac37', 'EAC37'],
            'a progressive resolution' => ['1080p', '1080p'],
            'an interlaced resolution' => ['576i', '576i'],
            'a 4K' => ['4k', '4K'],
            'an 8K' => ['8k', '8K'],
            'a two digit resolution' => ['72p', null],
            'an unlisted word' => ['expanse', null],
            'a codec with letters after it' => ['dtsx', null],
        ];
    }

    #[DataProvider('words')]
    public function testSpellAppliesTheListAndTheTokenRules(string $word, ?string $expected): void
    {
        self::assertSame($expected, MediaTokenSpellings::spell($word));
    }

    public function testKnownReadsTheListAlone(): void
    {
        self::assertSame('HBO', MediaTokenSpellings::known('hbo'));
        self::assertNull(MediaTokenSpellings::known('1080p'));
        self::assertNull(MediaTokenSpellings::known('ddp5'));
    }

    public function testVocabularyCarriesEveryCodecWithItsSpelling(): void
    {
        $vocabulary = MediaTokenSpellings::vocabulary();

        self::assertSame('TrueHD', $vocabulary['spellings']['truehd'] ?? null);
        foreach ($vocabulary['audioCodecs'] as $codec) {
            self::assertArrayHasKey($codec, $vocabulary['spellings']);
        }
        foreach ($vocabulary['spellings'] as $word => $spelling) {
            self::assertSame(mb_strtolower($spelling), $word);
        }
    }
}
