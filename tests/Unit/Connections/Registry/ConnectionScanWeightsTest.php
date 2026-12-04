<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionScanWeights;
use PHPUnit\Framework\TestCase;

final class ConnectionScanWeightsTest extends TestCase
{
    /** A type that calibrates nothing gets the same modest share in every shape. */
    public function testAnUncalibratedTypeGetsTheDefaultInEveryShape(): void
    {
        $weights = new ConnectionScanWeights();

        self::assertSame(
            [SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT, SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT, SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT, SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT, SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT],
            [$weights->plainScan, $weights->update, $weights->deepUpdate, $weights->rereadMediaInfo, $weights->baseline],
        );
    }

    public function testEachShapeKeepsItsOwnNumber(): void
    {
        $weights = new ConnectionScanWeights(plainScan: 16, update: 5, deepUpdate: 54, rereadMediaInfo: 2, baseline: 3);

        self::assertSame(
            [16, 5, 54, 2, 3],
            [$weights->plainScan, $weights->update, $weights->deepUpdate, $weights->rereadMediaInfo, $weights->baseline],
        );
    }

    /** A type may calibrate one shape and leave the rest at the default. */
    public function testAShapeLeftOutKeepsTheDefault(): void
    {
        $weights = new ConnectionScanWeights(deepUpdate: 40);

        self::assertSame(40, $weights->deepUpdate);
        self::assertSame(SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT, $weights->plainScan);
    }
}
