<?php

declare(strict_types=1);

namespace App\Library\FileUse;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandExecutor;
use App\Core\Process\ExternalTool;
use App\Core\Process\PosixTimeout;
use App\Core\Process\ToolInputFormats;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ProcessUtils;

/**
 * Asks the file itself whether its tail is there, by decoding the last second.
 *
 * Every other file-use probe infers from metadata, a timestamp, a sibling filename or a remote
 * queue, and the recency inference cannot distinguish a writer mid-copy from an edit that
 * finished 30 seconds ago. That difference is not on disk, and whether the file's declared end
 * is present is. A partial copy is the case where it is not, because the header is a
 * byte-perfect prefix of a finished file and announces the full duration while the bytes it
 * promises are still arriving.
 *
 * The last second and ffmpeg are what measured well against real files on an SMB mount:
 *
 * | check | 13.4 GB MKV |
 * |---|---|
 * | `ffprobe -show_entries format=duration` | parses, and reports the same duration for a truncated copy |
 * | `ffprobe -read_intervals 99%` | 213,000 ms |
 * | `ffmpeg -sseof -1 … -f null -` | 613 ms |
 *
 * A header read cannot see a missing tail. `-read_intervals 99%` resolves a byte offset and
 * scans forward to it, which takes minutes on a large file over a network mount, so it
 * benchmarks well on a small local fixture and would park the task runner in production.
 * `-sseof` seeks backward from the end, so its cost tracks process startup rather than file
 * size.
 *
 * The verdict is whether ffmpeg produced any decoded bytes, rather than whether it errored or
 * how many video frames it saw:
 *
 * - The exit code is 0 even for a truncated MKV, so it proves nothing.
 * - A truncated faststart MP4 emits no error, because its index is at the front, so the seek
 *   succeeds and yields nothing.
 * - Counting video frames would call every audio-only file incomplete.
 *
 * `video:0KiB audio:0KiB`, which ffmpeg also phrases as an empty output file, is the one
 * signal that holds across MKV, MP4 in either atom layout, and FLAC.
 *
 * The blind spot is a container an encoder is writing now, whose header carries no duration.
 * It reads as complete, because its end is whatever exists so far and that decodes. A growing
 * MKV probed mid-write returned `video:9KiB audio:161KiB`. This probe therefore answers for a
 * partial copy, from an arr import, rsync or a download client's move, rather than for a live
 * encode, which {@see Probes\DotSiblingProbe} and
 * {@see \App\Connections\Tdarr\TdarrQueueProbe} cover. They still run.
 */
final class MediaCompletenessInspector
{
    /**
     * The containers worth probing. Anything else answers `Unknown` without spawning a
     * process, because a `.nfo`, a `.srt` or a partial `.part` has no tail to decode and would
     * only buy a failed ffmpeg invocation.
     *
     * @var list<string>
     */
    public const array PROBEABLE_EXTENSIONS = [
        'mkv', 'mp4', 'm4v', 'avi', 'mov', 'wmv', 'ts', 'm2ts', 'mpg', 'mpeg', 'webm', 'flv',
        'mp3', 'flac', 'm4a', 'aac', 'ogg', 'opus', 'wav', 'wma', 'alac', 'aiff',
    ];

    /** ffmpeg's own words when the decoder produced nothing at all. */
    private const string EMPTY_OUTPUT_MARKER = 'Output file is empty';

    /** Printed by the Windows watchdog when it had to kill the probe, where POSIX has a status. */
    public const string TIMEOUT_MARKER = '__TAIL_DECODE_TIMEOUT__';

    /**
     * The probes spent by the current run. It is run-scoped state on a container singleton,
     * the shape {@see WriterHandoverRegistry} uses, because one worker process drains job
     * after job for hours and a budget that is never reset would let the first long run
     * disable the probe for every job after it.
     */
    private int $probesSpent = 0;

    /** Whether this run has already said it ran out of budget, which it says once. */
    private bool $budgetExhaustionReported = false;

    private readonly HostPlatform $platform;

    private readonly bool $isWindows;

    public function __construct(
        private readonly CommandExecutor  $commandExecutor,
        private readonly ToolPathResolver $toolPaths,
        private readonly LoggerInterface  $logger,
        ?HostPlatform                     $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->isWindows = $this->platform->isWindows();
    }

    /**
     * Resets the per-run budget. It is called with the rest of the run environment, so a long
     * import-heavy job cannot spend the next job's allowance.
     */
    public function beginRun(): void
    {
        $this->probesSpent = 0;
        $this->budgetExhaustionReported = false;
    }

