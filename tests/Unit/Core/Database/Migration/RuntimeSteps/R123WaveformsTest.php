<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R123Waveforms;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R123Waveforms.php
 *
 * An update creates the empty table of waveforms, with the index the prune orders by, and a
 * second run of the step changes nothing.
 */
final class R123WaveformsTest extends TestCase
{
    public function testTheStepCreatesTheTableOfWaveformsOnce(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R123Waveforms();

        self::assertSame(123, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $applied = $step->apply($db, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class));
            self::assertTrue($applied->isSuccess(), 'Run ' . $run . ': ' . $applied->getMessage());
        }

        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.cache_waveforms'));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'index' AND name = 'idx_cache_waveforms_used_at'"));
        $db->close();
    }
}
