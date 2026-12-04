<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\TitleFolderReport;
use App\Web\Services\MediaTitleFolderChoiceService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Keep Names stores the folder and the id each row recorded, once per title, and Stop Keeping
 * removes the marks of the rows' titles. Rows from any other task are refused.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaTitleFolderChoiceServiceTest extends TestCase
{
    use AssertsResults;

    private const string REPORT_KEY = 'cdcdeb71';

    /** @var MediaTitleFolderChoiceRepository&MockObject */
    private MediaTitleFolderChoiceRepository $keeps;

    protected function setUp(): void
    {
        $this->keeps = $this->createMock(MediaTitleFolderChoiceRepository::class);
        $this->keeps->method('titleIdsForFiles')->willReturn(Result::successWithArray([41 => 7, 42 => 7, 43 => 8]));
    }

    public function testKeepNamesStoresEachTitlesRecordedFolderAndIdOnce(): void
    {
        $this->keeps->expects(self::once())->method('keep')
            ->with(7, 'Law Order SVU (1999) {tvdb-75692}', 'tvdb-75692', self::isString())
            ->willReturn(Result::successWithInt(1));

        $said = $this->service(self::REPORT_KEY, [
            41 => ['file_values' => ['folder' => 'Law Order SVU (1999) {tvdb-75692}', 'manager_id' => 'tvdb-75692']],
            42 => ['file_values' => []],
            43 => ['file_values' => []],
        ])->keep(9, [41, 42, 43]);

        self::assertSame('1 folder name is kept on purpose.', self::assertSucceeded($said));
    }

    public function testStopKeepingRemovesTheMarksOfEveryTitleTheRowsBelongTo(): void
    {
        $forgotten = [];
        $this->keeps->method('forget')->willReturnCallback(static function (int $titleId) use (&$forgotten): Result {
            $forgotten[] = $titleId;
            return Result::successWithInt(1);
        });

        $said = $this->service(self::REPORT_KEY, [])->forget(9, [41, 42, 43]);

        self::assertSame([7, 8], $forgotten);
        self::assertSame('2 folder names are no longer kept.', self::assertSucceeded($said));
    }

    public function testRowsFromAnotherTaskAreRefused(): void
    {
        $this->keeps->expects(self::never())->method('keep');
        $this->keeps->expects(self::never())->method('forget');

        $service = $this->service('79c42c09', []);

        self::assertTrue($service->keep(9, [41])->isInvalidArgumentFailure());
        self::assertTrue($service->forget(9, [41])->isInvalidArgumentFailure());
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function service(string $runTaskKey, array $rows): MediaTitleFolderChoiceService
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(self::job($runTaskKey)));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('getResultsForJob')->willReturn(Result::successWithArray($rows));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('keyFor')->willReturnMap([[TitleFolderReport::class, self::REPORT_KEY]]);

        return new MediaTitleFolderChoiceService($jobs, $registry, $results, $this->keeps, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private static function job(string $taskKey): TaskJob
    {
        $job = TaskJob::fromRow(['id' => 9, 'task_key' => $taskKey, 'status' => 'completed']);
        self::assertTrue($job->isSuccess(), $job->getMessage());

        return $job->getValue();
    }
}
