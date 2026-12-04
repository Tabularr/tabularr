<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PosixTimeout;
use App\Core\Process\ToolInputFormats;
use App\Library\FileUse\CompletenessVerdict;
use App\Library\FileUse\MediaCompletenessInspector;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileUse\RecordingCommandExecutor;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * The tail-decode completeness probe's reading of ffmpeg.
 *
 * Every `$output` fixture below is REAL ffmpeg output, captured from actual
 * complete and truncated files (MKV, MP4 in both atom layouts, FLAC) rather than
 * invented. That matters more than usual here, because the three obvious ways to
 * read this tool are all wrong and a hand-written fixture would have encoded the
 * wrong one:
 *
 *  - the exit code is 0 even for a truncated MKV;
 *  - a truncated faststart MP4 emits no error text at all;
 *  - counting video frames marks every audio-only file incomplete.
 *
 * What actually holds across all of them is whether any decoded BYTES came out.
 */
final class MediaCompletenessInspectorTest extends TestCase
{
    /** Real output: complete 6.5 GB MKV, `ffmpeg -sseof -1 -i … -f null -`. */
    private const string OUTPUT_COMPLETE_VIDEO
        = "[out#0/null @ 000002b2] video:10KiB audio:188KiB subtitle:0KiB other streams:0KiB "
        . "global headers:0KiB muxing overhead: unknown\n"
        . "frame=   23 fps=0.0 q=-0.0 Lsize=N/A time=00:00:01.00 bitrate=N/A speed=22.9x";

    /** Real output: complete FLAC. No video stream at all, and still complete. */
    private const string OUTPUT_COMPLETE_AUDIO_ONLY
        = "[out#0/null @ 0000022e] video:0KiB audio:172KiB subtitle:0KiB other streams:0KiB "
        . "global headers:0KiB muxing overhead: unknown";

    /** Real output: MKV truncated to 30%. Note the exit code was still 0. */
    private const string OUTPUT_TRUNCATED
        = "[in#0/matroska,webm @ 000001] File ended prematurely\n"
        . "[out#0/null @ 000001b4] video:0KiB audio:0KiB subtitle:0KiB other streams:0KiB "
        . "global headers:0KiB muxing overhead: unknown\n"
        . "[out#0/null @ 000001b4] Output file is empty, nothing was encoded"
        . "(check -ss / -t / -frames parameters if used)";

    /** Real output: faststart MP4 truncated to 63%. No error text whatsoever. */
    private const string OUTPUT_TRUNCATED_FASTSTART_MP4
        = "[out#0/null @ 000001c1] video:0KiB audio:0KiB subtitle:0KiB other streams:0KiB "
        . "global headers:0KiB muxing overhead: unknown\n"
        . "[out#0/null @ 000001c1] Output file is empty, nothing was encoded"
        . "(check -ss / -t / -frames parameters if used)";

    /** The fake executor behind the inspector most recently built by {@see inspector()}. */
    private RecordingCommandExecutor $executor;

    private function inspector(string $output, int $exitCode = 0, float $seconds = 0.2): MediaCompletenessInspector
    {
        $this->executor = new RecordingCommandExecutor($output, $exitCode, $seconds);

        return new MediaCompletenessInspector(
            $this->executor,
            ToolPaths::offPath(),
            new SpyLogger(),
            platform: HostPlatform::Linux,
        );
    }

    /** @return list<string> Commands the fake executor was asked to run. */
    private function commands(): array
    {
        return $this->executor->commands;
    }

    /** macOS 15 has no `timeout`, so a Mac's decode of the tail runs under the watchdog. */
    public function testAMacProbesUnderTheWatchdog(): void
    {
        $this->executor = new RecordingCommandExecutor(self::OUTPUT_COMPLETE_VIDEO, 0);
        $inspector = new MediaCompletenessInspector($this->executor, ToolPaths::offPath(), new SpyLogger(), HostPlatform::MacOs);

        $inspector->inspect('/media/show.mkv');

        self::assertCount(1, $this->commands());
        self::assertStringStartsWith(
            PosixTimeout::prefix(HostPlatform::MacOs, SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS) . 'ffmpeg ',
            $this->commands()[0],
        );
    }

    public function testACompleteVideoFileReadsComplete(): void
    {
        self::assertSame(
            CompletenessVerdict::Complete,
            $this->inspector(self::OUTPUT_COMPLETE_VIDEO)->inspect('/media/show.mkv'),
        );
    }

