<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Streaming\KeyframeProber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\StderrFlood;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * {@see KeyframeProber} returns from an ffprobe that fills stderr before it writes stdout.
 *
 * A damaged file makes ffprobe print an error per bad packet, and the probe runs inside an
 * HLS seek request. Reading stdout to EOF before stderr parks that request for good.
 */
#[Group('slow')]
final class KeyframeProberStreamsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheProbeReturnsForAnFfprobeThatFillsStderrFirst(): void
    {
        $root = $this->createTemporaryDirectory('keyframe-streams');
        $ffprobe = StderrFlood::asExecutable(
            $root,
            StderrFlood::script($root, '{"frames":[{"key_frame":1,"pts_time":"12.500000"}]}'),
        );

        $supervisor = new CommandRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($root . '/outer', 'outer'),
            new \Tests\Support\Process\NoCommandDeadline(),
        );

        $report = StderrFlood::supervise($supervisor, $root, strtr(<<<'PHP'
            $logger = new \Tests\Support\Logging\SpyLogger();
            $prober = new \App\Streaming\KeyframeProber(
                $logger,
                \Tests\Support\ToolPaths::configured(['ffprobe' => __FFPROBE__]),
                new \App\Core\Process\CommandRunner(
                    new \App\Core\Utils\SystemMonotonicClock(),
                    $logger,
                    \Tests\Support\ToolAvailabilityFactory::configured(),
                    \Tests\Support\TempPathProviderFactory::under(__ROOT__ . '/inner', 'inner'),
                    new \Tests\Support\Process\NoCommandDeadline(),
                ),
            );
            $time = $prober->findPrecedingKeyframeTime(__ROOT__ . '/video.mkv', 20.0);
            $report = ['returned' => true, 'time' => $time, 'debug' => $logger->messagesAt(\App\Core\Models\LogLevel::Debug)];
            PHP, [
            '__FFPROBE__' => var_export($ffprobe, true),
            '__ROOT__' => var_export($root, true),
        ]));

        self::assertFileExists(StderrFlood::ranMarker($root), 'the ffprobe stand-in never ran');
        self::assertTrue($report['returned'] ?? false);
        $debug = $report['debug'] ?? null;
        self::assertIsArray($debug);
        // The errors hide the answer, so the prober looks once more, as far back as the file goes.
        self::assertCount(2, $debug);
        self::assertIsString($debug[0]);
        self::assertStringStartsWith('findPrecedingKeyframeTime() target=20', $debug[0]);
    }
}
