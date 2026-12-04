<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Updates\ServarrTrashUnmonitorProcessor;
use App\MediaManager\Models\MonitorTarget;
use PHPUnit\Framework\TestCase;

/** Media manager products monitor their own kind of remote item. */
final class ServarrMonitorTargetTest extends TestCase
{
    /** Known products select their monitored item kind and unsupported products select none. */
    public function testKnownProductsAndUnsupportedProducts(): void
    {
        self::assertSame(MonitorTarget::Episode, ServarrTrashUnmonitorProcessor::monitorTargetFor('sonarr'));
        self::assertSame(MonitorTarget::Movie, ServarrTrashUnmonitorProcessor::monitorTargetFor('radarr'));
        self::assertSame(MonitorTarget::Album, ServarrTrashUnmonitorProcessor::monitorTargetFor('lidarr'));
        self::assertNull(ServarrTrashUnmonitorProcessor::monitorTargetFor('readarr'));
    }
}
