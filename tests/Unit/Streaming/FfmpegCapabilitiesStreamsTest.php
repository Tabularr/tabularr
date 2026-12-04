<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Streaming\FfmpegCapabilities;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\StderrFlood;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * {@see FfmpegCapabilities} returns from an ffmpeg that fills stderr before it writes stdout.
 *
 * The probe runs inside the first HLS request of a process. Reading stdout to EOF before
 * stderr parks that request for good once stderr outgrows the pipe buffer.
 */
#[Group('slow')]
final class FfmpegCapabilitiesStreamsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheProbeReturnsForAnFfmpegThatFillsStderrFirst(): void
    {
        $root = $this->createTemporaryDirectory('ffmpeg-capabilities-streams');
        $ffmpeg = StderrFlood::asExecutable(
            $root,
            StderrFlood::script($root, "-readrate_initial_burst <double> E..........\n"),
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
            $capabilities = new \App\Streaming\FfmpegCapabilities(
                \Tests\Support\ToolPaths::configured(['ffmpeg' => __FFMPEG__]),
                new \App\Core\Process\CommandRunner(
                    new \App\Core\Utils\SystemMonotonicClock(),
                    $logger,
                    \Tests\Support\ToolAvailabilityFactory::configured(),
                    \Tests\Support\TempPathProviderFactory::under(__ROOT__ . '/inner', 'inner'),
                    new \Tests\Support\Process\NoCommandDeadline(),
                ),
            );
            $report = [
                'returned' => true,
                'supported' => $capabilities->supportsReadrateInitialBurst(),
                'debug_count' => count($logger->messagesAt(\App\Core\Models\LogLevel::Debug)),
            ];
            PHP, [
            '__FFMPEG__' => var_export($ffmpeg, true),
            '__ROOT__' => var_export($root, true),
        ]));

        self::assertFileExists(StderrFlood::ranMarker($root), 'the ffmpeg stand-in never ran');
        self::assertTrue($report['returned'] ?? false);
        self::assertTrue($report['supported'] ?? false, 'the option listing on stdout was not read');
        self::assertSame(0, $report['debug_count'] ?? null, 'the option listing must not reach the debug log');
    }
}
