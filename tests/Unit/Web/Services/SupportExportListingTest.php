<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Backup\SupportExport\SupportExportFiles;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;
use App\Web\Services\SupportExportListing;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SupportExportListingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string LOGS = 'support-logs_0.1.0_20261205_101700.log.gz';
    private const string LIBRARY = 'support-export_0.1.0_20261205_101500.db.gz';

    /** Each kind offers its files while its newest run did not fail. */
    public function testEachKindListsItsFilesWhileItsNewestRunDidNotFail(): void
    {
        $listing = $this->listing([]);

        self::assertSame([self::LOGS], array_column($listing->logs(), 'name'));
        self::assertSame([self::LIBRARY], array_column($listing->database(), 'name'));
    }

    /** A kind whose newest run failed offers no file, and the other kind still offers its own. */
    public function testAKindWhoseNewestRunFailedListsNoFile(): void
    {
        $registry = new TaskRegistry();
        $listing = $this->listing([$registry->keyFor(SupportLogsExportSystemTask::class)]);

        self::assertSame([], $listing->logs());
        self::assertSame([self::LIBRARY], array_column($listing->database(), 'name'));

        $listing = $this->listing([$registry->keyFor(CreateSupportExportSystemTask::class)]);

        self::assertSame([self::LOGS], array_column($listing->logs(), 'name'));
        self::assertSame([], $listing->database());
    }

    /** @param list<string> $failedTaskKeys */
    private function listing(array $failedTaskKeys): SupportExportListing
    {
        $folder = $this->createTemporaryDirectory('support-listing');
        file_put_contents($folder . '/' . self::LOGS, 'logs');
        file_put_contents($folder . '/' . self::LIBRARY, 'library');
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('lastEndedRunFailed')->willReturnCallback(
            static fn(string $taskKey): Result => Result::successWithBool(in_array($taskKey, $failedTaskKeys, true)),
        );

        return new SupportExportListing(new SupportExportFiles($folder), $jobs, new TaskRegistry(), self::createStub(ResultHandler::class));
    }
}
