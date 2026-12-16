<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Streaming\FfmpegCapabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/** Holds capability detection and memoization against fake command results. */
final class FfmpegCapabilitiesTest extends TestCase
{
    /** @return iterable<string, array{bool, string, bool}> */
    public static function listings(): iterable
    {
        yield 'supported' => [true, '-readrate_initial_burst <double>', true];
        yield 'absent' => [true, '-readrate <double>', false];
        yield 'failure with matching text' => [false, 'readrate_initial_burst', false];
        yield 'empty output' => [true, '', false];
    }

    #[DataProvider('listings')]
    public function testDetectionProbesOnceAndClearsTheSharedOutput(bool $success, string $output, bool $expected): void
    {
        $commands = $this->createMock(CommandRunner::class);
        $commands->expects(self::once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['ffmpeg', '-hide_banner', '-h', 'long']), null, false)
            ->willReturn($success ? Result::success() : Result::commandFailure('Unavailable'));
        $commands->expects(self::once())->method('output')->willReturn($output);
        $commands->expects(self::once())->method('clearOutput');
        $capabilities = new FfmpegCapabilities(ToolPaths::offPath(), $commands);

        self::assertSame($expected, $capabilities->supportsReadrateInitialBurst());
        self::assertSame($expected, $capabilities->supportsReadrateInitialBurst());
    }

    /** One listing answers both questions, from ffmpeg 7.1's own words and from 5.0's, which has no -fps_mode. */
    public function testOneListingAnswersWhetherFfmpegKnowsFpsMode(): void
    {
        foreach (["-fps_mode[:<stream_spec>] <string>  set framerate mode\n-readrate_initial_burst <double>" => true, "-vsync <string>  set video sync method globally" => false] as $listing => $known) {
            $commands = $this->createMock(CommandRunner::class);
            $commands->expects(self::once())->method('run')->willReturn(Result::success());
            $commands->expects(self::once())->method('output')->willReturn($listing);
            $capabilities = new FfmpegCapabilities(ToolPaths::offPath(), $commands);

            self::assertSame($known, $capabilities->supportsFpsMode());
            self::assertSame($known, $capabilities->supportsReadrateInitialBurst());
            self::assertSame($known, $capabilities->supportsFpsMode());
        }
    }
}
