<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobHeldFolderRepository;
use App\Tasks\Jobs\RunFolderHold;
use App\Tasks\System\HeldFolderScans;
use App\Tasks\System\StoppedMoveTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/HeldFolderScans.php
 *
 * The background runner settles the folders a killed run held, and a folder on a share that gives no
 * answer is asked through the guard rather than read, because a read of a hard NFS mount that stopped
 * answering waits until the share answers and would hold the runner with it. Such a folder keeps its
 * row, and once the share answers again the next settle queues its library scan. The share is a folder
 * of the test that the guard takes for a network mount, so the settle reads real folders.
 */
final class HeldFolderScansOnASilentShareTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int JOB = 7;

    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    /** @var list<int> */
    private array $forgotten = [];

    public function testAFolderOnASilentShareKeepsItsRowAndIsScannedOnceTheShareAnswers(): void
    {
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('held-folder-scans-share'));
        $share = $root . '/nas';
        $folder = $share . '/TV/Show (2020)';
        mkdir($folder, 0777, true);
        $disk = new InProcessDiskQuestions();
        $guard = $this->shareGuard($root, $share, $disk);
        $scans = $this->scans([$folder], $guard);
        $shareRoot = $guard->rootOf($folder);
        $disk->hold($shareRoot);

        $scans->settle(self::JOB);

        self::assertSame([], $this->launched, 'No library scan is queued while the share gives no answer.');
        self::assertSame([], $this->forgotten, 'The folder keeps its row for the next settle.');
        self::assertContains($shareRoot, $disk->asked, 'The folder is asked through the guard.');

        $disk->release($shareRoot);
        $scans->settle(self::JOB);

        self::assertSame([[$folder]], array_column($this->launched, 'target_paths'), 'The share answers, so the folder gets its library scan.');
        self::assertSame([self::JOB], $this->forgotten);
    }

    /** A guard that takes `$share` for a network mount, and on Windows its drive for a network drive. */
    private function shareGuard(string $root, string $share, InProcessDiskQuestions $disk): UnreachableRootGuard
    {
        $mounts = $root . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\nnas:/media " . PathNormalizer::toUnix($share) . " nfs4 rw 0 0\n");

        return new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $disk, new MountTable($mounts), HostPlatform::current(), static fn(string $root): int => 4);
    }

    /** @param list<string> $held The folders the run held, which every release hands back. */
    private function scans(array $held, UnreachableRootGuard $guard): HeldFolderScans
    {
        $folders = self::createStub(JobHeldFolderRepository::class);
        $folders->method('release')->willReturn(Result::successWithArray($held));
        $folders->method('forgetReleased')->willReturnCallback(function (int $jobId): Result {
            $this->forgotten[] = $jobId;

            return Result::success('Forgotten.');
        });
        $files = self::createStub(MediaFileRepository::class);
        $files->method('holdsLiveFileUnder')->willReturn(false);
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 99]);
        });
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('scanKeyFor')->willReturn('scan');
        $logger = self::createStub(LoggerInterface::class);

        return new HeldFolderScans(
            $folders,
            self::createStub(RunFolderHold::class),
            $files,
            $tasks,
            $registry,
            new ResultHandler($logger),
            $logger,
            self::createStub(StoppedMoveTitles::class),
            $guard,
        );
    }
}
