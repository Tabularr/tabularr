<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\Matroska;

use App\MediaProcessing\Subtitles\Extraction\Matroska\MatroskaSubtitleTrack;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MkvExtractFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * mkvextract's `puts()` ends lines one way on Linux and macOS and another on Windows, where the
 * environment Tabularr runs it with can ask for the first way, and the reader writes each as it does.
 * A VobSub track named `x.idx` is written to `x.sub` and `x.idx`, as mkvextract changes the name's
 * extension.
 */
final class MkvExtractFormatTest extends TestCase
{
    public function testPutsDropsTheCarriageReturnBeforeALineFeedOnLinuxAndMacos(): void
    {
        self::assertSame("one\ntwo\nthree\r\nfour\n\rfive", MkvExtractFormat::puts("one\r\ntwo\nthree\r\r\nfour\n\rfive", false));
    }

    public function testPutsAddsACarriageReturnBeforeEveryLineFeedThatHasNoneOnWindows(): void
    {
        self::assertSame("\r\none\r\ntwo\r\nthree\r\r\nfour\r\n\rfive", MkvExtractFormat::puts("\none\r\ntwo\nthree\r\r\nfour\n\rfive", true));
    }

    public function testWindowsLineEndsAreWrittenOnWindowsUnlessTheEnvironmentAsksForLineFeeds(): void
    {
        self::assertTrue(MkvExtractFormat::windowsNewlines(true, false));
        self::assertTrue(MkvExtractFormat::windowsNewlines(true, '0'));
        self::assertFalse(MkvExtractFormat::windowsNewlines(true, '1'));
        self::assertFalse(MkvExtractFormat::windowsNewlines(false, false));
    }

    /** @return iterable<string, array{string, bool, list<string>|null}> */
    public static function vobSubNames(): iterable
    {
        yield 'an index file' => ['dir/x.idx', false, ['dir/x.sub', 'dir/x.idx']];
        yield 'a name without an extension' => ['dir.v/x', false, ['dir.v/x.sub', 'dir.v/x.idx']];
        yield 'the rightmost dot' => ['dir/a.b.c', false, ['dir/a.b.sub', 'dir/a.b.idx']];
        yield 'a name that ends at its dot' => ['dir/a.', false, ['dir/a.sub', 'dir/a.idx']];
        yield 'a backslash is part of a name on Linux' => ['dir.v\\x', false, ['dir.sub', 'dir.idx']];
        yield 'a backslash parts folders on Windows' => ['C:\\dir.v\\x', true, ['C:\\dir.v\\x.sub', 'C:\\dir.v\\x.idx']];
        yield 'a name that starts with its only dot' => ['dir/.idx', false, null];
        yield 'that name on Windows' => ['C:\\dir\\.idx', true, null];
    }

    /** @param list<string>|null $files */
    #[DataProvider('vobSubNames')]
    public function testAVobSubTrackIsWrittenToTheSubAndIdxFilesMkvextractNames(string $named, bool $windows, ?array $files): void
    {
        self::assertSame($files, self::writer('S_VOBSUB')->files($named, $windows));
    }

    public function testEveryOtherTrackIsWrittenToTheFileItIsNamed(): void
    {
        self::assertSame(['dir/.sup'], self::writer('S_HDMV/PGS')->files('dir/.sup', false));
    }

    private static function writer(string $codecId): MkvExtractFormat
    {
        $writer = MkvExtractFormat::for(new MatroskaSubtitleTrack(0, 1, 42, $codecId, '', 0, MatroskaSubtitleTrack::NO_COMPRESSION, '', '', 'eng'));
        self::assertNotNull($writer);

        return $writer;
    }
}
