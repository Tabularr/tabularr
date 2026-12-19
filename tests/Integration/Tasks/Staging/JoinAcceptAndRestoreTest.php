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
use App\Tasks\User\Manage\JoinVideoParts;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Accepts a held join and restores it through the real container: the Accept Staged Output run
 * with its claim, install, reconcile, and history writes, then a Restore of each file that went
 * into the join, against real files and a migrated database.
 */
final class JoinAcceptAndRestoreTest extends ControllerDatabaseTest
{
    private const array PARTS = [
        'Film (1999) - cd1.avi'    => 'part 1',
        'Film (1999) - cd1.en.srt' => 'subtitle 1',
        'Film (1999) - cd1.nfo'    => 'nfo 1',
        'Film (1999) - cd2.avi'    => 'part 2',
        'Film (1999) - cd2.en.srt' => 'subtitle 2',
        'Film (1999) - cd2.nfo'    => 'nfo 2',
    ];

    /** The files a Restore brings back. The `.nfo` of part 1 follows it, and that of part 2 never left. */
    private const array JOINED = ['Film (1999) - cd1.avi', 'Film (1999) - cd1.en.srt', 'Film (1999) - cd2.avi', 'Film (1999) - cd2.en.srt'];

    private const string JOINED_BYTES = "\x1A\x45\xDF\xA3joined";

    private string $folder;

    /** @var array<string, int> */
    private array $ids = [];

