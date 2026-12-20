<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedCopyReplacer;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedOutputProber;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedProbeTrack;
use App\Tasks\Staging\StagedVideoTracks;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/Staging/StagedVideoTracks.php and src/Tasks/Staging/StagedCopyReplacer.php
 *
 * The tracks a run wrote into a copy that waits in Staged Files are listed with the copy's video,
 * from the row's report and the copy's probe, and an edited copy takes the place of the copy in its
 * row, with the row's size, while the old copy goes. A row a decision took leaves the new copy out.
 */
final class StagedVideoTracksTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private string $dir = '';
    private string $copy = '';

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(V83StagedOutputs::ddl());
        $this->db->exec('ALTER TABLE staged_outputs ADD COLUMN review_reason TEXT');
        $this->db->exec('ALTER TABLE staged_outputs RENAME COLUMN task_id TO task_key');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0)');
        StoredRuns::open($this->db);
        $this->dir = $this->createTemporaryDirectory('staged-video-tracks');
        mkdir($this->dir . '/.tmp');
        $this->copy = $this->dir . '/.tmp/Show S01E01.a1b2.mkv';
        file_put_contents($this->copy, str_repeat('c', 900));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheTracksARunWroteIntoAWaitingCopyAreListedWithItsVideo(): void
    {
        $id = $this->stage();
        // A subtitle file that waits names no subtitle track, so its row is not read as a copy.
        self::assertSucceeded($this->repository()->stage(8, TaskKeys::of(FixSubtitleFiles::class), 41, $this->dir . '/Show S01E01.en.srt', 10, 1, [
            new StagedFile($this->dir . '/.tmp/Show S01E01.en.c3d4.srt', $this->dir . '/Show S01E01.en.srt', StagedFileRole::InPlace),
        ], FileReport::summary('Fixed'), 10));

        $tracks = $this->tracks()->forVideos([41, 42]);

        self::assertSame([41], array_keys($tracks));
        self::assertSame(
            [[$id, 41, $this->dir . '/Show S01E01.mkv', $this->copy, 1, 'Signs', 'en', 'en', 'ass', true, false, 900]],
            array_map(static fn(WaitingVideoTrack $track): array => [$track->stagedId, $track->videoId, $track->videoPath, $track->copyPath, $track->track, $track->title, $track->language, $track->languageCode, $track->format, $track->forced, $track->default, $track->fingerprint->size], $tracks[41]),
        );
        self::assertSame('staged:41:' . $id . ':track:1', $tracks[41][0]->key());
        self::assertCount(1, $this->tracks()->at($this->copy));
        self::assertSame([], $this->tracks()->at($this->dir . '/Show S01E01.mkv'), 'the video in the library is no copy');
    }

    public function testAnEditedCopyTakesThePlaceOfTheCopyInItsRowAndTheOldCopyGoes(): void
    {
        $id = $this->stage();
        $edited = $this->dir . '/.tmp/Show S01E01.e5f6.mkv';
        file_put_contents($edited, str_repeat('e', 950));

        $replaced = $this->replacer()->replace($id, $this->copy, $edited);

        self::assertTrue($replaced->isSuccess(), $replaced->getMessage());
        $row = self::assertSucceeded($this->repository()->find($id));
        self::assertInstanceOf(StagedOutput::class, $row);
        self::assertSame($edited, $row->files[0]->tempPath);
        self::assertSame($this->dir . '/Show S01E01.mkv', $row->files[0]->finalPath);
        self::assertSame(1050, $row->bytes, 'The row grows by the 50 bytes the edit added.');
        self::assertFileDoesNotExist($this->copy);
        self::assertFileExists($edited);
    }

    public function testACopyWhoseRowADecisionTookIsNotKept(): void
    {
        $edited = $this->dir . '/.tmp/Show S01E01.e5f6.mkv';
        file_put_contents($edited, 'edited');

        $replaced = $this->replacer()->replace(99, $this->copy, $edited);

        self::assertTrue($replaced->isFailure());
        self::assertSame(NameMark::fromStars(StagedCopyReplacer::DECIDED), $replaced->getMessage());
        self::assertFileDoesNotExist($edited);
        self::assertFileExists($this->copy);
    }

    private function stage(): int
    {
        $probe = new StagedOutputProbe('Matroska', 60.0, [], [], [
            new StagedProbeTrack(format: 'UTF-8', language: 'en', title: 'English'),
            new StagedProbeTrack(format: 'ASS', language: 'en', title: 'Signs', forced: true),
        ]);
        $report = FileReport::summary('Cleaned 1 subtitle track')->withSubtitleOutputs([new SubtitleOutput(1, 'Subtitle 2, Signs', 1, 'ass', 'ass', true)]);

        return self::assertSucceeded($this->repository()->stage(7, TaskKeys::of(CleanEmbeddedSubtitles::class), 41, $this->dir . '/Show S01E01.mkv', 1000, 1, [
            new StagedFile($this->copy, $this->dir . '/Show S01E01.mkv', StagedFileRole::Replacement, null, null, null, $probe),
        ], $report, 1000));
    }

    private function tracks(): StagedVideoTracks
    {
        return new StagedVideoTracks($this->repository(), new LanguageUtils(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function replacer(): StagedCopyReplacer
    {
        $prober = self::createStub(StagedOutputProber::class);
        $prober->method('probe')->willReturn(new StagedOutputProbe('Matroska', 60.0));

        return new StagedCopyReplacer(
            $this->repository(),
            $prober,
            self::createStub(StagedOutputNotifier::class),
            self::createStub(OutputTempPathProvider::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );
    }

    private function repository(): StagedOutputRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new StagedOutputRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            new TaskRegistry(),
            resultHandler: new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
