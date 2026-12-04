<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\Restore\FileRestoreService;
use App\Library\Restore\RestoreCompletionQueue;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Web\Repositories\FileHistoryRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Accepts a held split and restores its original through the real container: the Accept Staged
 * Output run with its install, reconcile, and history writes, then a Restore of the original,
 * against real files and a migrated database. The parts go to the trash, as the joined file does
 * when part 1 of a join is restored, so the episodes are not in the folder twice.
 */
final class SplitAcceptAndRestoreTest extends ControllerDatabaseTest
{
    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    private const array PARTS = ['Show - S01E01.mkv' => 'episode 1', 'Show - S01E02.mkv' => 'episode 2'];

    private string $folder;

    private int $originalId = 0;

    #[\Override]
    protected function definitionOverrides(): array
    {
        $completion = self::createStub(RestoreCompletionQueue::class);
        $completion->method('queue')->willReturn(Result::successWithInt(1));

        return [
            LibraryRegistry::class        => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/TV', 'tv', 1, null, false)]),
            MediaInfoService::class       => self::createStub(MediaInfoService::class),
            RestoreCompletionQueue::class => $completion,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->root . '/TV/Show/Season 01';
        mkdir($this->folder . '/.tmp', 0777, true);
        $this->insert('libraries', ['id' => 2, 'name' => 'TV']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/TV']);
        file_put_contents($this->folder . '/' . self::ORIGINAL, 'both episodes');
        // A file modified a moment ago may still be being written, and defers the run.
        touch($this->folder . '/' . self::ORIGINAL, time() - 86400);
        $row = $this->service(LiveFileRegistrar::class)->register($this->folder . '/' . self::ORIGINAL, $this->root . '/TV/Show');
        $this->originalId = RowCast::int($row['media_file_id'] ?? null);
        self::assertGreaterThan(0, $this->originalId);
        $this->accept();
    }

    public function testAcceptPutsThePartsInPlaceOfTheOriginal(): void
    {
        self::assertSame(self::PARTS, $this->files());
        self::assertSame(array_keys(self::PARTS), $this->liveNames());
    }

    /**
     * A part was written a moment ago, by Tabularr, so a task that follows reads it as finished
     * rather than as a file another program may still be writing. Upload Files and Upload
     * Subtitles place their files the same way.
     */
    public function testAPartJustPlacedIsTabularrsOwnFinishedWrite(): void
    {
        foreach (array_keys(self::PARTS) as $name) {
            $path = $this->folder . '/' . $name;
            self::assertGreaterThan(time() - 60, (int) filemtime($path), $name . ' was written just now');
            self::assertSame(
                ['file_size' => (int) filesize($path), 'file_mtime' => (int) filemtime($path)],
                $this->service(MediaFileRepository::class)->findProducedFingerprintByPath($path)->getValue(),
                $name,
            );
            self::assertFalse($this->service(MtimeRecencyProbe::class)->probe($path)->isInUse(), $name);
        }
    }

    public function testRestoringTheOriginalMovesThePartsToTheTrash(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes'], $this->files());
        self::assertSame([self::ORIGINAL], $this->liveNames());
        self::assertSame(
            ['Show - S01E01.mkv' => DeleteReason::ROLLED_BACK, 'Show - S01E02.mkv' => DeleteReason::ROLLED_BACK],
            $this->deletedReasons(),
        );
        foreach (array_keys(self::PARTS) as $name) {
            $trashed = $this->trashedPathOf($name);
            self::assertNotSame('', $trashed, $name . ' records where it went');
            self::assertSame(self::PARTS[$name], (string) @file_get_contents($trashed), $name . ' is whole in the trash');
        }
    }

    /**
     * The records a split and the placing of its parts leave are for Restore and the file use
     * check, so File History shows the runs' own rows and no second row for the same split.
     */
    public function testFileHistoryShowsNoSecondRowForTheSplit(): void
    {
        $history = $this->service(FileHistoryRepository::class)->fetchFileHistoryByMediaFileId($this->originalId);

        self::assertTrue($history->isSuccess(), $history->getMessage());
        $kinds = array_map(static fn(array $row): string => $row['result_status'], $history->getValue()['task_rows']);
        self::assertNotContains('split', $kinds);
        self::assertNotContains('added', $kinds);
        self::assertNotSame([], $kinds, 'The runs that split and accepted the file still have their rows.');
    }

    /** A part a person renamed since the split is still the episode the split made, so it goes too. */
    public function testAPartRenamedSinceTheSplitGoesToo(): void
    {
        $restore = $this->service(FileRestoreService::class);
        $renamed = $this->folder . '/Show - S01E02 - Second.mkv';
        rename($this->folder . '/Show - S01E02.mkv', $renamed);
        $this->db->exec("UPDATE media_files SET file_path = '" . \SQLite3::escapeString($renamed) . "', filename = 'Show - S01E02 - Second.mkv' WHERE filename = 'Show - S01E02.mkv'");

        $restored = $restore->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes'], $this->files());
    }

    /**
     * A part replaced outside Tabularr, as a media manager replaces an episode with a better
     * release at the same name, is read by the next scan as a changed file: its row is closed as
     * changed and a new row lists the new file, with no event between them. The new file is still
     * the episode the split made, so it goes to the trash too, and the folder holds the original
     * alone again.
     */
    public function testAPartReplacedOutsideTabularrGoesToo(): void
    {
        $part = $this->folder . '/Show - S01E01.mkv';
        file_put_contents($part, 'a better release of episode 1');
        touch($part, time() - 3600);
        $partId = $this->liveId('Show - S01E01.mkv');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-30 10:00:00', deleted_reason = '" . DeleteReason::CHANGED . "' WHERE id = " . $partId);
        $row = $this->service(LiveFileRegistrar::class)->register($part, $this->root . '/TV/Show');
        self::assertGreaterThan($partId, RowCast::int($row['media_file_id'] ?? null), 'the scan lists the new file under a new row');

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes'], $this->files());
        self::assertSame([self::ORIGINAL], $this->liveNames());
        self::assertSame('a better release of episode 1', (string) @file_get_contents($this->trashedPathOf('Show - S01E01.mkv')), 'the new release is whole in the trash');
    }

    /** A part a person already removed leaves nothing to move, and the original still comes back. */
    public function testAPartThatIsGoneStillLetsTheOriginalBack(): void
    {
        unlink($this->folder . '/Show - S01E01.mkv');

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes'], $this->files());
    }

    /** The restored original can be split again by putting a part back, which restores that part alone. */
    public function testAPartCanBePutBackAfterTheRestore(): void
    {
        $restore = $this->service(FileRestoreService::class);
        self::assertTrue($restore->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        $put = $restore->restore($this->deletedId('Show - S01E01.mkv'), TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($put->isSuccess(), $put->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes', 'Show - S01E01.mkv' => 'episode 1'], $this->files());
    }

    /** Holds the split as the task does, then runs the Accept Staged Output task over it. */
    private function accept(): void
    {
        $original = $this->folder . '/' . self::ORIGINAL;
        $files = [];
        $index = 0;
        foreach (self::PARTS as $name => $bytes) {
            $temp = $this->folder . '/.tmp/part' . ++$index . '.mkv';
            file_put_contents($temp, $bytes);
            $files[] = new StagedFile($temp, $this->folder . '/' . $name, StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 60.0);
        }
        $trash = $this->service(TrashPathProvider::class)->getTrashFile($original, TrashFolder::of('MoveToTrash'));
        self::assertTrue($trash->isSuccess(), $trash->getMessage());
        $files[] = new StagedFile($original, $trash->getValue(), StagedFileRole::Archive, OutputKind::Trash);

        $taskKey = TaskKeys::of(SplitMultiEpisodeFile::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $staged = $this->service(StagedOutputRepository::class)
            ->stage(1, $taskKey, $this->originalId, $original, (int) filesize($original), (int) filemtime($original), $files, FileReport::summary('Split into 2 parts'), 1);
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $this->originalId, 'path' => $original, 'staged_id' => $staged->getValue()]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$original => new AcceptStagedOutputEntry($this->originalId, $original, $staged->getValue())]);
        $this->service(RunOptions::class)->setScriptDefaults(['files' => [$original], 'include_extensions' => []]);
        $this->service(BatchProcessorFactory::class)->create($this->service(AcceptStagedOutput::class))->run(2);
    }

    /** @return array<string, string> Each file of the folder by name, with what it holds. */
    private function files(): array
    {
        $files = [];
        foreach (scandir($this->folder) ?: [] as $name) {
            if (is_file($this->folder . '/' . $name)) {
                $files[$name] = (string) file_get_contents($this->folder . '/' . $name);
            }
        }
        ksort($files);

        return $files;
    }

    /** @return list<string> */
    private function liveNames(): array
    {
        $names = [];
        foreach ($this->rows() as $row) {
            if ($row['deleted_at'] === null) {
                $names[] = RowCast::string($row['filename'] ?? null);
            }
        }
        sort($names);

        return $names;
    }

    /** @return array<string, string> The reason of each deleted row that no file of its name is live beside. */
    private function deletedReasons(): array
    {
        $live = $this->liveNames();
        $reasons = [];
        foreach ($this->rows() as $row) {
            $name = RowCast::string($row['filename'] ?? null);
            if ($row['deleted_at'] !== null && !in_array($name, $live, true)) {
                $reasons[$name] = RowCast::string($row['deleted_reason'] ?? null);
            }
        }
        ksort($reasons);

        return $reasons;
    }

    /** The trash path the newest deleted row of this name records. */
    private function trashedPathOf(string $name): string
    {
        $id = $this->deletedId($name);
        $path = $this->db->querySingle('SELECT trashed_path FROM media_file_trash_entries WHERE media_file_id = ' . $id);

        return is_string($path) ? $path : '';
    }

    /** The id of the live row of this name. */
    private function liveId(string $name): int
    {
        foreach ($this->rows() as $row) {
            if ($row['deleted_at'] === null && ($row['filename'] ?? null) === $name) {
                return RowCast::int($row['id'] ?? null);
            }
        }

        return 0;
    }

    /** The id of the newest deleted row of this name. */
    private function deletedId(string $name): int
    {
        $id = 0;
        foreach ($this->rows() as $row) {
            if ($row['deleted_at'] !== null && ($row['filename'] ?? null) === $name) {
                $id = RowCast::int($row['id'] ?? null);
            }
        }

        return $id;
    }

    /** @return list<array<array-key, mixed>> The rows of the season's folder. */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT id, file_path, filename, deleted_at, deleted_reason FROM media_files ORDER BY id');
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            if (dirname(PathNormalizer::normalize(RowCast::string($row['file_path'] ?? null))) === $this->folder) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
