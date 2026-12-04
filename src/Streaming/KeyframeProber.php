<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Asks ffprobe where a video's real keyframes are.
 *
 * It is the one part of the HLS flow that needs ground truth from the media itself
 * rather than from the playlist or the process table.
 */
final class KeyframeProber
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $commands,
    ) {}

    /**
     * Finds the real video keyframe at or before $targetTime by asking ffprobe to decode
     * only the keyframes in a window leading up to it.
     *
     * -c:v copy can only start output at an actual keyframe, and it cannot trim mid-GOP.
     * Real GOP boundaries rarely land on the app's 4-second segment grid, so a seek
     * restart assuming a start at $targetTime writes a segment overlapping the one
     * retained before it.
     *
     * Returns null when no keyframe could be found. The caller falls back to the naive
     * grid estimate rather than failing the seek.
     */
    public function findPrecedingKeyframeTime(string $realFilePath, float $targetTime): ?float
    {
        if ($targetTime <= 0) {
            return 0.0;
        }

        $windowSeconds = 15.0;
        $windowStart = max(0.0, $targetTime - $windowSeconds);
        // ffprobe's "start%end" read_intervals syntax. As an argv element the literal
        // `%` needs no quoting. Through a Windows shell, escapeshellarg() replaces it
        // with a space, which leaves ffprobe two numbers it cannot parse as an
        // interval.
        $interval = number_format($windowStart, 3, '.', '') . '%' . number_format($targetTime, 3, '.', '');

        // pkt_pts_time was renamed to pts_time in ffmpeg 5.0. Both names are requested,
        // because ffprobe ignores an unknown entry, and this works on either side of the
        // rename. With only the old name a modern ffprobe returns frames carrying no
        // timestamp field, every lookup answers not_found, and every seek degrades to
        // the naive grid.
        $cmd = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->with('-v', 'error', '-select_streams', 'v:0', '-skip_frame', 'nokey')
            ->with('-show_entries', 'frame=pts_time,pkt_pts_time,key_frame')
            ->with('-read_intervals', $interval)
            ->with('-print_format', 'json')
            ->with(WindowsLongPath::forToolArgument($realFilePath));

        // An argv command rather than shell_exec(), which takes a string and always runs
        // it through a shell. ffprobe writes its JSON on stdout and its complaints on
        // stderr, and the runner returns both.
        $output = $this->capture($cmd);
        $keyframeTime = $this->parseLastKeyframeAtOrBefore($output, $targetTime);

        $this->logger->debug('findPrecedingKeyframeTime()'
            . ' target=' . $targetTime . ' window_start=' . $windowStart
            . ' result=' . ($keyframeTime !== null ? $keyframeTime : 'not_found'), LogChannel::HLS);

        return $keyframeTime;
    }

    /**
     * Run a probe and return its combined stdout and stderr, whatever its exit code.
     *
     * The lookup is best effort. Its caller reads output it cannot parse as "fall back to
     * the naive grid estimate", so a failure is a debug line rather than a Result. The
     * runner reads both streams while ffprobe runs, which a damaged file needs, because it
     * makes ffprobe fill stderr with an error per bad packet before stdout closes.
     */
    private function capture(CommandLine $cmd): string
    {
        $result = $this->commands->run($cmd, logDebug: false, timeoutSeconds: SettingsRegistry::KEYFRAME_PROBE_TIMEOUT_SECONDS);
        $output = $this->commands->output();
        $this->commands->clearOutput();
        if ($result->isFailure()) {
            $this->logger->debug('Keyframe probe failed: ' . $result->getMessage(), LogChannel::HLS);
        }

        return $output;
    }

    /** Parses ffprobe JSON frame output, returning the latest keyframe pts at or before $targetTime. */
    public function parseLastKeyframeAtOrBefore(?string $output, float $targetTime): ?float
    {
        $all = $this->parseKeyframeTimes($output);
        $best = null;
        foreach ($all as $pts) {
            if ($pts <= $targetTime && ($best === null || $pts > $best)) {
                $best = $pts;
            }
        }
        return $best;
    }

    /**
     * Parses ffprobe JSON frame output, returning every keyframe pts found, unsorted.
     *
     * @return list<float>
     */
    public function parseKeyframeTimes(?string $output): array
    {
        if ($output === null || $output === '') {
            return [];
        }
        $data = Json::decodeValue($output, $jsonError);
        if (!is_array($data) || !isset($data['frames']) || !is_array($data['frames'])) {
            return [];
        }

        $times = [];
        foreach ($data['frames'] as $frame) {
            if (!is_array($frame) || Cast::toInt($frame['key_frame'] ?? null) !== 1) {
                continue;
            }
            $ptsRaw = $frame['pts_time'] ?? $frame['pkt_pts_time'] ?? null;
            if ($ptsRaw === null || !is_numeric($ptsRaw)) {
                continue;
            }
            $times[] = (float) $ptsRaw;
        }
        return $times;
    }
}