    #[\Override]
    protected function definitionOverrides(): array
    {
        $completion = self::createStub(RestoreCompletionQueue::class);
        $completion->method('queue')->willReturn(Result::successWithInt(1));

        return [
            LibraryRegistry::class        => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/Movies', 'movie', 1, null, false)]),
            MediaInfoService::class       => self::createStub(MediaInfoService::class),
            RestoreCompletionQueue::class => $completion,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->root . '/Movies/Film (1999)';
        mkdir($this->folder . '/.tmp', 0777, true);
        $this->insert('libraries', ['id' => 2, 'name' => 'Movies']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/Movies']);
        foreach (self::PARTS as $name => $text) {
            file_put_contents($this->folder . '/' . $name, $text);
            // A file modified a moment ago may still be being written, and defers the run.
            touch($this->folder . '/' . $name, time() - 86400);
        }
        foreach (array_keys(self::PARTS) as $name) {
            $row = $this->service(LiveFileRegistrar::class)->register($this->folder . '/' . $name, $this->folder);
            $this->ids[$name] = RowCast::int($row['media_file_id'] ?? null);
            self::assertGreaterThan(0, $this->ids[$name]);
        }
        $this->accept();
    }

    public function testAcceptPutsTheJoinedFileInPlaceOfThePartsAndTheirSubtitles(): void
    {
        self::assertSame(
            [
                'Film (1999) - cd2.nfo' => 'nfo 2',
                'Film (1999).en.srt'    => 'joined subtitle',
                'Film (1999).mkv'       => self::JOINED_BYTES,
                'Film (1999).nfo'       => 'nfo 1',
            ],
            $this->files(),
        );
        self::assertSame(
            [DeleteReason::PROCESSED, DeleteReason::JOINED, DeleteReason::JOINED, DeleteReason::JOINED],
            array_map(fn(string $name): mixed => $this->row($this->ids[$name])['deleted_reason'], self::JOINED),
        );
    }

    /**
     * The joined file is the next version of part 1, so it continues part 1's line, while part 2's
     * line ends with its file, removed as joined, and no other file continues it. The joined subtitle
     * has a line of its own that names the joined file's line, and the check of part 2's subtitle
     * stays on part 2's line, as row 750 5 A of the design keeps it.
     */
    public function testTheJoinedFileContinuesPartOnesLineAndPartTwosLineEnds(): void
    {
        $partOne = RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $this->ids['Film (1999) - cd1.avi']));
        $partTwo = RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $this->ids['Film (1999) - cd2.avi']));
        $joined = RowCast::int($this->db->querySingle("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND filename = 'Film (1999).mkv'"));
        $subtitle = RowCast::int($this->db->querySingle("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND filename = 'Film (1999).en.srt'"));

        self::assertNotSame($partOne, $partTwo);
        self::assertSame($partOne, $joined, 'The joined file continues part 1\'s line.');
        self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND media_item_id = ' . $partTwo)), 'No live file continues part 2\'s line.');
        self::assertSame(DeleteReason::JOINED, $this->row($this->ids['Film (1999) - cd2.avi'])['deleted_reason']);
        self::assertNotSame($joined, $subtitle, 'The joined subtitle is on a line of its own.');
        self::assertSame($joined, RowCast::int($this->db->querySingle('SELECT video_item_id FROM media_items WHERE id = ' . $subtitle)), 'The joined subtitle goes with the joined file.');
    }

    /**
     * @param list<int> $order
     */
    #[DataProvider('restoreOrders')]
    public function testRestoringEveryPartLeavesTheFolderAndTheLibraryAsTheyWere(array $order): void
    {
        foreach ($order as $index) {
            $name = self::JOINED[$index];
            $restored = $this->service(FileRestoreService::class)->restore($this->ids[$name], TrashFolder::of('FileRestoreSystemTask'));
            self::assertTrue($restored->isSuccess(), $name . ': ' . $restored->getMessage());
        }

        self::assertSame(self::PARTS, $this->files());
        self::assertSame(array_keys(self::PARTS), $this->liveNames());
        foreach (self::JOINED as $name) {
            self::assertNull($this->row($this->ids[$name])['deleted_at'], $name . ' is the row it was');
        }
        self::assertSame(
            ['Film (1999).en.srt' => DeleteReason::ROLLED_BACK, 'Film (1999).mkv' => DeleteReason::ROLLED_BACK, 'Film (1999).nfo' => DeleteReason::RENAMED],
            $this->deletedReasons(),
            'The joined file and its subtitle can be put back in turn.',
        );
    }

    /** @return iterable<string, array{list<int>}> */
    public static function restoreOrders(): iterable
    {
        yield 'the parts, then their subtitles' => [[0, 2, 1, 3]];
        yield 'the subtitles first' => [[1, 3, 0, 2]];
        yield 'the last part first' => [[3, 2, 1, 0]];
    }

    /**
     * A subtitle of part 1 whose restore cannot read the row of the joined subtitle stays in the
     * trash, because putting it back without setting the joined one aside would leave two
     * subtitles of one language beside the video.
     */
    public function testASubtitleWhoseReadOfTheJoinedSubtitleFailsStaysInTheTrash(): void
    {
        $joinedId = (int) $this->db->querySingle("SELECT id FROM media_files WHERE deleted_at IS NULL AND filename = 'Film (1999).en.srt'");
        $item = (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $joinedId);
        // A row of the joined subtitle's item that cannot be read fails the read of a live file at
        // its path.
        self::assertTrue($this->db->exec('ALTER TABLE media_entry_items RENAME TO answering_entry_items'));
        self::assertTrue($this->db->exec('CREATE VIEW media_entry_items AS SELECT ' . $item . ' AS media_item_id, 0 AS media_entry_id, abs(-9223372036854775808) AS position'));
        $before = $this->files();

        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd1.en.srt'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, $before], [$restored->isFailure(), $this->files()], $restored->getMessage());
    }

    /** Part 2 leaves the joined file alone, because part 1 is what the joined file replaced. */
    public function testRestoringALaterPartAloneKeepsTheJoinedFile(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd2.avi'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(
            ['Film (1999) - cd2.avi', 'Film (1999) - cd2.nfo', 'Film (1999).en.srt', 'Film (1999).mkv', 'Film (1999).nfo'],
            array_keys($this->files()),
        );
    }

    /** The join renamed no file to this name, so it is not given to part 1. */
    public function testASidecarAddedAfterTheJoinIsNotRenamed(): void
    {
        file_put_contents($this->folder . '/Film (1999).es.srt', 'later');
        self::assertNotNull($this->service(LiveFileRegistrar::class)->register($this->folder . '/Film (1999).es.srt', $this->folder));

        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd1.avi'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame('later', $this->files()['Film (1999).es.srt'] ?? null);
        self::assertSame('nfo 1', $this->files()['Film (1999) - cd1.nfo'] ?? null);
    }

    /** A subtitle saved under the joined name later is the user's own, so it is not set aside. */
    public function testASubtitleSavedLaterUnderTheJoinedNameStays(): void
    {
        $this->db->exec("UPDATE media_files SET created_at = datetime(created_at, '-1 day')");
        $joined = $this->folder . '/Film (1999).en.srt';
        file_put_contents($joined, 'mine');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-01 00:00:00', deleted_reason = 'rolled_back' WHERE file_path = '" . \SQLite3::escapeString($joined) . "'");
        self::assertNotNull($this->service(LiveFileRegistrar::class)->register($joined, $this->folder));

        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd1.en.srt'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame('mine', $this->files()['Film (1999).en.srt'] ?? null);
    }

    /** The sidecars of another video whose name starts with the joined name are its own. */
    public function testTheSidecarsOfAVideoOfALongerNameStay(): void
    {
        foreach (['Film (1999) - extended.mkv', 'Film (1999) - extended.nfo'] as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
            self::assertNotNull($this->service(LiveFileRegistrar::class)->register($this->folder . '/' . $name, $this->folder));
        }

        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd1.avi'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame('Film (1999) - extended.nfo', $this->files()['Film (1999) - extended.nfo'] ?? null);
        self::assertSame('nfo 1', $this->files()['Film (1999) - cd1.nfo'] ?? null);
    }

    /**
     * A restore is undone the same way, so the joined file takes the `.nfo` along again, and its
     * subtitle, which the restore set aside with it, comes back from the trash with it.
     */
    public function testTheJoinedFileAndItsSubtitleCanBePutBack(): void
    {
        $restore = $this->service(FileRestoreService::class);
        foreach (self::JOINED as $name) {
            self::assertTrue($restore->restore($this->ids[$name], TrashFolder::of('FileRestoreSystemTask'))->isSuccess());
        }

        $put = $restore->restore($this->deletedId('Film (1999).mkv'), TrashFolder::of('FileRestoreSystemTask'));
        self::assertTrue($put->isSuccess(), $put->getMessage());
        self::assertSame('The subtitle file Film (1999).en.srt came back from the trash with it.', $put->getValue()['subtitles'] ?? null);

        self::assertSame(
            ['Film (1999) - cd2.avi', 'Film (1999) - cd2.en.srt', 'Film (1999) - cd2.nfo', 'Film (1999).en.srt', 'Film (1999).mkv', 'Film (1999).nfo'],
            array_keys($this->files()),
        );
        self::assertSame(array_keys($this->files()), $this->liveNames());
    }

    /** A name another file took since the join is left to that file. */
    public function testASidecarWhoseOldNameIsTakenStays(): void
    {
        file_put_contents($this->folder . '/Film (1999) - cd1.nfo', 'taken');

        $restored = $this->service(FileRestoreService::class)->restore($this->ids['Film (1999) - cd1.avi'], TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(['taken', 'nfo 1'], [$this->files()['Film (1999) - cd1.nfo'] ?? null, $this->files()['Film (1999).nfo'] ?? null]);
    }

    /** Holds the joined file as the task does, then runs the Accept Staged Output task over it. */
    private function accept(): void
    {
        file_put_contents($this->folder . '/.tmp/joined.mkv', self::JOINED_BYTES);
        file_put_contents($this->folder . '/.tmp/joined.srt', 'joined subtitle');
        $files = [
            new StagedFile($this->folder . '/.tmp/joined.srt', $this->folder . '/Film (1999).en.srt', StagedFileRole::JoinedSidecar, OutputKind::Add),
            new StagedFile($this->folder . '/.tmp/joined.mkv', $this->folder . '/Film (1999).mkv', StagedFileRole::Joined, lengthSeconds: 18.0),
        ];
        foreach (['Film (1999) - cd2.avi', 'Film (1999) - cd1.en.srt', 'Film (1999) - cd2.en.srt'] as $name) {
            $path = $this->folder . '/' . $name;
            $trash = $this->service(TrashPathProvider::class)->getTrashFile($path, TrashFolder::of('MoveToTrash'));
            self::assertTrue($trash->isSuccess(), $trash->getMessage());
            $files[] = new StagedFile($path, $trash->getValue(), StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: (int) filesize($path), sourceMtime: (int) filemtime($path));
        }
        $taskKey = TaskKeys::of(JoinVideoParts::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $first = $this->folder . '/Film (1999) - cd1.avi';
        $firstId = $this->ids['Film (1999) - cd1.avi'];
        $staged = $this->service(StagedOutputRepository::class)
            ->stage(1, $taskKey, $firstId, $first, (int) filesize($first), (int) filemtime($first), $files, FileReport::summary('Joined 2 parts'), 1);
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $firstId, 'path' => $first, 'staged_id' => $staged->getValue()]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$first => new AcceptStagedOutputEntry($firstId, $first, $staged->getValue())]);
        $this->service(RunOptions::class)->setScriptDefaults(['files' => [$first], 'include_extensions' => []]);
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

    /** @return array<array-key, mixed> */
    private function row(int $id): array
    {
        foreach ($this->rows() as $row) {
            if (RowCast::int($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        self::fail('No row ' . $id);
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

    /** @return list<array<array-key, mixed>> The rows of the film's folder. */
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
