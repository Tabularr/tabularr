<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The key of a line of only music notes, which the stretches of missing lines leave out. */
final class DialogueCuesTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function texts(): iterable
    {
        yield 'one note' => ['♪', true];
        yield 'two notes' => ['♪♪', true];
        yield 'two notes with a space' => ['♪ ♪', true];
        yield 'three mixed notes' => ['♫ ♪♬', true];
        yield 'a song line' => ['♪ row, row, row your boat ♪', false];
        yield 'a spoken line' => ['hello.', false];
        yield 'no text' => ['', false];
    }

    #[DataProvider('texts')]
    public function testALineOfOnlyMusicNotesIsKnownByItsKey(string $visible, bool $notes): void
    {
        self::assertSame($notes, DialogueCues::isLoneNotes(hash('sha256', $visible)));
    }
}
