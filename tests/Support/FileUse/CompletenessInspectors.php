<?php

declare(strict_types=1);

namespace Tests\Support\FileUse;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandExecutor;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Streaming\MatroskaKeyframeIndex;
use Override;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * Builders for {@see MediaCompletenessInspector} in tests.
 *
 * The inspector is `final`, because it has one correct reading of ffmpeg's output and no
 * business being subclassed, so a test cannot mock it. It is built for real around a fake
 * {@see CommandExecutor} that returns captured ffmpeg text, which keeps the parsing under test
 * rather than stubbed past.
 *
 * `silent()` is the one every other file-use test wants. A probe that answers "Unknown"
 * contributes nothing, so those tests keep asserting what they asserted before this probe
 * existed.
 */
final class CompletenessInspectors
{
    /**
     * An inspector that can never reach a verdict, with no ffmpeg and nothing decoded. Use it
     * wherever the completeness probe is not the subject, so the caller falls back to its
     * pre-probe behavior.
     */
    public static function silent(): MediaCompletenessInspector
    {
        return self::returning('ffprobe: command not found', 127);
    }

    /** An inspector whose underlying command returns exactly `$output`. */
    public static function returning(string $output, int $exitCode = 0): MediaCompletenessInspector
    {
        $executor = new class ($output, $exitCode) implements CommandExecutor {
            public function __construct(
                private readonly string $output,
                private readonly int $exitCode,
            ) {}

            #[Override]
            public function execute(string $command): array
            {
                return ['output' => $this->output, 'exitCode' => $this->exitCode, 'seconds' => 0.2];
            }
        };

        return new MediaCompletenessInspector(
            $executor,
            ToolPaths::offPath(),
            new SpyLogger(),
            new MatroskaKeyframeIndex(new SpyLogger()),
            HostPlatform::Linux,
        );
    }

    /**
     * Real ffmpeg output for a file whose tail decoded, captured from a complete 6.5 GB MKV
     * rather than written by hand.
     */
    public static function reportingComplete(): MediaCompletenessInspector
    {
        return self::returning(
            '[out#0/null @ 000002b2] video:10KiB audio:188KiB subtitle:0KiB other streams:0KiB '
            . 'global headers:0KiB muxing overhead: unknown',
        );
    }

    /** Real ffmpeg output for a truncated file: nothing came out of the decoder. */
    public static function reportingIncomplete(): MediaCompletenessInspector
    {
        return self::returning(
            "[in#0/matroska,webm @ 000001] File ended prematurely\n"
            . '[out#0/null @ 000001b4] Output file is empty, nothing was encoded',
        );
    }

    /**
     * An inspector whose file grows while its end is decoded, as a copy still arriving does: the
     * end that is there decodes, and the file is longer once the decode is over.
     */
    public static function decodingWhileTheFileGrows(string $path): MediaCompletenessInspector
    {
        $executor = new class ($path) implements CommandExecutor {
            public function __construct(private readonly string $path) {}

            #[Override]
            public function execute(string $command): array
            {
                file_put_contents($this->path, str_repeat('x', 4096), FILE_APPEND);

                return ['output' => '[out#0/null @ 000002b2] video:10KiB audio:188KiB subtitle:0KiB', 'exitCode' => 0, 'seconds' => 0.6];
            }
        };

        return new MediaCompletenessInspector($executor, ToolPaths::offPath(), new SpyLogger(), new MatroskaKeyframeIndex(new SpyLogger()), HostPlatform::Linux);
    }
}
