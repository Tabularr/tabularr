<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Web\Services\TrackEditor\TrackHandEdits;
use PHPUnit\Framework\TestCase;

/** The hand edits Edit Tracks posts with the Tracks Preset Builder's result, read for one file. */
final class TrackHandEditsTest extends TestCase
{
    public function testItReadsTheEditsOfTheFileByStreamOrder(): void
    {
        $posted = (string) json_encode([
            '7' => ['3' => ['keep' => true], '5' => ['language' => 'de', 'title' => 'By Hand', 'flags' => ['default' => 'on', 'forced' => 'leave']]],
            '8' => ['1' => ['keep' => false, 'order' => 2]],
        ]);

        self::assertSame([
            3 => ['keep' => true],
            5 => ['language' => 'de', 'title' => 'By Hand', 'flags' => ['default' => 'on', 'forced' => 'leave']],
        ], TrackHandEdits::forFile($posted, 7));
        self::assertSame([1 => ['keep' => false, 'order' => 2]], TrackHandEdits::forFile($posted, 8));
        self::assertSame([], TrackHandEdits::forFile($posted, 9));
    }

    public function testItLeavesOutWhatIsNoHandEdit(): void
    {
        $posted = (string) json_encode(['7' => [
            '1' => ['keep' => 'yes', 'language' => 3, 'order' => -1, 'flags' => ['default' => 'maybe', 'sparkle' => 'on']],
            '2' => ['order' => '1'],
            'two' => ['keep' => true],
            '3' => 'kept',
        ]]);

        self::assertSame([], TrackHandEdits::forFile($posted, 7));
        self::assertSame([], TrackHandEdits::forFile('not json', 7));
        self::assertSame([], TrackHandEdits::forFile('', 7));
        self::assertSame([], TrackHandEdits::forFile($posted, 0));
    }
}
