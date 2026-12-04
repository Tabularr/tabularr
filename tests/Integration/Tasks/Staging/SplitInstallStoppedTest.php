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
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A split installed at once, as Auto-accept Output asks, whose run is stopped after its first part
 * is in the folder and before the original goes to the trash, through the real container against
 * real files and a migrated database.
 *
 * The run recorded the split in Staged Files before it moved anything, so the row is there after
 * the stop. While the run still works, Accept and Reject leave the row alone, because its install
 * may be moving the files. Once the run has ended, Accept puts the rest in place: the part already
 * in the folder counts as done, the second part follows, and the original goes to the trash, and
 * Reject takes the part back out of the folder, so the folder holds the original alone again.
 */
final class SplitInstallStoppedTest extends ControllerDatabaseTest
{
    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    private const array PARTS = ['Show - S01E01.mkv' => 'episode 1', 'Show - S01E02.mkv' => 'episode 2'];

    private string $folder;

    private int $originalId = 0;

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
        file_put_contents($original, 'both episodes');
        // A file modified a moment ago may still be being written, and defers the run.
        touch($original, time() - 86400);
        $row = $this->service(LiveFileRegistrar::class)->register($original, $this->root . '/TV/Show');
        $this->originalId = RowCast::int($row['media_file_id'] ?? null);
        self::assertGreaterThan(0, $this->originalId);

        $index = 0;
        foreach (self::PARTS as $name => $bytes) {
            $temp = $this->folder . '/.tmp/part' . ++$index . '.mkv';
            file_put_contents($temp, $bytes);
            $this->files[] = new StagedFile($temp, $this->folder . '/' . $name, StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 60.0);
        }
        $trash = $this->service(TrashPathProvider::class)->getTrashFile($original, TrashFolder::of('MoveToTrash'));
        self::assertTrue($trash->isSuccess(), $trash->getMessage());
        $this->files[] = new StagedFile($original, $trash->getValue(), StagedFileRole::Archive, OutputKind::Trash);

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

        // The run is stopped once the first part is in the folder.
        self::assertTrue(rename($this->files[0]->tempPath, $this->files[0]->finalPath));
    }

    public function testTheStoppedSplitWaitsInStagedFilesAndSaysWhy(): void
    {
        $row = $this->db->querySingle('SELECT media_file_id, source_path, review_reason FROM staged_outputs WHERE id = ' . $this->stagedId, true);

        self::assertSame(
            ['media_file_id' => $this->originalId, 'source_path' => $this->folder . '/' . self::ORIGINAL, 'review_reason' => StagedOutputRepository::INSTALL_UNFINISHED],
            $row,
        );
    }

    /** While the run that installs it still works, Accept and Reject leave the row alone. */
    public function testAcceptAndRejectLeaveTheRowWhileItsRunWorks(): void
    {
        $decisions = $this->service(StagedOutputDecisions::class);

        $accepted = $decisions->accept([$this->stagedId]);
        $rejected = $decisions->reject([$this->stagedId], false);

        self::assertSame([$this->stagedId => true], $this->service(StagedOutputRepository::class)->idsBeingAccepted()->getValue());
        self::assertSame('These outputs are already being accepted.', $accepted->getMessage());
        self::assertTrue($rejected->isFailure());
        self::assertFileExists($this->files[1]->tempPath, 'the part not yet placed is still there');
    }

    public function testAcceptPutsTheRestInPlaceOnceTheRunHasEnded(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = 1");
        self::assertSame([], $this->service(StagedOutputRepository::class)->idsBeingAccepted()->getValue());

        $this->accept();

        self::assertSame(self::PARTS, $this->files());
        self::assertSame('both episodes', (string) @file_get_contents($this->files[2]->finalPath), 'the original is whole in the trash');
        self::assertSame(DeleteReason::TRASHED, $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->originalId));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
    }

    /**
     * Once the run has ended, Reject takes the part already in the folder back out with the part
     * still waiting, so the folder holds the original alone, as it did before the split, and the
     * original's row stays live.
     */
    public function testRejectPutsTheFolderBackOnceTheRunHasEnded(): void
    {
        $this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = 1");

        $rejected = $this->service(StagedOutputDecisions::class)->reject([$this->stagedId], false);

        self::assertTrue($rejected->isSuccess(), $rejected->getMessage());
        self::assertSame([self::ORIGINAL => 'both episodes'], $this->files());
        self::assertNull($this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->originalId));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
    }

    /** Runs the Accept Staged Output task over the row. */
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
