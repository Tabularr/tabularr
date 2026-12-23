<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\SubtitleChecks;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\RecentChanges\ChangeScanQueue;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\SubtitleChecks\BazarrSubtitleArrivals;
use App\Tasks\Triggers\Trigger;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A subtitle Bazarr downloads to a path Tabularr has not read yet joins New Subtitles from the
 * hook itself, with the Bazarr source and one toast, whatever task the trigger runs. A trigger
 * whose task runs on the video, such as Clean Embedded Subtitles, never registers the subtitle,
 * and a trigger whose task runs on the subtitle finds it registered, so its run lists it no
 * second time.
 */
final class BazarrSubtitleRegistrationTest extends ControllerDatabaseTest
{
    private string $subtitle = '';

    /** @var list<int> the New Subtitles rows each toast named */
    private array $toasts = [];

    /** @var list<list<string>> the folders each scan the arrival asked for names */
    private array $scans = [];

    #[\Override]
    protected function definitionOverrides(): array
    {
        $notifier = self::createStub(NewSubtitlesNotifier::class);
        $notifier->method('bazarrDownloaded')->willReturnCallback(function (int $row): void {
            $this->toasts[] = $row;
        });

        $scans = self::createStub(ChangeScanQueue::class);
        $scans->method('foldersToScan')->willReturnArgument(0);
        $scans->method('queue')->willReturnCallback(function (array $folders): Result {
            $this->scans[] = array_values(array_filter($folders, is_string(...)));

            return Result::successWithInt(1);
        });

        return [
            ChangeScanQueue::class      => $scans,
            LibraryRegistry::class      => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/Shows', 'series', 1, null, false)]),
            MediaInfoService::class     => self::createStub(MediaInfoService::class),
            NewSubtitlesNotifier::class => $notifier,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $folder = $this->root . '/Shows/Show (2001)/Season 01';
        mkdir($folder, 0777, true);
        $this->insert('libraries', ['id' => 2, 'name' => 'Shows']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/Shows']);
        $video = $folder . '/Show - S01E01.mkv';
        file_put_contents($video, "\x1A\x45\xDF\xA3video");
        touch($video, time() - 86400);
        $row = $this->service(LiveFileRegistrar::class)->register($video, $this->root . '/Shows/Show (2001)');
        self::assertGreaterThan(0, RowCast::int($row['media_file_id'] ?? null));
        $this->subtitle = $folder . '/Show - S01E01.en.srt';
        file_put_contents($this->subtitle, "1\n00:00:01,000 --> 00:00:03,000\nThe weir held all winter.\n\n");
        touch($this->subtitle, time() - 86400);
    }

    /** The trigger of Clean Embedded Subtitles runs on the video, so the hook's call alone lists the subtitle. */
    public function testASubtitleAtANewPathJoinsThePageFromTheHook(): void
    {
        self::assertTrue($this->service(BazarrSubtitleArrivals::class)->written($this->subtitle));

        self::assertSame([['bazarr', 'new']], $this->listed());
        self::assertCount(1, $this->toasts, 'The download raises its toast at once.');
        self::assertSame([], $this->scans, 'Tabularr holds the video, so the subtitle found its episode and no scan is asked for.');
    }

    /**
     * Bazarr can report a subtitle before any scan has registered its video, which Sonarr
     * imported a moment before. The arrival registers no video, because only a scan does, so it
     * asks for a scan of the title's folder, which registers the video and moves the subtitle
     * and its row to the episode.
     */
    public function testASubtitleWhoseVideoNoScanHasRegisteredAsksForAScanOfItsTitleFolder(): void
    {
        $folder = $this->root . '/Shows/Show (2001)/Season 01';
        file_put_contents($folder . '/Show - S01E02.mkv', "\x1A\x45\xDF\xA3video two");
        $early = $folder . '/Show - S01E02.en.srt';
        file_put_contents($early, "1\n00:00:01,000 --> 00:00:03,000\nThe ferry left before dawn.\n\n");

        self::assertTrue($this->service(BazarrSubtitleArrivals::class)->written($early));

        self::assertSame([[$this->root . '/Shows/Show (2001)']], $this->scans);
        self::assertSame(0, $this->liveRowsAt($folder . '/Show - S01E02.mkv'), 'The arrival registers no video, because the scan does.');
    }

    /** A trigger whose task runs on the subtitle finds it registered, so the run adds no row and no toast. */
    public function testARunOnTheSubtitleListsItOnce(): void
    {
        $this->service(BazarrSubtitleArrivals::class)->written($this->subtitle);

        $options = $this->service(RunOptions::class);
        $options->setScriptDefaults(['files' => [$this->subtitle]]);
        $options->setTriggerSource(Trigger::SOURCE_BAZARR);
        $this->insert('jobs', ['id' => 1, 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'status' => 'running']);
        $this->service(BatchProcessorFactory::class)->create($this->service(CleanSubtitleFiles::class))->run(1);

        self::assertSame([['bazarr', 'new']], $this->listed());
        self::assertCount(1, $this->toasts);
        self::assertSame(1, $this->liveRowsAt($this->subtitle));
    }

    /**
     * A second call for the same download keeps the one row, and the toast it names again is
     * that row's, which the toast script drops as a repeat by its id.
     */
    public function testASecondCallForTheSameDownloadKeepsOneRow(): void
    {
        $arrivals = $this->service(BazarrSubtitleArrivals::class);
        $arrivals->written($this->subtitle);
        $arrivals->written($this->subtitle);

        self::assertSame([['bazarr', 'new']], $this->listed());
        self::assertCount(1, array_unique($this->toasts));
        self::assertSame(1, $this->liveRowsAt($this->subtitle));
    }

    /**
     * The hook names the subtitle in a request, so a path that leaves every library through
     * `..` gets no `media_files` row and no row on the page.
     */
    public function testAPathThatLeavesTheLibraryIsNeitherRegisteredNorListed(): void
    {
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/other.en.srt', "1
00:00:01,000 --> 00:00:03,000
Not in a library.

");
        $files = $this->liveFiles();

        self::assertFalse($this->service(BazarrSubtitleArrivals::class)->written($this->root . '/Shows/Show (2001)/../../outside/other.en.srt'));
        self::assertFalse($this->service(BazarrSubtitleArrivals::class)->written($this->root . '/outside/other.en.srt'));

        self::assertSame($files, $this->liveFiles());
        self::assertSame([], $this->listed());
    }

    /** A file that is no subtitle is not the subtitle Bazarr wrote, so the hook registers nothing for it. */
    public function testAFileThatIsNoSubtitleIsNotRegistered(): void
    {
        $notes = dirname($this->subtitle) . '/notes.txt';
        file_put_contents($notes, 'Not a subtitle.');
        $files = $this->liveFiles();

        self::assertFalse($this->service(BazarrSubtitleArrivals::class)->written($notes));

        self::assertSame($files, $this->liveFiles());
        self::assertSame([], $this->listed());
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function otherSpellings(): iterable
    {
        yield 'a folder left and entered again' => [static fn(string $path): string => dirname($path) . '/../Season 01/' . basename($path)];
        yield 'a doubled slash' => [static fn(string $path): string => dirname($path) . '//' . basename($path)];
        yield 'a dot segment' => [static fn(string $path): string => dirname($path) . '/./' . basename($path)];
        // A Bazarr on Windows names a drive, which a path mapping turns into this system's path.
        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'backslashes, as a Bazarr on Windows sends' => [static fn(string $path): string => str_replace('/', chr(92), $path)];
        }
    }

    /**
     * Another spelling of the subtitle's path names the same file, so it is registered once and
     * listed once, however the caller spells it.
     *
     * @param \Closure(string): string $spell
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherSpellings')]
    public function testAnotherSpellingOfThePathIsTheSameSubtitle(\Closure $spell): void
    {
        $arrivals = $this->service(BazarrSubtitleArrivals::class);
        self::assertTrue($arrivals->written($spell($this->subtitle)));
        $files = $this->liveFiles();
        $arrivals->written($this->subtitle);

        self::assertSame($files, $this->liveFiles());
        self::assertSame(1, $this->liveRowsAt($this->subtitle));
        self::assertSame([['bazarr', 'new']], $this->listed());
    }

    /** @return list<string> the path of every live file */
    private function liveFiles(): array
    {
        $result = $this->db->query('SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY id');
        self::assertNotFalse($result);
        $paths = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $paths[] = RowCast::string($row['file_path'] ?? null);
        }

        return $paths;
    }

    /** @return list<array{string, string}> the source and the reason of every New Subtitles row */
    private function listed(): array
    {
        $result = $this->db->query('SELECT source_kind, reason_kind FROM media_new_subtitles ORDER BY id');
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = [RowCast::string($row['source_kind'] ?? null), RowCast::string($row['reason_kind'] ?? null)];
        }

        return $rows;
    }

    private function liveRowsAt(string $path): int
    {
        $statement = $this->db->prepare('SELECT count(*) AS n FROM media_files WHERE file_path = :path AND deleted_at IS NULL');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return RowCast::int(is_array($row) ? $row['n'] ?? null : null);
    }
}
