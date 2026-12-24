<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R130OcrReadings;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R130OcrReadings.php
 *
 * An update creates the empty tables of what Tesseract read, with the index the prune orders by, and a
 * second run of the step changes nothing.
 */
final class R130OcrReadingsTest extends TestCase
{
    public function testTheStepCreatesTheTablesOfReadingsOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R130OcrReadings();

        self::assertSame(130, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $applied = $step->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
            self::assertTrue($applied->isSuccess(), 'Run ' . $run . ': ' . $applied->getMessage());
        }

        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.cache_ocr_readings'));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.cache_ocr_reading_starts'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'index' AND name = 'idx_cache_ocr_readings_used_at'"));
        $db->close();
    }
}
