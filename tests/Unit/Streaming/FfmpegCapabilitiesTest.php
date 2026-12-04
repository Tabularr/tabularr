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
}
