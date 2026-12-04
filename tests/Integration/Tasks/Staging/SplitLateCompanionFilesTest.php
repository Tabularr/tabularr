<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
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
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A split waits in Staged Files, and meanwhile a media manager writes an NFO file named after the
 * original and Jellyfin writes the original's `.trickplay` folder. Accept lists the files named
 * after the original again, so these go to the trash with it, and Restore of the original brings
 * them back with it. A `.trickplay` folder named after another video stays where it is.
 */
final class SplitLateCompanionFilesTest extends ControllerDatabaseTest
{
    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    private const array PARTS = ['Show - S01E01.mkv' => 'episode 1', 'Show - S01E02.mkv' => 'episode 2'];

    /** What arrives while the split waits, by its path below the season's folder. */
    private const array LATE = [
        'Show - S01E01-E02.nfo'                        => 'nfo of both episodes',
        'Show - S01E01-E02.trickplay/320 - 10x10/0.jpg' => 'tile of both episodes',
    ];

    private const string OTHER_TRICKPLAY = 'Show - S01E01-E02 extra.trickplay/0.jpg';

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

    public function testAcceptSendsWhatArrivedWhileTheSplitWaitedToTheTrash(): void
    {
        self::assertSame([self::OTHER_TRICKPLAY => 'tile of another video', ...self::PARTS], $this->files());
    }

    public function testRestoreBringsWhatArrivedWhileTheSplitWaitedBack(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([self::OTHER_TRICKPLAY => 'tile of another video', self::ORIGINAL => 'both episodes', ...self::LATE], $this->files());
        self::assertSame(
            'The files named after it, Show - S01E01-E02.nfo and Show - S01E01-E02.trickplay, came back from the trash too.',
            $restored->getValue()['subtitles'] ?? null,
        );
    }

    /** Holds the split as the task does, writes what arrives while it waits, and runs Accept over it. */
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
        $trash = $this->service(TrashPathProvider::class)->getTrashFile($original, TrashFolder::of(SplitMultiEpisodeFile::class));
        self::assertTrue($trash->isSuccess(), $trash->getMessage());
        $files[] = new StagedFile($original, $trash->getValue(), StagedFileRole::Archive, OutputKind::Trash);

        $taskKey = TaskKeys::of(SplitMultiEpisodeFile::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $staged = $this->service(StagedOutputRepository::class)
            ->stage(1, $taskKey, $this->originalId, $original, (int) filesize($original), (int) filemtime($original), $files, FileReport::summary('Split into 2 parts'), 1);
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        foreach ([...self::LATE, self::OTHER_TRICKPLAY => 'tile of another video'] as $name => $bytes) {
            $path = $this->folder . '/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $bytes);
            touch($path, time() - 3600);
        }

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

    /** @return array<string, string> Each file below the season's folder by its path there, with what it holds, without `.tmp`. */
    private function files(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($this->folder) + 1));
            if (!str_starts_with($relative, '.tmp/')) {
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
