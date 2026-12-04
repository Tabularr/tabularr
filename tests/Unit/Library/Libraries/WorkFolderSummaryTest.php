<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Library\Libraries\WorkFolderSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins summary fields and the later recorded use across absent and equal timestamps. */
final class WorkFolderSummaryTest extends TestCase
{
    #[DataProvider('timestamps')]
    public function testLastUseRetainsTheLaterAvailableTimestamp(?string $processed, ?string $run, ?string $expected): void
    {
        $summary = WorkFolderSummary::fromRow([
            'id' => '7', 'config_key' => 'downloads', 'name' => 'Downloads', 'path' => '/work',
            'file_count' => '3', 'last_processed_at' => $processed, 'last_run_at' => $run,
        ]);
        self::assertEquals(new WorkFolderSummary(7, 'downloads', 'Downloads', '/work', 3, $expected), $summary);
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function timestamps(): iterable
    {
        yield 'neither' => [null, null, null];
        yield 'processed only' => ['2026-01-02 00:00:00', null, '2026-01-02 00:00:00'];
        yield 'run only' => [null, '2026-01-02 00:00:00', '2026-01-02 00:00:00'];
        yield 'processed later' => ['2026-01-03 00:00:00', '2026-01-02 00:00:00', '2026-01-03 00:00:00'];
        yield 'run later' => ['2026-01-02 00:00:00', '2026-01-03 00:00:00', '2026-01-03 00:00:00'];
        yield 'equal' => ['2026-01-02 00:00:00', '2026-01-02 00:00:00', '2026-01-02 00:00:00'];
    }

    public function testMissingFieldsRetainTheirEmptyDefaults(): void
    {
        self::assertEquals(new WorkFolderSummary(0, '', '', '', 0, null), WorkFolderSummary::fromRow([]));
    }
}
