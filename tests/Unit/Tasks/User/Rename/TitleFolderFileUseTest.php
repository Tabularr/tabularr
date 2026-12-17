<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Rename\TitleFolderFileUse;
use PHPUnit\Framework\TestCase;

/**
 * The row of a title whose folder waits for a file in use says what holds the title, such as the
 * media server that plays the file, beside the file's name, and keeps the check that found it, so
 * the task monitor's tooltip names that check and where it is set.
 */
final class TitleFolderFileUseTest extends TestCase
{
    public function testADeferredTitleSaysWhatHoldsItAndKeepsTheCheck(): void
    {
        $verdict = FileUseVerdict::inUse('Plex', 'Plex is playing it', FileUseCause::Playback, 'plex');

        $outcome = TitleFolderFileUse::deferral('/media/Ghosts (US) (2021)/Season 06/Ghosts - S06E03.mkv', $verdict);

        self::assertSame('Deferred: the title folder waits for Ghosts - S06E03.mkv, which is in use: Plex is playing it', $outcome->report?->summary);
        self::assertSame(FileUseCheckReport::CODE_PREFIX . 'playback', $outcome->report->code);
        self::assertTrue($outcome->isDeferred());
    }

    /** A file a task defers for a check of Skip Files in Use keeps that check in its report too. */
    public function testADeferredFileKeepsTheCheckThatFoundItInUse(): void
    {
        $verdict = FileUseVerdict::inUse('mtime', 'modified 30 s ago, so it may still be open for writing', FileUseCause::RecentModification);

        self::assertSame(FileUseCheckReport::CODE_PREFIX . 'recent_modification', ProcessOutcome::deferredFor($verdict)->report?->code);
    }

    /** A deferral that no File Use Check made, such as a hard link the policy skips, keeps no check. */
    public function testADeferralNoCheckMadeKeepsNoCheck(): void
    {
        self::assertSame('', FileUseCheckReport::code(FileUseCause::HardLink));
        self::assertSame('', FileUseCheckReport::code(FileUseCause::Other));
    }
}
