<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries\Location;

use App\Library\Libraries\Location\MediaLocationFileCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MediaLocationFileCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFileMatchesOnlyWithTheIndexedSizeAndMtime(): void
    {
        $directory = $this->createTemporaryDirectory('location-check');
        $file = $directory . '/Episode.mkv';
        file_put_contents($file, 'twelve bytes');
        touch($file, 1_700_000_000);
        $check = new MediaLocationFileCheck();

        self::assertSame(
            [true, false, false, false, true, false],
            [
                $check->matches($file, 12, 1_700_000_000),
                $check->matches($file, 13, 1_700_000_000),
                $check->matches($file, 12, 1_700_000_001),
                $check->matches($directory . '/missing.mkv', 12, 1_700_000_000),
                $check->isDirectory($directory),
                $check->isDirectory($file),
            ],
        );
    }

    public function testTheCaseProbeAnswersWhatTheFilesystemDoes(): void
    {
        $directory = $this->createTemporaryDirectory('location-case');
        $file = $directory . '/Episode.mkv';
        file_put_contents($file, 'x');
        $check = new MediaLocationFileCheck();

        // The answer is the filesystem's, so the test compares it with PHP's own view of the flipped name.
        self::assertSame(is_file($directory . '/EPISODE.MKV'), $check->namesIgnoreCase($file));
        self::assertNull($check->namesIgnoreCase($directory . '/missing.mkv'));
        file_put_contents($directory . '/01', 'x');
        self::assertNull($check->namesIgnoreCase($directory . '/01'));
    }
}
