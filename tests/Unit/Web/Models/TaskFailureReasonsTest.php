<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskFailureReasons;
use PHPUnit\Framework\TestCase;

final class TaskFailureReasonsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** Only error runs whose message is the count sentence, in either wording, need a reason. */
    public function testOnlyCountSentenceErrorRunsNeedAReason(): void
    {
        $jobs = [
            $this->job(1, 'completed_with_errors', 'Finished with 1 error(s) (0 checked of 1).'),
            $this->job(2, 'failed', '12 files failed (0 checked of 12).'),
            $this->job(3, 'failed', 'ffmpeg exited with code 1'),
            $this->job(4, 'completed', '1 file failed (0 checked of 1).'),
            $this->job(5, 'completed_with_errors', null),
        ];

        self::assertSame([1, 2], TaskFailureReasons::jobIdsNeedingReasons($jobs));
    }

    /** The top group is the reason, cleaned for display, and the other groups are counted. */
    public function testTheTopGroupIsTheReasonAndTheRestAreCounted(): void
    {
        $reasons = TaskFailureReasons::fromGroups([
            7 => [
                ['reason' => '[ERROR] 2026-09-18 07:05:07.794 -07:00: [MediaInfoService] Command timed out after 10s', 'count' => 3, 'folder' => ''],
                ['reason' => 'Permission denied.', 'count' => 1, 'folder' => ''],
                ['reason' => 'Failed', 'count' => 1, 'folder' => ''],
            ],
            8 => [['reason' => 'Permission denied.', 'count' => 2, 'folder' => '/tv/Show']],
            9 => [['reason' => 'Disk full.', 'count' => 1, 'folder' => ''], ['reason' => 'Busy.', 'count' => 1, 'folder' => '']],
        ]);

        self::assertSame('Command timed out after 10s, and 2 other reasons', $reasons->describe(7));
        self::assertSame('Permission denied.', $reasons->describe(8));
        self::assertSame('Disk full, and 1 other reason', $reasons->describe(9));
        self::assertNull($reasons->describe(10));
    }

    /** A run whose failures carry no recorded cause has no reason, and its row keeps its sentence. */
    public function testARunWhoseTopGroupIsOnlyFailedHasNoReason(): void
    {
        $reasons = TaskFailureReasons::fromGroups([7 => [['reason' => 'Failed', 'count' => 1, 'folder' => '']], 8 => []]);

        self::assertNull($reasons->describe(7));
        self::assertNull($reasons->describe(8));
        self::assertNull(TaskFailureReasons::none()->describe(7));
    }

    private function job(int $id, string $status, ?string $message): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow(['id' => $id, 'task_key' => 'remux', 'status' => $status, 'error_message' => $message, 'updated_at' => '2026-10-16 10:00:00']));
    }
}
