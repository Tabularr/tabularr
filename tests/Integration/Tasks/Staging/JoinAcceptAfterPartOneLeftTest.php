<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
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
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\JoinVideoParts;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A held join whose Accept stopped after every move of its install, part 1's move to the trash
 * included, and before the database change, then accepted again from the Staged Files page,
 * through the real container against real files and a migrated database.
 *
 * Part 1's row is still live at a path that holds nothing, so the run keeps that path as its item
 * and looks at the joined file in its place, and Accept makes the database change that is left.
 */
final class JoinAcceptAfterPartOneLeftTest extends ControllerDatabaseTest
{
    private const array PARTS = [
        'Film (1999) - cd1.avi'    => 'part 1',
        'Film (1999) - cd1.en.srt' => 'subtitle 1',
        'Film (1999) - cd1.nfo'    => 'nfo 1',
        'Film (1999) - cd2.avi'    => 'part 2',
        'Film (1999) - cd2.en.srt' => 'subtitle 2',
    ];

    private const string JOINED_BYTES = "\x1A\x45\xDF\xA3joined";

    private string $folder;

    /** @var array<string, int> */
    private array $ids = [];

    #[\Override]
    protected function definitionOverrides(): array
    {
        return [
            LibraryRegistry::class  => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/Movies', 'movie', 1, null, false)]),
            MediaInfoService::class => self::createStub(MediaInfoService::class),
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
            $row = $this->service(LiveFileRegistrar::class)->register($this->folder . '/' . $name, $this->folder);
            $this->ids[$name] = RowCast::int($row['media_file_id'] ?? null);
            self::assertGreaterThan(0, $this->ids[$name]);
        }
    }

    public function testAcceptFinishesAJoinWhosePartOneIsInTheTrash(): void
    {
        $first = $this->folder . '/Film (1999) - cd1.avi';
        $stagedId = $this->stageAndStopAfterPartOneLeft($first);

        $this->accept($first, $stagedId);

        self::assertSame(
            ['Film (1999).en.srt' => 'joined subtitle', 'Film (1999).mkv' => self::JOINED_BYTES, 'Film (1999).nfo' => 'nfo 1'],
            $this->files(),
        );
        self::assertSame(DeleteReason::PROCESSED, $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = ' . $this->ids['Film (1999) - cd1.avi']));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM staged_outputs'));
    }

    /**
     * Stages the join as Join Video Parts holds it, lists the moves of its install as Accept does,
     * and makes every move, part 1's included, as an Accept that stopped before its database change
     * leaves them.
     */
    private function stageAndStopAfterPartOneLeft(string $first): int
    {
        file_put_contents($this->folder . '/.tmp/joined.mkv', self::JOINED_BYTES);
        file_put_contents($this->folder . '/.tmp/joined.srt', 'joined subtitle');
        $files = [
            new StagedFile($this->folder . '/.tmp/joined.srt', $this->folder . '/Film (1999).en.srt', StagedFileRole::JoinedSidecar, OutputKind::Add),
            new StagedFile($this->folder . '/.tmp/joined.mkv', $this->folder . '/Film (1999).mkv', StagedFileRole::Joined, lengthSeconds: 18.0),
        ];
        foreach (['Film (1999) - cd2.avi', 'Film (1999) - cd1.en.srt', 'Film (1999) - cd2.en.srt'] as $name) {
            $path = $this->folder . '/' . $name;
            $trash = $this->service(TrashPathProvider::class)->getTrashFile($path, TrashFolder::of('JoinVideoParts'));
            self::assertTrue($trash->isSuccess(), $trash->getMessage());
            $files[] = new StagedFile($path, $trash->getValue(), StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: (int) filesize($path), sourceMtime: (int) filemtime($path));
        }
        $taskKey = TaskKeys::of(JoinVideoParts::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $repository = $this->service(StagedOutputRepository::class);
        $staged = $repository->stage(1, $taskKey, $this->ids['Film (1999) - cd1.avi'], $first, (int) filesize($first), (int) filemtime($first), $files, FileReport::summary('Joined 2 parts'), 1);
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        // Accept lists the moves while it acts for the task that staged the join, whose trash folder part 1 goes to.
        $prepared = $this->service(RuntimeProcessContext::class)->actingFor(
            'JoinVideoParts',
            fn(): Result => $this->service(StagedInstallPreparer::class)->prepare($files, new TaskRunFile($first)),
        );
        self::assertTrue($prepared->isSuccess(), $prepared->getMessage());
        $files = $prepared->getValue();
        self::assertTrue($repository->replaceFiles($staged->getValue(), $files)->isSuccess());
        self::assertNotNull(array_find($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::ReplacedPart), 'the preparer lists part 1\'s move');

        foreach ($files as $file) {
            if (!is_dir(dirname($file->finalPath))) {
                self::assertTrue(mkdir(dirname($file->finalPath), 0777, true));
            }
            self::assertTrue(rename($file->tempPath, $file->finalPath), basename($file->tempPath));
        }
        self::assertFileDoesNotExist($first);

        return $staged->getValue();
    }

    /** Runs the Accept Staged Output task over the row, as the Staged Files page starts it. */
    private function accept(string $first, int $stagedId): void
    {
        $firstId = $this->ids['Film (1999) - cd1.avi'];
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $firstId, 'path' => $first, 'staged_id' => $stagedId]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$first => new AcceptStagedOutputEntry($firstId, $first, $stagedId)]);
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
}