    /**
     * The trap that a video-frame count would have fallen into: a FLAC decodes
     * zero video frames and is perfectly complete.
     */
    public function testAnAudioOnlyFileIsNotMistakenForIncomplete(): void
    {
        self::assertSame(
            CompletenessVerdict::Complete,
            $this->inspector(self::OUTPUT_COMPLETE_AUDIO_ONLY)->inspect('/media/track.flac'),
        );
    }

    public function testATruncatedFileReadsIncomplete(): void
    {
        self::assertSame(
            CompletenessVerdict::Incomplete,
            $this->inspector(self::OUTPUT_TRUNCATED)->inspect('/media/show.mkv'),
        );
    }

    /**
     * The case that defeats error-text matching: a faststart MP4 keeps its index
     * at the FRONT, so seeking into the missing tail raises nothing at all. Only
     * the decoded-bytes total gives it away.
     */
    public function testATruncatedFaststartMp4WithNoErrorTextStillReadsIncomplete(): void
    {
        self::assertSame(
            CompletenessVerdict::Incomplete,
            $this->inspector(self::OUTPUT_TRUNCATED_FASTSTART_MP4)->inspect('/media/movie.mp4'),
        );
    }

    /** A truncated MKV exits 0, so a verdict must never be read off the status. */
    public function testTheVerdictDoesNotDependOnTheExitCode(): void
    {
        self::assertSame(
            CompletenessVerdict::Incomplete,
            $this->inspector(self::OUTPUT_TRUNCATED, exitCode: 0)->inspect('/media/show.mkv'),
        );
    }

    /**
     * The byte total is the fact; "Output file is empty" is only how this ffmpeg
     * version phrases it. A future build that drops the sentence but still reports
     * `video:0KiB audio:0KiB` must not silently downgrade to "cannot tell".
     */
    public function testAZeroByteSummaryIsIncompleteEvenWithoutTheEmptyOutputSentence(): void
    {
        $output = '[out#0/null @ 000001b4] video:0KiB audio:0KiB subtitle:0KiB other streams:0KiB '
            . 'global headers:0KiB muxing overhead: unknown';

        self::assertSame(
            CompletenessVerdict::Incomplete,
            $this->inspector($output)->inspect('/media/show.mkv'),
        );
    }

    // Everything ambiguous must land on Unknown, never on Complete

    public function testOutputThisParserCannotReadIsUnknownRatherThanComplete(): void
    {
        self::assertSame(
            CompletenessVerdict::Unknown,
            $this->inspector('ffmpeg: command not found', exitCode: 127)->inspect('/media/show.mkv'),
        );
    }

    public function testATimedOutProbeIsUnknown(): void
    {
        self::assertSame(
            CompletenessVerdict::Unknown,
            $this->inspector(MediaCompletenessInspector::TIMEOUT_MARKER, exitCode: 124, seconds: 20.1)
                ->inspect('/media/show.mkv'),
        );
    }

    /**
     * On Linux the deadline leaves no marker, only its status, and a probe KILLed after the
     * grace may still have printed a summary of what it decoded before the deadline.
     */
    public function testAProbeTheDeadlineKilledIsUnknownWhateverItPrinted(): void
    {
        self::assertSame(
            CompletenessVerdict::Unknown,
            $this->inspector(self::OUTPUT_COMPLETE_VIDEO, exitCode: 137, seconds: 25.1)->inspect('/media/show.mkv'),
        );
    }

    /** A probe the OOM killer ended before the deadline is no answer either, and is not a timeout. */
    public function testAProbeKilledBeforeItsDeadlineIsUnknownWhateverItPrinted(): void
    {
        self::assertSame(
            CompletenessVerdict::Unknown,
            $this->inspector(self::OUTPUT_COMPLETE_VIDEO, exitCode: 9, seconds: 0.3)->inspect('/media/show.mkv'),
        );
    }

    /** A sidecar has no tail to decode; spawning ffmpeg for it is pure waste. */
    public function testANonMediaFileIsAnsweredWithoutSpawningAnything(): void
    {
        $inspector = $this->inspector(self::OUTPUT_COMPLETE_VIDEO);

        self::assertSame(CompletenessVerdict::Unknown, $inspector->inspect('/media/show.srt'));
        self::assertSame([], $this->commands(), 'no process should be spawned for a non-media file');
    }

    // The per-run budget

