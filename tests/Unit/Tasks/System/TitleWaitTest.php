<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\System\TitleWait;
use PHPUnit\Framework\TestCase;

/**
 * The sentence that says what holds a title back from its rescan names the title and the paths
 * in use, each with its real cause and the program that holds it, and never counts the title's
 * free files.
 */
final class TitleWaitTest extends TestCase
{
    private const string TITLE = '/tv/The Voice (2011)';

    /**
     * The owner's season of The Voice: Tdarr copies one transcoded episode into the folder while
     * it holds the rest staged to replace.
     */
    public function testACopyAndTheFilesAnEncoderStagedAreNamedApart(): void
    {
        $holds = [self::file('Season 26/The Voice (2011) - S26E07 - Live Shows.mkv', FileUseVerdict::inUse('mtime', 'the last second does not decode', FileUseCause::IncompleteTail))];
        for ($episode = 8; $episode <= 30; $episode++) {
            $holds[] = self::file(sprintf('Season 26/The Voice (2011) - S26E%02d.mkv', $episode), self::tdarr('has staged to replace'));
        }

        $wait = new TitleWait(self::TITLE, $holds);

        self::assertSame(
            'The Voice (2011) waits for S26E07, which is still being copied into its folder, and for 23 files Tdarr has staged to replace. Tabularr asks Sonarr to rescan it once they are done.',
            $wait->sentence(['Sonarr']),
        );
        self::assertSame(24, $wait->fileCount());
        self::assertSame(FileUseCause::IncompleteTail, $wait->firstVerdict()?->cause);
    }

    /** One file of a kind is named by its episode, and a file whose name holds none by its name. */
    public function testOneFileIsNamedAndSeveralAreCounted(): void
    {
        $wait = new TitleWait(self::TITLE, [
            self::file('Extras/Behind the Scenes.mkv', FileUseVerdict::inUse('Plex', 'Plex is playing it', FileUseCause::Playback, 'plex')),
            self::file('S01E01.mkv', FileUseVerdict::inUse('mtime', 'modified 3 s ago', FileUseCause::RecentModification)),
            self::file('S01E02.mkv', FileUseVerdict::inUse('mtime', 'modified 9 s ago', FileUseCause::RecentModification)),
            self::file('S01E03.mkv', self::tdarr('has queued')),
        ]);

        self::assertSame(
            'The Voice (2011) waits for Behind the Scenes.mkv, which is playing in Plex, for 2 files that are still being written, and for S01E03, which Tdarr has queued. Tabularr asks Sonarr and Plex to rescan it once they are done.',
            $wait->sentence(['Sonarr', 'Plex']),
        );
    }

    /** A folder that holds the title says that files changed there, which a copy in progress does. */
    public function testAFolderInUseSaysFilesChangedThere(): void
    {
        $recent = FileUseVerdict::inUse('mtime', 'modified 3 s ago', FileUseCause::RecentModification);

        self::assertSame(
            'The Voice (2011) waits for its folder, where files were added or removed in the last 2 minutes. Tabularr asks for its rescan once it is done.',
            new TitleWait(self::TITLE, [['path' => self::TITLE, 'folder' => true, 'verdict' => $recent]])->sentence([]),
        );
        self::assertSame(
            'The Voice (2011) waits for its folder Season 26, where files were added or removed in the last 2 minutes. Tabularr asks Sonarr to rescan it once it is done.',
            new TitleWait(self::TITLE, [['path' => self::TITLE . '/Season 26', 'folder' => true, 'verdict' => $recent]])->sentence(['Sonarr']),
        );
        self::assertSame(0, new TitleWait(self::TITLE, [['path' => self::TITLE, 'folder' => true, 'verdict' => $recent]])->fileCount());
    }

    /** An encoder whose probe names no action is said to process the file. */
    public function testAnEncoderWithNoActionProcessesTheFile(): void
    {
        $wait = new TitleWait(self::TITLE, [self::file('S01E04.mkv', FileUseVerdict::inUse('Unmanic', 'Unmanic is processing it', FileUseCause::ProcessingQueue, 'unmanic'))]);

        self::assertSame('The Voice (2011) waits for S01E04, which Unmanic is processing. Tabularr asks Sonarr to rescan it once it is done.', $wait->sentence(['Sonarr']));
    }

    /** @return array{path: string, folder: bool, verdict: FileUseVerdict} */
    private static function file(string $relative, FileUseVerdict $verdict): array
    {
        return ['path' => self::TITLE . '/' . $relative, 'folder' => false, 'verdict' => $verdict];
    }

    private static function tdarr(string $action): FileUseVerdict
    {
        return FileUseVerdict::inUse('Tdarr', 'Tdarr is processing it', FileUseCause::ProcessingQueue, 'tdarr', $action);
    }
}
