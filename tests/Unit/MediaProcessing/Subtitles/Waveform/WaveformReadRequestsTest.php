<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\MediaProcessing\Subtitles\Waveform\WaveformReadRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformReadRequests.php
 *
 * A read is wanted while any page waits for it, a page that stops waiting stops waiting for every
 * track of the video, a page that joins later hears how far the read got, and a video no page
 * waits for keeps no file.
 */
final class WaveformReadRequestsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $runtime;
    private WaveformReadRequests $requests;

    protected function setUp(): void
    {
        $this->runtime = $this->createTemporaryDirectory('waveform-reads');
        $this->requests = new WaveformReadRequests($this->runtime);
    }

    public function testAReadIsWantedWhileAnyPageWaits(): void
    {
        $this->requests->wait(7, 1, 'page-a');
        $this->requests->wait(7, 1, 'page-b');
        $this->requests->wait(7, 1, 'page-b');

        $this->requests->release(7, 'page-a');
        self::assertTrue($this->requests->isWanted(7, 1));
        self::assertFalse($this->requests->isWanted(7, 0));
        self::assertFalse($this->requests->isWanted(8, 1));

        $this->requests->release(7, 'page-b');
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertFileDoesNotExist($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json');
    }

    public function testAPageThatStopsWaitingStopsForEveryTrackOfTheVideo(): void
    {
        $this->requests->wait(7, 0, 'page-a');
        $this->requests->wait(7, 1, 'page-a');

        $this->requests->release(7, 'page-a');

        self::assertFalse($this->requests->isWanted(7, 0));
        self::assertFalse($this->requests->isWanted(7, 1));
    }

    public function testAPageThatJoinsHearsHowFarTheReadGot(): void
    {
        self::assertSame(['read_minutes' => 0, 'total_minutes' => null], $this->requests->progressOf(7, 1));
        $this->requests->wait(7, 1, 'page-a');
        $this->requests->progress(7, 1, 12, 185);

        self::assertSame(['read_minutes' => 12, 'total_minutes' => 185], $this->requests->progressOf(7, 1));

        $this->requests->forget(7, 1);
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertSame(['read_minutes' => 0, 'total_minutes' => null], $this->requests->progressOf(7, 1));
    }

    public function testAFileThatCannotBeReadWaitsForNothing(): void
    {
        mkdir($this->runtime . '/' . WaveformReadRequests::FOLDER);
        file_put_contents($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json', '{"1": "no", "x": {"pages": ["a"]}}');

        self::assertFalse($this->requests->isWanted(7, 1));
        $this->requests->wait(7, 1, 'page-a');
        self::assertTrue($this->requests->isWanted(7, 1));
    }
}
