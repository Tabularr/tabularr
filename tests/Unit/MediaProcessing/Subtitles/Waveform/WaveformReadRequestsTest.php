<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\MediaProcessing\Subtitles\Waveform\WaveformReadRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformReadRequests.php
 *
 * A read is wanted while any page waits for it, and names the video the pages asked about. A page
 * that stops waiting stops waiting for every track of the video and cannot wait again under the
 * same name until that is forgotten, a page that joins later hears how far the read got, and a
 * video no page waits for, or stopped waiting for lately, keeps no file.
 */
final class WaveformReadRequestsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_800_000_000;

    private string $runtime;
    private WaveformReadRequests $requests;

    protected function setUp(): void
    {
        $this->runtime = $this->createTemporaryDirectory('waveform-reads');
        $this->requests = new WaveformReadRequests($this->runtime);
    }

    public function testAReadIsWantedWhileAnyPageWaits(): void
    {
        self::assertTrue($this->requests->wait(7, 1, 'page-a', '/media/Film.mkv'));
        self::assertTrue($this->requests->wait(7, 1, 'page-b', '/media/Film.mkv'));
        self::assertTrue($this->requests->wait(7, 1, 'page-b', '/media/Film.mkv'));

        $this->requests->release(7, 'page-a', self::NOW);
        self::assertTrue($this->requests->isWanted(7, 1));
        self::assertSame('/media/Film.mkv', $this->requests->pathOf(7, 1));
        self::assertFalse($this->requests->isWanted(7, 0));
        self::assertNull($this->requests->pathOf(7, 0));
        self::assertFalse($this->requests->isWanted(8, 1));

        $this->requests->release(7, 'page-b', self::NOW);
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertNull($this->requests->pathOf(7, 1));
    }

    public function testAPageThatStopsWaitingStopsForEveryTrackOfTheVideo(): void
    {
        $this->requests->wait(7, 0, 'page-a', '/media/Film.mkv');
        $this->requests->wait(7, 1, 'page-a', '/media/Film.mkv');

        $this->requests->release(7, 'page-a', self::NOW);

        self::assertFalse($this->requests->isWanted(7, 0));
        self::assertFalse($this->requests->isWanted(7, 1));
    }

    public function testAPageThatStoppedWaitingCannotWaitAgainUnderTheSameName(): void
    {
        $this->requests->wait(7, 1, 'page-a', '/media/Film.mkv');
        $this->requests->release(7, 'page-a', self::NOW);

        self::assertFalse($this->requests->wait(7, 1, 'page-a', '/media/Film.mkv'), 'A request sent before the Stop and taken after it.');
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertTrue($this->requests->wait(7, 1, 'page-a2', '/media/Film.mkv'));
    }

    public function testAStoppedWaitIsForgottenAfterAWhileAndThenTheFileGoes(): void
    {
        $this->requests->release(7, 'page-a', self::NOW);
        self::assertFileExists($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json');

        $this->requests->release(7, 'page-b', self::NOW + WaveformReadRequests::RELEASED_SECONDS);
        self::assertTrue($this->requests->wait(7, 1, 'page-a', '/media/Film.mkv'), 'page-a was forgotten when page-b stopped.');
        self::assertFalse($this->requests->wait(7, 1, 'page-b', '/media/Film.mkv'));

        $this->requests->release(7, 'page-a', self::NOW + 3 * WaveformReadRequests::RELEASED_SECONDS);
        $this->requests->forget(7, 1);
        self::assertFileExists($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json', 'page-a stopped lately.');
    }

    public function testAPageThatJoinsHearsHowFarTheReadGot(): void
    {
        self::assertSame(['read_minutes' => 0, 'total_minutes' => null], $this->requests->progressOf(7, 1));
        $this->requests->wait(7, 1, 'page-a', '/media/Film.mkv');
        $this->requests->progress(7, 1, 12, 185);

        self::assertSame(['read_minutes' => 12, 'total_minutes' => 185], $this->requests->progressOf(7, 1));

        $this->requests->forget(7, 1);
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertSame(['read_minutes' => 0, 'total_minutes' => null], $this->requests->progressOf(7, 1));
        self::assertFileDoesNotExist($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json', 'Nothing waits and nothing stopped waiting.');
    }

    public function testAFileThatCannotBeReadWaitsForNothing(): void
    {
        mkdir($this->runtime . '/' . WaveformReadRequests::FOLDER);
        file_put_contents($this->runtime . '/' . WaveformReadRequests::FOLDER . '/7.json', '{"reads": {"1": "no", "x": {"pages": ["a"], "path": "/m"}, "2": {"pages": ["a"]}}, "released": {"b": "no"}}');

        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertFalse($this->requests->isWanted(7, 2), 'A read that names no video is not one.');
        self::assertTrue($this->requests->wait(7, 1, 'b', '/media/Film.mkv'));
        self::assertTrue($this->requests->isWanted(7, 1));
    }
}
