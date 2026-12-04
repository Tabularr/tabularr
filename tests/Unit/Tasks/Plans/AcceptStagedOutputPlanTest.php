<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use PHPUnit\Framework\TestCase;

final class AcceptStagedOutputPlanTest extends TestCase
{
    public function testAcceptsAPlanOfStagedRows(): void
    {
        $result = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 12,
            'entries'        => [
                ['media_file_id' => 40, 'path' => 'D:/TV/Show/Show S01E01-E02.mkv', 'staged_id' => 7],
                ['media_file_id' => 41, 'path' => 'D:/TV/Show/Show S01E03-E04.mkv', 'staged_id' => 8],
            ],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(AcceptStagedOutputPlan::class, $plan);
        self::assertSame(12, $plan->stagingJobId);
        self::assertSame(['D:/TV/Show/Show S01E01-E02.mkv', 'D:/TV/Show/Show S01E03-E04.mkv'], $plan->targetPaths());
        self::assertEquals(new AcceptStagedOutputEntry(41, 'D:/TV/Show/Show S01E03-E04.mkv', 8), $plan->entries()[1]);
    }

    public function testAnEntryWithoutAStagedRowIsRefused(): void
    {
        $result = AcceptStagedOutputPlan::fromArray([
            'version' => 1,
            'entries' => [['media_file_id' => 40, 'path' => 'D:/TV/a.mkv']],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('staged_id', $result->getMessage());
    }

    public function testAPlanWithoutEntriesIsRefused(): void
    {
        self::assertTrue(AcceptStagedOutputPlan::fromArray(['version' => 1, 'entries' => []])->isFailure());
        self::assertTrue(AcceptStagedOutputPlan::fromArray(['version' => 2, 'entries' => [['media_file_id' => 1, 'path' => 'a', 'staged_id' => 1]]])->isFailure());
    }
}