    public function inspect(string $path): CompletenessVerdict
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, self::PROBEABLE_EXTENSIONS, true)) {
            return CompletenessVerdict::Unknown;
        }

        if ($this->probesSpent >= SettingsRegistry::FILE_USE_COMPLETENESS_PROBES_PER_RUN) {
            if (!$this->budgetExhaustionReported) {
                $this->budgetExhaustionReported = true;
                // Said out loud, because past this point the run reverts to the recency
                // inference, and a cap that truncates coverage without saying so reads as
                // everything having been checked.
                $this->logger->warning(sprintf(
                    'Spent this run\'s %d completeness probes; '
                    . 'further recently-modified files fall back to the modification-time rule.',
                    SettingsRegistry::FILE_USE_COMPLETENESS_PROBES_PER_RUN,
                ), LogCategory::forClass(self::class));
            }

            return CompletenessVerdict::Unknown;
        }

        $this->probesSpent++;

        $result = $this->commandExecutor->execute($this->command($path));
        $output = $result['output'];

        if (
            str_contains($output, self::TIMEOUT_MARKER)
            || PosixTimeout::timedOut($this->platform, $result['exitCode'], $result['seconds'], SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS)
        ) {
            $this->logger->debug('Probe timed out for ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
            return CompletenessVerdict::Unknown;
        }

        // Another hand, such as the OOM killer, ended ffmpeg, so its output is no answer.
        if (PosixTimeout::killedEarly($this->platform, $result['exitCode'], $result['seconds'], SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS)) {
            $this->logger->warning(sprintf(
                'Probe was ended after %.1f s by something other than its %d s deadline, such as the OOM killer, for %s.',
                $result['seconds'],
                SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS,
                LogText::path($path),
            ), LogCategory::forClass(self::class));
            return CompletenessVerdict::Unknown;
        }

        if (str_contains($output, self::EMPTY_OUTPUT_MARKER)) {
            return CompletenessVerdict::Incomplete;
        }

        $decoded = $this->decodedBytes($output);
        if ($decoded === null) {
            return CompletenessVerdict::Unknown;
        }

        return $decoded > 0 ? CompletenessVerdict::Complete : CompletenessVerdict::Incomplete;
    }

    /**
     * How much data came out of the decoder, or null when ffmpeg printed no summary line.
     *
     * The null case is what makes this fail safe. A missing ffmpeg, an unsupported codec and
     * output this parser has never seen are none of them either verdict, because a probe that
     * did not run leaves the caller where it was.
     *
     * A summary line that is present and totals zero is decisive on its own, and it is checked
     * rather than relying on ffmpeg's empty-output wording, because the byte count is the fact
     * and the sentence is how this version phrases it.
     */
    private function decodedBytes(string $output): ?int
    {
        if (preg_match('/video:(\d+)(?:KiB|kB)\s+audio:(\d+)(?:KiB|kB)/', $output, $m) !== 1) {
            return null;
        }

        return (int) $m[1] + (int) $m[2];
    }

    /**
     * `-nostdin` keeps ffmpeg from reading the parent's stdin, on which a probe launched from
     * a worker can block forever. `-sseof -1` performs the backwards seek this design rests
     * on. `-f null -` decodes without writing anything.
     *
     * stderr is merged into stdout, because that is where ffmpeg reports both the summary line
     * and the empty-output marker and {@see CommandExecutor} captures stdout alone.
     */
    private function command(string $path): string
    {
        if ($this->isWindows) {
            return $this->windowsCommand($path);
        }

        return ProcessUtils::firstToEnd($this->platform)
            . PosixTimeout::prefix($this->platform, SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS)
            . $this->toolPaths->command(ExternalTool::Ffmpeg)
            . ' -hide_banner -nostdin -sseof -1 -format_whitelist ' . ToolInputFormats::MEDIA . ' -i ' . escapeshellarg($path)
            . ' -f null - 2>&1';
    }

    /**
     * Windows has no `timeout(1)` and the input here is a file that may be damaged, so the
     * watchdog is required. It keeps stderr, where the signal is, and puts ffmpeg's arguments
     * on both sides of the input path.
     */
    private function windowsCommand(string $path): string
    {
        $script = dirname(__DIR__, 3) . '/bin/windows/run-tail-decode.ps1';

        return 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '
            . escapeshellarg($script)
            // Raw paths rather than shell-quoted ones, because these are arguments to the
            // PowerShell script, which quotes them again for the process it starts.
            . ' -Binary ' . escapeshellarg($this->toolPaths->path(ExternalTool::Ffmpeg))
            . ' -TargetPath ' . escapeshellarg($path)
            . ' -Formats ' . escapeshellarg(ToolInputFormats::MEDIA)
            . ' -TimeoutSeconds ' . SettingsRegistry::FILE_USE_COMPLETENESS_TIMEOUT_SECONDS
            . ' -TimeoutMarker ' . escapeshellarg(self::TIMEOUT_MARKER)
            . ' 2>&1';
    }
}
