<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Restore\RestoreCompletionQueue;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\AcceptStagedOutput;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A replacement that a person accepts in Staged Files is marked as processed for the task that
 * made it, on the file that the accept put in the library, when that task declares
 * `outputIsProcessed`, as a live run with Finished Output set to Install marks it. Otherwise the next run
 * of Remux takes its own accepted output for a new file and remuxes it again.
 */
final class AcceptMarksTheOutputProcessedTest extends ControllerDatabaseTest
{
    private const string REMUXED_BYTES = "\x1A\x45\xDF\xA3remuxed";

    private string $folder;

    private string $original;

    private int $originalId = 0;

    #[\Override]
    protected function definitionOverrides(): array
    {
        $completion = self::createStub(RestoreCompletionQueue::class);
        $completion->method('queue')->willReturn(Result::successWithInt(1));

        return [
            LibraryRegistry::class        => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/Shows', 'series', 1, null, false)]),
            MediaInfoService::class       => self::createStub(MediaInfoService::class),
            RestoreCompletionQueue::class => $completion,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->root . '/Shows/Show (2001)/Season 01';
        mkdir($this->folder . '/.tmp', 0777, true);
        $this->insert('libraries', ['id' => 2, 'name' => 'Shows']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/Shows']);
        $this->original = $this->folder . '/Show - S01E01.mkv';
        file_put_contents($this->original, "\x1A\x45\xDF\xA3original");
        // A file modified a moment ago may still be being written, and defers the run.
        touch($this->original, time() - 86400);
        $row = $this->service(LiveFileRegistrar::class)->register($this->original, $this->root . '/Shows/Show (2001)');
        $this->originalId = RowCast::int($row['media_file_id'] ?? null);
        self::assertGreaterThan(0, $this->originalId);
    }

    public function testAnAcceptedRemuxOutputIsProcessedForRemux(): void
    {
        $remux = TaskKeys::of(Remux::class);

        $this->accept($remux);

        $output = $this->liveIdAt($this->original);
        self::assertNotSame($this->originalId, $output, 'the accepted output has a row of its own');
        self::assertSame(self::REMUXED_BYTES, file_get_contents($this->original));
        self::assertSame(
            [$this->originalId, $output],
            $this->processedFor($remux),
            'both the original and the accepted output are processed for Remux',
        );
    }

    /** A task that does not declare `outputIsProcessed` keeps its mark on the original alone. */
    public function testAnAcceptedOutputOfAnotherTaskMarksOnlyTheOriginal(): void
    {
        $convert = TaskKeys::of(ConvertToMkv::class);

        $this->accept($convert);

        self::assertNotSame($this->originalId, $this->liveIdAt($this->original));
        self::assertSame([$this->originalId], $this->processedFor($convert));
    }

    /** Holds a replacement as the staging task does, then runs the Accept Staged Output task over it. */
    private function accept(string $taskKey): void
    {
        $held = $this->folder . '/.tmp/held.mkv';
        file_put_contents($held, self::REMUXED_BYTES);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $staged = $this->service(StagedOutputRepository::class)->stage(
            1,
            $taskKey,
            $this->originalId,
            $this->original,
            (int) filesize($this->original),
            (int) filemtime($this->original),
            [new StagedFile($held, $this->original, StagedFileRole::Replacement)],
            FileReport::summary('Remuxed'),
            strlen(self::REMUXED_BYTES),
        );
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $this->originalId, 'path' => $this->original, 'staged_id' => $staged->getValue()]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$this->original => new AcceptStagedOutputEntry($this->originalId, $this->original, $staged->getValue())]);
        $this->service(RunOptions::class)->setScriptDefaults(['files' => [$this->original], 'include_extensions' => []]);
        $this->service(BatchProcessorFactory::class)->create($this->service(AcceptStagedOutput::class))->run(2);
    }

    private function liveIdAt(string $path): int
    {
        $statement = $this->db->prepare('SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NULL');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row, 'a live row at ' . $path);

        return RowCast::int($row['id'] ?? null);
    }

    /** @return list<int> The files that are processed for the task, without its rejections, by id. */
    private function processedFor(string $taskKey): array
    {
        $statement = $this->db->prepare("SELECT media_file_id FROM task_processed_files WHERE task_key = :task AND status <> 'rejected' ORDER BY media_file_id");
        self::assertNotFalse($statement);
        $statement->bindValue(':task', $taskKey);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $ids[] = RowCast::int($row['media_file_id'] ?? null);
        }

        return $ids;
    }
}