    /**
     * The pathological shape this cap exists for: a batch launched moments after
     * a large multi-file import, where every candidate is hot. Past the cap the
     * run reverts to the recency rule rather than paying N × ~0.5s.
     */
    public function testTheRunStopsProbingOnceItsBudgetIsSpent(): void
    {
        $inspector = $this->inspector(self::OUTPUT_COMPLETE_VIDEO);
        $cap = SettingsRegistry::FILE_USE_COMPLETENESS_PROBES_PER_RUN;

        for ($i = 0; $i < $cap; $i++) {
            self::assertSame(CompletenessVerdict::Complete, $inspector->inspect('/media/f' . $i . '.mkv'));
        }

        self::assertSame(CompletenessVerdict::Unknown, $inspector->inspect('/media/one-too-many.mkv'));
        self::assertCount($cap, $this->commands());
    }

    /**
     * One worker drains job after job for hours. A budget that never reset would
     * let the first import-heavy run disable the probe for every job after it.
     */
    public function testBeginRunRestoresTheBudgetForTheNextJob(): void
    {
        $inspector = $this->inspector(self::OUTPUT_COMPLETE_VIDEO);
        for ($i = 0; $i <= SettingsRegistry::FILE_USE_COMPLETENESS_PROBES_PER_RUN; $i++) {
            $inspector->inspect('/media/f' . $i . '.mkv');
        }
        self::assertSame(CompletenessVerdict::Unknown, $inspector->inspect('/media/spent.mkv'));

        $inspector->beginRun();

        self::assertSame(CompletenessVerdict::Complete, $inspector->inspect('/media/next-job.mkv'));
    }

    // The command itself

    /**
     * `-nostdin` and the timeout are not cosmetic: without the first, a probe
     * launched from a worker blocks reading the parent's stdin; without the
     * second, a damaged container parks the demuxer indefinitely, and a damaged
     * container is precisely this probe's input.
     */
    public function testTheProbeIsBoundedAndDoesNotInheritStdin(): void
    {
        $this->inspector(self::OUTPUT_COMPLETE_VIDEO)->inspect('/media/show.mkv');

        $command = $this->commands()[0] ?? '';
        self::assertStringContainsString('-nostdin', $command);
        self::assertStringContainsString('-sseof -1', $command);
        self::assertStringContainsString(
            'timeout -k 5 ' . SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS,
            $command,
        );
        // stderr carries the whole signal, and CommandExecutor captures stdout.
        self::assertStringContainsString('2>&1', $command);
    }

    /** The file may be one no probe described, and on Linux the tool goes first when memory runs out. */
    public function testTheProbeReadsTheFileAsAMediaFileOnly(): void
    {
        $this->inspector(self::OUTPUT_COMPLETE_VIDEO)->inspect('/media/show.mkv');

        $command = $this->commands()[0] ?? '';
        self::assertStringContainsString(' -format_whitelist ' . ToolInputFormats::MEDIA . ' -i ', $command);
        self::assertStringStartsWith('{ echo ' . SettingsRegistry::MEDIA_TOOL_OOM_SCORE . ' > /proc/self/oom_score_adj; } 2>/dev/null; timeout ', $command);

        $executor = new RecordingCommandExecutor(self::OUTPUT_COMPLETE_VIDEO, 0, 0.2);
        (new MediaCompletenessInspector($executor, ToolPaths::offPath(), new SpyLogger(), HostPlatform::Windows))->inspect('C:/media/show.mkv');
        self::assertStringContainsString(' -Formats ' . escapeshellarg(ToolInputFormats::MEDIA), $executor->commands[0]);
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/bin/windows/run-tail-decode.ps1');
        self::assertMatchesRegularExpression('/\'-format_whitelist\', \$Formats,.*?\'-i\',/s', $script);
        self::assertSame(2, substr_count($script, '-Tail '), 'The watchdog hands over the end of what ffmpeg wrote.');
    }

    /** Media paths are full of spaces, brackets and apostrophes. */
    public function testThePathIsEscapedRatherThanInterpolated(): void
    {
        $this->inspector(self::OUTPUT_COMPLETE_VIDEO)
            ->inspect("/media/Show (2026) [x265]/S01E01 - It's Here.mkv");

        self::assertStringContainsString(
            escapeshellarg("/media/Show (2026) [x265]/S01E01 - It's Here.mkv"),
            $this->commands()[0] ?? '',
        );
    }
}
