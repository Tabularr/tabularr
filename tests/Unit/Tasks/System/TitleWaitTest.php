<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Platform\HostPlatform;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\System\TitleWait;
use PHPUnit\Framework\Attributes\DataProvider;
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
     * A season of The Voice into which Tdarr copies one transcoded episode, while it holds the
     * rest staged to replace.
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

    /** A folder or a file whose name holds a backslash is named whole on Linux and a Mac, where a backslash separates nothing. */
    public function testANameWithABackslashIsNamedWhole(): void
    {
        $held = FileUseVerdict::inUse('mtime', 'modified 3 s ago', FileUseCause::RecentModification);
        $wait = static fn(string $title, string $path, bool $folder, HostPlatform $host): TitleWait => new TitleWait($title, [['path' => $path, 'folder' => $folder, 'verdict' => $held]], $host);

        foreach ([HostPlatform::Linux, HostPlatform::MacOs] as $host) {
            $file = $wait('/tv/AC\\DC (2003)', '/tv/AC\\DC (2003)/Live\\Wire.mkv', false, $host);
            self::assertSame('AC\\DC (2003)', $file->titleName());
            self::assertStringStartsWith('AC\\DC (2003) waits for Live\\Wire.mkv, which is still being written.', $file->sentence(['Sonarr']));
            self::assertStringContainsString('its folder Live\\Wire, where files were added', $wait('/tv/AC\\DC (2003)', '/tv/AC\\DC (2003)/Live\\Wire', true, $host)->sentence(['Sonarr']));
        }
        $windows = $wait('C:\\TV\\Show (2003)', 'C:\\TV\\Show (2003)\\Extra.mkv', false, HostPlatform::Windows);
        self::assertStringStartsWith('Show (2003) waits for Extra.mkv,', $windows->sentence(['Sonarr']));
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

    /** @return iterable<string, array{string, string}> */
    public static function filesOfSeveralEpisodes(): iterable
    {
        yield 'two in a row' => ['The Voice (2011) - S02E18-E19 - A + B.mkv', 'S02E18-E19'];
        yield 'two in a row, the second without its letter' => ['The Voice (2011) - S02E18-19 - A + B.mkv', 'S02E18-E19'];
        yield 'three' => ['The Voice (2011) - S02E18-E20.mkv', 'S02E18-E20'];
        yield 'two that do not follow each other' => ['The Voice (2011) - S01E04E06.mkv', 'S01E04, E06'];
        yield 'two of two seasons' => ['The Voice (2011) - S01E24-S02E01.mkv', 'S01E24, S02E01'];
        yield 'a resolution is no episode' => ['The.Voice.S01E02-720p.mkv', 'S01E02'];
        yield 'nor is a bit depth' => ['The.Voice.S01E02-10bit.mkv', 'S01E02'];
        yield 'nor a year' => ['The Voice S01E02-2011.mkv', 'S01E02'];
    }

    /** A file of several episodes is named by all of them. */
    #[DataProvider('filesOfSeveralEpisodes')]
    public function testAFileOfSeveralEpisodesIsNamedByAllOfThem(string $name, string $code): void
    {
        $wait = new TitleWait(self::TITLE, [self::file($name, self::tdarr('has queued'))]);

        self::assertStringContainsString(' waits for ' . $code . ', which Tdarr has queued.', $wait->sentence([]));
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

    /**
     * The title folder and the season folder are busy while a file in the season is written, so
     * the sentence names the file alone, and the run counts the file's cause. A busy folder with
     * nothing in use below it is still named.
     */
    public function testAFolderIsNamedOnlyWhenNothingBelowItIsInUse(): void
    {
        $recent = FileUseVerdict::inUse('mtime', 'modified 3 s ago', FileUseCause::RecentModification);
        $wait = new TitleWait(self::TITLE, [
            ['path' => self::TITLE, 'folder' => true, 'verdict' => $recent],
            ['path' => self::TITLE . '/Season 26', 'folder' => true, 'verdict' => $recent],
            self::file('Season 26/The Voice (2011) - S26E07 - Episode 7.mkv', FileUseVerdict::inUse('mtime', 'the last second does not decode', FileUseCause::IncompleteTail)),
            self::file('Season 25/The Voice (2011) - S25E01 - Episode 1.mkv', self::tdarr('has staged to replace')),
            self::file('Season 25/The Voice (2011) - S25E02 - Episode 2.mkv', self::tdarr('has staged to replace')),
        ]);

        self::assertSame(
            'The Voice (2011) waits for S26E07, which is still being copied into its folder, and for 2 files Tdarr has staged to replace. Tabularr asks Sonarr to rescan it once they are done.',
            $wait->sentence(['Sonarr']),
        );
        self::assertSame(FileUseCause::IncompleteTail, $wait->firstVerdict()?->cause);
        self::assertSame(self::TITLE . '/Season 26/The Voice (2011) - S26E07 - Episode 7.mkv', $wait->firstPath());
        self::assertCount(5, $wait->paths(), 'Every busy path still decides when the run looks again.');

        $folders = new TitleWait(self::TITLE, [
            ['path' => self::TITLE, 'folder' => true, 'verdict' => $recent],
            ['path' => self::TITLE . '/Season 26', 'folder' => true, 'verdict' => $recent],
        ]);
        self::assertSame(
            'The Voice (2011) waits for its folder Season 26, where files were added or removed in the last 2 minutes. Tabularr asks Sonarr to rescan it once it is done.',
            $folders->sentence(['Sonarr']),
        );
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
