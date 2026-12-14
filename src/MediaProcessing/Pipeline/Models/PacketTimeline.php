<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

use App\Core\Utils\DurationFormatter;


/**
 * A container's stated duration, the worst timestamp break in its video and audio tracks, and
 * the video or audio track that ends furthest before that duration.
 *
 * It reads ffprobe `-of csv=p=1` lines one at a time, so a movie with millions of packets
 * costs constant memory. Each packet is measured against the furthest end its track has
 * reached, which absorbs B-frame reordering of up to a fraction of a second. A video track
 * of one packet is a still image, such as cover art muxed as a track, and never counts as
 * short.
 */
final readonly class PacketTimeline
{
    public function __construct(
        public ?float $durationSeconds = null,
        public ?string $discontinuity = null,
        public ?string $shortTrack = null,
    ) {}

    /**
     * Reads `packet,<stream>,<pts_time>,<duration_time>`, `stream,<index>,<codec_type>` and
     * `format,<duration>` lines. A break counts when it is larger than $gapLimitSeconds. A
     * track counts as short when it ends more than $shortfallLimitSeconds before the
     * duration. A limit of 0 turns its test off, and with both off packets are skipped.
     *
     * @param iterable<string> $lines
     */
    public static function fromCsvLines(iterable $lines, float $gapLimitSeconds, float $shortfallLimitSeconds = 0.0): self
    {
        $duration = null;
        /** @var array<int, string> $types */
        $types = [];
        /** @var array<int, float> $ends */
        $ends = [];
        /** @var array<int, int> $counts */
        $counts = [];
        $readsPackets = $gapLimitSeconds > 0.0 || $shortfallLimitSeconds > 0.0;
        /** @var array<int, array{size: float, at: float, back: bool}> $worst */
        $worst = [];

        foreach ($lines as $line) {
            $fields = explode(',', rtrim($line, "\r\n"));
            $section = $fields[0];
            if ($section === 'format' && is_numeric($fields[1] ?? null)) {
                $duration = (float) $fields[1];
                continue;
            }
            if ($section === 'stream' && is_numeric($fields[1] ?? null)) {
                $types[(int) $fields[1]] = $fields[2] ?? '';
                continue;
            }
            if ($section !== 'packet' || !$readsPackets || !is_numeric($fields[1] ?? null) || !is_numeric($fields[2] ?? null)) {
                continue;
            }

            $stream = (int) $fields[1];
            $pts = (float) $fields[2];
            $end = $pts + (is_numeric($fields[3] ?? null) ? (float) $fields[3] : 0.0);
            $counts[$stream] = ($counts[$stream] ?? 0) + 1;
            if (!isset($ends[$stream])) {
                $ends[$stream] = $end;
                continue;
            }

            $reached = $ends[$stream];
            $skip = $pts - $reached;
            $back = $reached - $pts;
            $size = max($skip, $back);
            if ($size > ($worst[$stream]['size'] ?? 0.0)) {
                $worst[$stream] = ['size' => $size, 'at' => $reached, 'back' => $back > $skip];
            }
            $ends[$stream] = max($reached, $end);
        }

        return new self(
            $duration,
            self::describeWorst($worst, $types, $gapLimitSeconds),
            self::describeShortest($ends, $counts, $types, $duration, $shortfallLimitSeconds),
        );
    }

    /**
     * @param array<int, float> $ends
     * @param array<int, int> $counts
     * @param array<int, string> $types
     */
    private static function describeShortest(array $ends, array $counts, array $types, ?float $duration, float $shortfallLimitSeconds): ?string
    {
        if ($duration === null || $shortfallLimitSeconds <= 0.0) {
            return null;
        }
        $shortest = null;
        foreach ($ends as $stream => $end) {
            $type = $types[$stream] ?? '';
            $isStill = $type === 'video' && ($counts[$stream] ?? 0) <= 1;
            if (($type === 'video' || $type === 'audio') && !$isStill && $duration - $end > $shortfallLimitSeconds
                && ($shortest === null || $end < $ends[$shortest])) {
                $shortest = $stream;
            }
        }
        if ($shortest === null) {
            return null;
        }

        return sprintf(
            '%s stream %d ends at %s of %s.',
            ucfirst($types[$shortest]),
            $shortest,
            DurationFormatter::position($ends[$shortest]),
            DurationFormatter::position($duration),
        );
    }

    /**
     * @param array<int, array{size: float, at: float, back: bool}> $worst
     * @param array<int, string> $types
     */
    private static function describeWorst(array $worst, array $types, float $gapLimitSeconds): ?string
    {
        if ($gapLimitSeconds <= 0.0) {
            return null;
        }
        $chosen = null;
        $chosenStream = 0;
        foreach ($worst as $stream => $break) {
            $type = $types[$stream] ?? '';
            if ($type !== 'video' && $type !== 'audio') {
                continue;
            }
            if ($break['size'] > $gapLimitSeconds && ($chosen === null || $break['size'] > $chosen['size'])) {
                $chosen = $break;
                $chosenStream = $stream;
            }
        }
        if ($chosen === null) {
            return null;
        }

        return sprintf(
            'The timestamps of %s stream %d %s %.1f s at %s.',
            $types[$chosenStream],
            $chosenStream,
            $chosen['back'] ? 'jump back' : 'skip',
            $chosen['size'],
            DurationFormatter::position($chosen['at']),
        );
    }
}
