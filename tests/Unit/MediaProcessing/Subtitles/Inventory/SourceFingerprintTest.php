<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use PHPUnit\Framework\TestCase;

final class SourceFingerprintTest extends TestCase
{
    public function testAFingerprintEqualsOnlyTheSameSizeAndTime(): void
    {
        $fingerprint = new SourceFingerprint(10, 20);

        self::assertTrue($fingerprint->equals(new SourceFingerprint(10, 20)));
        self::assertFalse($fingerprint->equals(new SourceFingerprint(11, 20)));
        self::assertFalse($fingerprint->equals(new SourceFingerprint(10, 21)));
    }
}
