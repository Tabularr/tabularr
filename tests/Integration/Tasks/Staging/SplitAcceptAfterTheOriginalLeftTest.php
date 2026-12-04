<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A split installed at once, as Auto-accept Output asks, whose run is stopped after both parts are
 * in the folder and the original is in the trash, while the original's NFO file is still beside the
 * parts, through the real container against real files and a migrated database.
 *
 * The original's row is still live at the path the original left, because the database learns of
 * the install only when it ends. Accept takes the original where it is now, at its trash path, as
 * the run's item, so it sends the NFO file after it, books the split on the original's own row, and
 * leaves the original's copy in the trash. Reject from the same state puts the original and its
 * NFO file back beside no part.
 */
final class SplitAcceptAfterTheOriginalLeftTest extends ControllerDatabaseTest
{
    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    private const string NFO = 'Show - S01E01-E02.nfo';

    private const array PARTS = ['Show - S01E01.mkv' => 'episode 1', 'Show - S01E02.mkv' => 'episode 2'];

    private const int ORIGINAL_MTIME = 1_764_000_000;

    private string $folder;

    private int $originalId = 0;

    private int $nfoId = 0;

    private int $stagedId = 0;

    /** @var list<StagedFile> */
    private array $files = [];

    #[\Override]
    protected function definitionOverrides(): array
    {
        return [
            LibraryRegistry::class  => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/TV', 'tv', 1, null, false)]),
            MediaInfoService::class => self::createStub(MediaInfoService::class),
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
        $original = $this->folder . '/' . self::ORIGINAL;
        $nfo = $this->folder . '/' . self::NFO;
        file_put_contents($original, 'both episodes');
        file_put_contents($nfo, '<episodedetails/>');
        // A file modified a moment ago may still be being written, and defers the run.
        touch($original, self::ORIGINAL_MTIME);
        touch($nfo, self::ORIGINAL_MTIME);
        $registrar = $this->service(LiveFileRegistrar::class);
        $this->originalId = RowCast::int($registrar->register($original, $this->root . '/TV/Show')['media_file_id'] ?? null);
        $this->nfoId = RowCast::int($registrar->register($nfo, $this->root . '/TV/Show')['media_file_id'] ?? null);
        self::assertGreaterThan(0, $this->originalId);
        self::assertGreaterThan(0, $this->nfoId);

        $index = 0;
        foreach (self::PARTS as $name => $bytes) {
            $temp = $this->folder . '/.tmp/part' . ++$index . '.mkv';
            file_put_contents($temp, $bytes);
            $this->files[] = new StagedFile($temp, $this->folder . '/' . $name, StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 60.0);
        }
        $trash = $this->service(TrashPathProvider::class);
        $originalTrash = $trash->getTrashFile($original, TrashFolder::of('SplitMultiEpisodeFile'));
        $nfoTrash = $trash->getTrashFile($nfo, TrashFolder::of('SplitMultiEpisodeFile'));
        self::assertTrue($originalTrash->isSuccess() && $nfoTrash->isSuccess());
        $this->files[] = new StagedFile($original, $originalTrash->getValue(), StagedFileRole::Archive, OutputKind::Trash);
        $this->files[] = new StagedFile($nfo, $nfoTrash->getValue(), StagedFileRole::Archive, OutputKind::TrashConsumed);

        // The split's own run, which records the split before its install.
        $this->insert('jobs', ['id' => 1, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'status' => 'running']);
        putenv('TASK_JOB_ID=1');
        putenv('TASK_ID=' . TaskKeys::of(SplitMultiEpisodeFile::class));
        $item = new TaskRunFile($original);
        $item->setDbIdentityResolver(fn(): array => ['media_file_id' => $this->originalId, 'media_entry_ids' => [], 'library_id' => 2, 'title_path' => $this->root . '/TV/Show']);
        $recorded = $this->service(StagedOutputHolder::class)->recordBeforeInstall($this->files, $item, FileReport::summary('Split into 2 parts'));
        putenv('TASK_JOB_ID');
        putenv('TASK_ID');
        self::assertNotNull($recorded);
        $this->stagedId = $recorded;

        // The run is stopped after both parts are in the folder and the original is in the trash,
        // before its NFO file follows it. A move keeps the original's time.
        self::assertTrue(rename($this->files[0]->tempPath, $this->files[0]->finalPath));
        self::assertTrue(rename($this->files[1]->tempPath, $this->files[1]->finalPath));
        self::assertTrue(is_dir(dirname($this->files[2]->finalPath)) || mkdir(dirname($this->files[2]->finalPath), 0777, true));
        self::assertTrue(rename($original, $this->files[2]->finalPath));
        $this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = 1");
    }

    /**
     * Accept sends the NFO file after the original, leaves the original in the trash where Reject
     * and Restore find it, ends the original's own row as a file in the trash with that path, and
     * gives each part a live row.
     */
    public function testAcceptFinishesTheSplitOnTheOriginalsOwnRow(): void
    {
        $this->accept();

        self::assertSame(self::PARTS, $this->files());
        self::assertSame('both episodes', (string) @file_get_contents($this->files[2]->finalPath), 'the original stays whole in the trash');
        self::assertSame(self::ORIGINAL_MTIME, filemtime($this->files[2]->finalPath));
        self::assertSame('<episodedetails/>', (string) @file_get_contents($this->files[3]->finalPath), 'the NFO file followed the original');
        self::assertSame(
            ['deleted_reason' => DeleteReason::TRASHED, 'trashed_path' => $this->files[2]->finalPath],
            $this->db->querySingle(
                'SELECT f.deleted_reason, t.trashed_path FROM media_files f LEFT JOIN media_file_trash_entries t ON t.media_file_id = f.id WHERE f.id = ' . $this->originalId,
                true,
            ),
        );
        self::assertNotNull($this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->nfoId), 'the NFO file\'s row is no longer live');
        foreach (array_keys(self::PARTS) as $name) {
            self::assertSame(1, (int) $this->db->querySingle(
                "SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($this->folder . '/' . $name) . "'",
            ), $name . ' has a live row');
        }
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
        self::assertSame('evaluated', $this->runFileStatus(), 'the item of the run is the row of the original');
    }

