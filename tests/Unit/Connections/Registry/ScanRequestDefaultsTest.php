<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ScanRequests;
use PHPUnit\Framework\TestCase;

/** The catalog declares the choice and availability for each connection role. */
final class ScanRequestDefaultsTest extends TestCase
{
    public function testAnOptOutTypeIsSupportedAndOnByDefault(): void
    {
        self::assertTrue(ConnectionTypeCatalog::supportsScanRequests('sonarr'));
        self::assertSame(ScanRequests::All, ConnectionTypeCatalog::scanRequestsDefault('sonarr'));
    }

    public function testAnOptInTypeIsSupportedAndOffByDefault(): void
    {
        self::assertTrue(ConnectionTypeCatalog::supportsScanRequests('plex'));
        self::assertSame(ScanRequests::Off, ConnectionTypeCatalog::scanRequestsDefault('plex'));
    }

    public function testAnUnsupportedTypeIsNeitherOfferedNorOn(): void
    {
        self::assertFalse(ConnectionTypeCatalog::supportsScanRequests('tdarr'));
        self::assertSame(ScanRequests::Off, ConnectionTypeCatalog::scanRequestsDefault('tdarr'));
    }
}
