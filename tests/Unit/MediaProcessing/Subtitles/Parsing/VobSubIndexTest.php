<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\MediaProcessing\Subtitles\Parsing\VobSubIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Parsing/VobSubIndex.php
 *
 * The pictures of each language are counted in the order of the index, and a language without one
 * is left out, as mkvmerge makes no track for it.
 */
final class VobSubIndexTest extends TestCase
{
    /** @return iterable<string, array{string, list<int>}> */
    public static function indexes(): iterable
    {
        $picture = "timestamp: 00:00:01:000, filepos: 000000000\n";
        yield 'two languages' => ["size: 720x576\n\n# English\nid: en, index: 0\n{$picture}{$picture}\nid: fr, index: 1\n{$picture}", [2, 1]];
        yield 'Windows line ends and a delay' => [str_replace("\n", "\r\n", "id: en, index: 0\ndelay: 00:00:01:000\n{$picture}"), [1]];
        yield 'a language without pictures' => ["id: en, index: 0\n{$picture}id: fr, index: 1\nid: de, index: 2\n{$picture}{$picture}{$picture}", [1, 3]];
        yield 'no language line' => [$picture, [1]];
        yield 'no picture' => ["id: en, index: 0\n", []];
        yield 'an empty file' => ['', []];
    }

    /** @param list<int> $counts */
    #[DataProvider('indexes')]
    public function testThePicturesOfEachLanguageAreCounted(string $idx, array $counts): void
    {
        self::assertSame($counts, VobSubIndex::pictureCounts($idx));
    }
}