    /** Accept also finishes a split whose NFO file had followed the original, which left only the record to make. */
    public function testAcceptFinishesASplitWhoseFilesAreAllInPlace(): void
    {
        self::assertTrue(rename($this->files[3]->tempPath, $this->files[3]->finalPath));

        $this->accept();

        self::assertSame(self::PARTS, $this->files());
        self::assertSame(DeleteReason::TRASHED, $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->originalId));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
    }

    /**
     * A copy in the trash that is not the original as the split read it, here because its size
     * changed, is not taken as the original, so Accept fails the original's row with the reason,
     * moves nothing, and leaves the row, so Reject still has everything to put back.
     */
    public function testAcceptLeavesATrashCopyThatChangedAlone(): void
    {
        file_put_contents($this->files[2]->finalPath, 'another file');
        touch($this->files[2]->finalPath, self::ORIGINAL_MTIME);

        $this->accept();

        $expected = self::PARTS + [self::NFO => '<episodedetails/>'];
        ksort($expected);
        self::assertSame($expected, $this->files());
        self::assertNull($this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->originalId));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
        self::assertSame([1, 0], [$this->service(ProcessState::class)->getTotalFailed(), $this->service(ProcessState::class)->getTotalChanged()], 'the run took the original and refused it');
    }

    /** Reject from the same state puts the original and its NFO file back and takes the parts out. */
    public function testRejectPutsTheOriginalBack(): void
    {
        $rejected = $this->service(StagedOutputDecisions::class)->reject([$this->stagedId], false);

        self::assertTrue($rejected->isSuccess(), $rejected->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes', self::NFO => '<episodedetails/>'], $this->files());
        self::assertSame(self::ORIGINAL_MTIME, filemtime($this->folder . '/' . self::ORIGINAL));
        self::assertNull($this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->originalId));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
    }

    /** Runs the Accept Staged Output task over the row, as the Staged Files page starts it. */
    private function accept(): void
    {
        $original = $this->folder . '/' . self::ORIGINAL;
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $this->originalId, 'path' => $original, 'staged_id' => $this->stagedId]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$original => new AcceptStagedOutputEntry($this->originalId, $original, $this->stagedId)]);
        $this->service(RunOptions::class)->setScriptDefaults(['files' => [$original], 'include_extensions' => []]);
        $this->service(BatchProcessorFactory::class)->create($this->service(AcceptStagedOutput::class))->run(2);
    }

    /** The status the Accept run gave the original's own row, or null when the run had no such item. */
    private function runFileStatus(): ?string
    {
        $status = $this->db->querySingle('SELECT status FROM runtime.job_files WHERE job_id = 2 AND media_file_id = ' . $this->originalId);

        return is_string($status) ? $status : null;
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
}
