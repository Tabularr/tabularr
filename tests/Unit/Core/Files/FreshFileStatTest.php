<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FreshFileStat;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class FreshFileStatTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFileAnswersItsSizeAndModificationTime(): void
    {
        $path = $this->createTemporaryDirectory('fresh-stat') . DIRECTORY_SEPARATOR . 'video.mp4';
        file_put_contents($path, 'twelve bytes');
        touch($path, 1_700_000_000);
        clearstatcache();

        self::assertSame(['size' => 12, 'mtime' => 1_700_000_000], FreshFileStat::of($path));
        self::assertTrue(FreshFileStat::matches($path, 12, 1_700_000_000));
        self::assertFalse(FreshFileStat::matches($path, 12, 1_700_000_001), 'a later time');
        self::assertFalse(FreshFileStat::matches($path, 13, 1_700_000_000), 'another size');
    }

    public function testAMissingFileAnswersNothingAndMatchesNothing(): void
    {
        $path = $this->createTemporaryDirectory('fresh-stat-missing') . DIRECTORY_SEPARATOR . 'gone.mp4';

        self::assertNull(FreshFileStat::of($path));
        self::assertFalse(FreshFileStat::matches($path, 0, 0));
    }
}
