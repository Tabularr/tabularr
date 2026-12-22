<?php

declare(strict_types=1);

namespace Tests\Support\Checksums;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Checksums\FileChecksum;
use App\Library\Checksums\FileChecksumReader;
use App\Library\Checksums\FileChecksumRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\AbstractChecksumTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library database with one title and real files on disk, for the tests of Record File
 * Checksums and Check Files Against Checksums, which read the files and keep what they read in
 * `media_file_checksums`.
 */
abstract class ChecksumTaskDatabaseTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    protected string $dir;
    protected FileChecksumRepository $checksums;

    /** The reader the next task gets, or null for one on a clock that never moves. */
    protected ?FileChecksumReader $reader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->createTemporaryDirectory('checksum-task');
        $this->checksums = new FileChecksumRepository($this->main, $this->factory, $this->logger);
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/tv/Show', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
    }

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /**
     * @template T of AbstractChecksumTask
     * @param class-string<T> $class
     * @param array<string, mixed> $options
     * @return T
     */
    protected function task(string $class, array $options = [], bool $dryRun = false, ?ResultHandler $handler = null): AbstractChecksumTask
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        return new $class(
            $config,
            self::createStub(LoggerInterface::class),
            $handler ?? self::createStub(ResultHandler::class),
            $this->reader ?? new FileChecksumReader(new SettableMonotonicClock()),
            $this->checksums,
            $runOptions,
            new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'),
            $this->taskLabels(),
        );
    }

    /** The task registry a task names another task's runs through, which knows one task, Remux, by the key `remux-key`. */
    private function taskLabels(): TaskRegistry
    {
        $tasks = self::createStub(TaskRegistry::class);
        $tasks->method('labelFor')->willReturnCallback(static fn(string $key): string => $key === 'remux-key' ? 'Remux' : '');

        return $tasks;
    }

    /** A file on disk with its row in the library, at the given modified time. */
    protected function videoFile(int $id, string $name, string $bytes, int $mtime = 1_700_000_000, ?string $deletedReason = null): string
    {
        $path = $this->dir . '/' . $name;
        if ($deletedReason === null) {
            file_put_contents($path, $bytes);
            touch($path, $mtime);
        }
        $deleted = $deletedReason === null ? 'NULL, NULL' : "'2026-02-01 00:00:00', '{$deletedReason}'";
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (%d, 1, '%s', '%s', 'mkv', %d, %d, '2026-01-01 00:00:00', %s)",
            $id,
            \SQLite3::escapeString($path),
            \SQLite3::escapeString($name),
            strlen($bytes),
            $mtime,
            $deleted,
        ));

        return $path;
    }

    /** The file as a run hands it to the task, with its library row. */
    protected function runFile(string $path, ?int $id): TaskRunFile
    {
        $file = new TaskRunFile($path);
        if ($id !== null) {
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $id, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        }

        return $file;
    }

    /**
     * Replaces the file's bytes with others of the same length and puts its modified time back,
     * as damage that no program wrote does.
     */
    protected function damage(string $path): void
    {
        $mtime = (int) filemtime($path);
        $bytes = (string) file_get_contents($path);
        $bytes[0] = $bytes[0] === 'X' ? 'Y' : 'X';
        file_put_contents($path, $bytes);
        touch($path, $mtime);
        clearstatcache();
    }

    /**
     * @param Result<mixed> $result
     */
    protected static function outcome(Result $result): ProcessOutcome
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    protected function checksumOf(int $id): ?FileChecksum
    {
        return $this->checksums->forFile($id)->getValue();
    }
}
