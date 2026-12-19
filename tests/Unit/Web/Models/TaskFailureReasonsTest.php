<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Tasks\Jobs\TaskJob;
use App\Web\Models\TaskFailureReasons;
use PHPUnit\Framework\TestCase;

final class TaskFailureReasonsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /**
     * Only error runs whose row says their message is the failure count sentence need a reason,
     * whatever the message reads, so a reworded sentence keeps its runs' reasons.
     */
    public function testOnlyErrorRunsWhoseMessageIsTheCountSentenceNeedAReason(): void
    {
        $jobs = [
            $this->job(1, 'completed_with_errors', '1 of 1 file failed.', true),
            $this->job(2, 'failed', 'Finished with 1 error(s) (0 checked of 1).', false),
            $this->job(3, 'failed', 'ffmpeg exited with code 1', false),
            $this->job(4, 'completed', '1 of 1 file failed.', true),
            $this->job(5, 'completed_with_errors', 'A sentence reworded since.', true),
        ];

        self::assertSame([1, 5], TaskFailureReasons::jobIdsNeedingReasons($jobs));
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

    private function job(int $id, string $status, ?string $message, bool $failureCount): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow(['id' => $id, 'task_key' => 'remux', 'status' => $status, 'error_message' => $message, 'message_is_failure_count' => $failureCount ? 1 : 0, 'updated_at' => '2026-10-16 10:00:00']));
    }
}
