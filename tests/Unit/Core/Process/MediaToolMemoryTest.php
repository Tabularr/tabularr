<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\MediaToolMemory;
use PHPUnit\Framework\TestCase;

final class MediaToolMemoryTest extends TestCase
{
    public function testLinuxHoldsMediaInfoBetweenTheTwoLimits(): void
    {
        $limit = MediaToolMemory::limitBytes(HostPlatform::Linux);

        self::assertNotNull($limit);
        self::assertGreaterThanOrEqual(SettingsRegistry::MEDIAINFO_MEMORY_MIN_BYTES, $limit);
        self::assertLessThanOrEqual(SettingsRegistry::MEDIAINFO_MEMORY_MAX_BYTES, $limit);
    }

    public function testNoOtherHostHoldsAProcessToOne(): void
    {
        self::assertNull(MediaToolMemory::limitBytes(HostPlatform::Windows));
        self::assertNull(MediaToolMemory::limitBytes(HostPlatform::MacOs));
    }
}
