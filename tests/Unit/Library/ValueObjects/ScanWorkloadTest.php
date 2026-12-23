<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Config\SettingsRegistry;
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\TestCase;

final class ScanWorkloadTest extends TestCase
{
    /** The files the walk has yet to reach follow the walked files' mix of files with no media and titles. */
    public function testUnwalkedFilesFollowTheWalkedMix(): void
    {
        $walked = new ScanWorkload(
            knownOtherFiles: 5,
            newAudioFiles: 1_300,
            newVideoFiles: 800,
            newOtherFiles: 210,
            newMusicTitles: 100,
            newOtherTitles: 101,
            unwalkedFiles: 40,
        );

        $whole = $walked->withUnwalkedNewFiles(2_600, 1_600);

        self::assertSame(5, $whole->knownOtherFiles);
        self::assertSame(3_900, $whole->newAudioFiles);
        self::assertSame(2_400, $whole->newVideoFiles);
        self::assertSame(210 + 420, $whole->newOtherFiles, 'One file with no media per ten media files.');
        self::assertSame(300, $whole->newMusicTitles);
        self::assertSame(101 + 202, $whole->newOtherTitles);
        self::assertSame(40, $whole->unwalkedFiles);
    }

    /** A class the walk has not met yet takes a large library's files per title. */
    public function testAClassWithNoneWalkedTakesProductionsFilesPerTitle(): void
    {
        $whole = new ScanWorkload(newVideoFiles: 800, newOtherTitles: 100)->withUnwalkedNewFiles(2_600, 0);

        self::assertSame(2_600, $whole->newAudioFiles);
        self::assertSame((int) round(2_600 / SettingsRegistry::SCAN_AUDIO_FILES_PER_TITLE), $whole->newMusicTitles);
        self::assertSame(100, $whole->newOtherTitles);
    }

    public function testNothingLeftToWalkLeavesTheWorkloadAsItIs(): void
    {
        $walked = new ScanWorkload(newAudioFiles: 3, newMusicTitles: 1);

        self::assertSame($walked, $walked->withUnwalkedNewFiles(0, 0));
    }
}
