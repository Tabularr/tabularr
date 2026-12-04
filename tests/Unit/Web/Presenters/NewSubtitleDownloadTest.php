<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRecord;
use App\MediaProcessing\Subtitles\Downloads\SubtitleSyncShift;
use App\Web\Presenters\NewSubtitleDownload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The line under a New Subtitles row's provider and score says that the subtitle manager's own
 * sync changed the subtitle after the download, and its tooltip says what it did: how far it moved the lines, and the frame rates when it changed
 * their speed by one of Basic Sync's factors, or the factor itself otherwise.
 */
final class NewSubtitleDownloadTest extends TestCase
{
    /** @return iterable<string, array{SubtitleSyncShift|null, string}> */
    public static function syncs(): iterable
    {
        yield 'moved later' => [new SubtitleSyncShift(1_300, 1.0), 'Bazarr moved it 1.3 seconds later'];
        yield 'moved earlier' => [new SubtitleSyncShift(-2_000, 0.0), 'Bazarr moved it 2 seconds earlier'];
        yield 'a film speed made PAL' => [new SubtitleSyncShift(400, 25 / (24000 / 1001)), 'Bazarr changed its speed from 25 to 23.976 frames a second and moved it 0.4 seconds later'];
        yield 'another factor' => [new SubtitleSyncShift(0, 1.0123), 'Bazarr changed its speed by a factor of 1.0123'];
        yield 'less than a viewer notices' => [new SubtitleSyncShift(20, 1.0001), ''];
        yield 'no sync' => [null, ''];
    }

    #[DataProvider('syncs')]
    public function testTheSyncLineSaysWhatTheManagersOwnSyncMoved(?SubtitleSyncShift $sync, string $line): void
    {
        $download = new NewSubtitleDownload(new SubtitleDownloadRecord('hash', SubtitleDownloadOutcome::Found, 'opensubtitlescom', 91.67, [], [], SubtitleDownloadAction::Downloaded, 1, '2026-11-30 10:00:00', $sync), 'Bazarr');

        // The Source column shows a label on one line, as it does for where the subtitle came
        // from, and the sentence of what moved is the label's tooltip.
        self::assertSame($line === '' ? '' : 'Synced by Bazarr', $download->syncLine());
        self::assertSame($line === '' ? '' : $line . ' when it synced the subtitle with the sound of the video after the download.', $download->syncSentence());
    }
}
