<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;

/**
 * What a check of one subtitle against the speech of its video found, as it is kept: the parts
 * of the change {@see \App\MediaProcessing\Subtitles\Timing\SpeechAligner} found, or why it
 * refused, with the figures the Sync to Audio step shows, the audio track it listened to, and
 * {@see kind()}, which New Subtitles names in its alert.
 *
 * A check that waits for Read Audio for Subtitle Checks holds nothing but that it waits. A check whose
 * profile could not be read, as for a video whose audio is only a dub, holds the reason the
 * profile read gave.
 */
final readonly class SpeechCheck
{
    /** A shift shorter than this is no shift a person notices, so a subtitle moved by less is in sync. */
    public const int IN_SYNC_MS = 100;

    /** A speed closer than this to a frame rate pair is that pair. */
    private const float SPEED_TOLERANCE = 0.00002;

    /**
     * @param list<SubtitleSyncPart> $parts
     * @param list<float> $partRatios
     * @param list<int> $removedLines The lines the sync takes out, numbered from 1 in the order of the file.
     * @param list<string> $speedsTried The values of the {@see SubtitleSpeed} cases the search tried.
     * @param int|null $audioStream The audio track listened to, by its place among the file's audio tracks.
     * @param string $audioLanguage The language of that track, as a person reads it, or empty when the track names none.
     * @param string $audioLayout The layout of that track, such as 5.1.
     * @param string $audioChannel Whether the center channel or a downmix was read.
     * @param int $videoMs How long the speech profile runs.
     * @param int $lastLineMs When the subtitle's last line starts, for the amount of a drift.
     * @param int $crossingLines For a refusal of parts that cross, how many lines they would put out of the order of the file.
     */
    private function __construct(
        public bool $waiting,
        public ?SpeechRefusal $refusal,
        public ?SpeechProfileRefusal $profileRefusal,
        public array $parts,
        public array $partRatios,
        public int $lineCount,
        public int $spokenLines,
        public float $coverage,
        public float $ratio,
        public float $requiredRatio,
        public int $bestOffsetMs,
        public float $bestFactor,
        public bool $coversOnlyPart,
        public array $removedLines,
        public array $speedsTried,
        public ?int $audioStream,
        public string $audioLanguage,
        public string $audioLayout,
        public string $audioChannel,
        public int $videoMs,
        public int $lastLineMs,
        public string $checkedAt,
        public int $crossingLines = 0,
    ) {}

    /** A check that waits for Read Audio for Subtitle Checks. */
    public static function waiting(): self
    {
        return new self(true, null, null, [], [], 0, 0, 0.0, 0.0, 0.0, 0, 1.0, false, [], [], null, '', '', '', 0, 0, '');
    }

    /**
     * A check of the profile read from this track.
     *
     * @param string $audioLanguage The track's language as a person reads it.
     */
    public static function ofAlignment(SpeechAlignment $alignment, SpeechProfile $profile, string $audioLanguage, int $lastLineMs, string $checkedAt): self
    {
        return new self(
            false,
            $alignment->refusal,
            null,
            $alignment->parts,
            $alignment->partRatios,
            $alignment->lineCount,
            $alignment->spokenLines,
            $alignment->coverage,
            $alignment->ratio,
            $alignment->requiredRatio,
            $alignment->bestOffsetMs,
            $alignment->bestFactor,
            $alignment->coversOnlyPart(),
            $alignment->removedLines(),
            array_map(static fn(SubtitleSpeed $speed): string => $speed->value, $alignment->speedsTried),
            $profile->track->index,
            $audioLanguage,
            $profile->track->layout,
            $profile->channel->value,
            (int) round($profile->seconds() * 1000),
            $lastLineMs,
            $checkedAt,
            $alignment->crossingLines,
        );
    }

    /** A check that could not listen, because the profile read refused the video. */
    public static function profileRefused(SpeechProfileRefusal $refusal, string $checkedAt): self
    {
        return new self(false, $refusal === SpeechProfileRefusal::OnlyDubs ? SpeechRefusal::DubOnly : null, $refusal, [], [], 0, 0, 0.0, 0.0, 0.0, 0, 1.0, false, [], [], null, '', '', '', 0, 0, $checkedAt);
    }

    /** What the check found. */
    public function kind(): SpeechCheckKind
    {
        if ($this->waiting) {
            return SpeechCheckKind::Waiting;
        }
        if ($this->profileRefusal !== null) {
            return $this->profileRefusal === SpeechProfileRefusal::OnlyDubs ? SpeechCheckKind::OnlyDub : SpeechCheckKind::NotRead;
        }
        if ($this->refusal !== null) {
            return match ($this->refusal) {
                SpeechRefusal::TooFewLines => SpeechCheckKind::TooFewLines,
                SpeechRefusal::DubOnly => SpeechCheckKind::OnlyDub,
                default => SpeechCheckKind::Unclear,
            };
        }
        if (count($this->parts) > 1) {
            return SpeechCheckKind::Parts;
        }
        $part = $this->parts[0] ?? null;
        if ($part === null) {
            return SpeechCheckKind::InSync;
        }
        if ($this->speed() !== null) {
            return SpeechCheckKind::Speed;
        }
        if ($this->driftMs() >= self::IN_SYNC_MS) {
            return SpeechCheckKind::Drift;
        }
        if (abs($part->offsetMs) < self::IN_SYNC_MS) {
            return $this->removedLines === [] ? SpeechCheckKind::InSync : SpeechCheckKind::Cut;
        }

        return $part->offsetMs < 0 ? SpeechCheckKind::Late : SpeechCheckKind::Early;
    }

    /** The frame rate pair of a change of one part, or null when its speed is none of them. */
    public function speed(): ?SubtitleSpeed
    {
        return count($this->parts) === 1 ? self::speedOf($this->parts[0]->factor) : null;
    }

    /** The frame rate pair a part's factor stands for, or null when it is none of them. */
    public static function speedOf(float $factor): ?SubtitleSpeed
    {
        foreach (SubtitleSpeed::cases() as $speed) {
            if ($speed === SubtitleSpeed::None || $speed === SubtitleSpeed::Custom) {
                continue;
            }
            if (abs($factor - $speed->factor(1.0)) < self::SPEED_TOLERANCE) {
                return $speed;
            }
        }

        return null;
    }

    /** How far a change of one part moves the last line more than the first, for a drift. */
    public function driftMs(): int
    {
        $part = $this->parts[0] ?? null;

        return $part === null ? 0 : (int) round(abs($part->factor - 1.0) * $this->lastLineMs);
    }

    /**
     * Whether the aligner took this answer because the whole file's best shift stands far above
     * chance, though a place a few seconds away fits nearly as well, rather than for its ratio.
     */
    public function acceptedByStandout(): bool
    {
        return $this->refusal === null && $this->profileRefusal === null && !$this->waiting
            && $this->requiredRatio > 0.0 && $this->requiredRatio <= SpeechAligner::STANDOUT_NEEDS_NO_RATIO;
    }

    /** The shift of a change of one part, in milliseconds, which is negative when the lines move earlier. */
    public function offsetMs(): int
    {
        return $this->parts[0]->offsetMs ?? 0;
    }

    /** The change Sync to Audio writes, or null when there is none. */
    public function change(): ?SubtitleSyncChange
    {
        if ($this->parts === [] || !$this->kind()->hasChange()) {
            return null;
        }
        $change = SubtitleSyncChange::inParts($this->parts);

        return $change->isSuccess() ? $change->getValue() : null;
    }

    /** The check as `result_json` keeps it. */
    public function toJson(): string
    {
        return Json::encodeValue([
            'waiting' => $this->waiting,
            'refusal' => $this->refusal?->value,
            'profileRefusal' => $this->profileRefusal?->value,
            'parts' => array_map(static fn(SubtitleSyncPart $part): array => [self::ranges($part->lines), $part->factor, $part->offsetMs, $part->throughEnd], $this->parts),
            'partRatios' => $this->partRatios,
            'lineCount' => $this->lineCount,
            'spokenLines' => $this->spokenLines,
            'coverage' => $this->coverage,
            'ratio' => $this->ratio,
            'requiredRatio' => $this->requiredRatio,
            'bestOffsetMs' => $this->bestOffsetMs,
            'bestFactor' => $this->bestFactor,
            'coversOnlyPart' => $this->coversOnlyPart,
            'removed' => self::ranges($this->removedLines),
            'speedsTried' => $this->speedsTried,
            'audioStream' => $this->audioStream,
            'audioLanguage' => $this->audioLanguage,
            'audioLayout' => $this->audioLayout,
            'audioChannel' => $this->audioChannel,
            'videoMs' => $this->videoMs,
            'lastLineMs' => $this->lastLineMs,
            'checkedAt' => $this->checkedAt,
            'crossingLines' => $this->crossingLines,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?? '';
    }

    /** The check `result_json` keeps, or null when it cannot be read, which counts as no check. */
    public static function fromJson(string $json): ?self
    {
        $data = Json::decodeArrayOrEmpty($json);
        if ($data === []) {
            return null;
        }
        $parts = [];
        foreach (is_array($data['parts'] ?? null) ? $data['parts'] : [] as $part) {
            if (!is_array($part) || count($part) < 4) {
                return null;
            }
            $parts[] = new SubtitleSyncPart(self::lines($part[0]), RowCast::float($part[1]), RowCast::int($part[2]), (bool) $part[3]);
        }

        return new self(
            (bool) ($data['waiting'] ?? false),
            SpeechRefusal::tryFrom(RowCast::nullableString($data['refusal'] ?? null) ?? ''),
            SpeechProfileRefusal::tryFrom(RowCast::nullableString($data['profileRefusal'] ?? null) ?? ''),
            $parts,
            array_values(array_map(RowCast::float(...), is_array($data['partRatios'] ?? null) ? $data['partRatios'] : [])),
            RowCast::int($data['lineCount'] ?? 0),
            RowCast::int($data['spokenLines'] ?? 0),
            RowCast::float($data['coverage'] ?? 0.0),
            RowCast::float($data['ratio'] ?? 0.0),
            RowCast::float($data['requiredRatio'] ?? 0.0),
            RowCast::int($data['bestOffsetMs'] ?? 0),
            RowCast::float($data['bestFactor'] ?? 1.0),
            (bool) ($data['coversOnlyPart'] ?? false),
            self::lines($data['removed'] ?? []),
            array_values(array_map(RowCast::string(...), is_array($data['speedsTried'] ?? null) ? $data['speedsTried'] : [])),
            RowCast::nullableInt($data['audioStream'] ?? null),
            RowCast::nullableString($data['audioLanguage'] ?? null) ?? '',
            RowCast::nullableString($data['audioLayout'] ?? null) ?? '',
            RowCast::nullableString($data['audioChannel'] ?? null) ?? '',
            RowCast::int($data['videoMs'] ?? 0),
            RowCast::int($data['lastLineMs'] ?? 0),
            RowCast::nullableString($data['checkedAt'] ?? null) ?? '',
            RowCast::int($data['crossingLines'] ?? 0),
        );
    }

    /**
     * Line numbers as runs, `[first, last]` each, so a film's parts take a few numbers rather
     * than one for each line.
     *
     * @param list<int> $lines
     * @return list<array{int, int}>
     */
    private static function ranges(array $lines): array
    {
        $runs = [];
        $first = null;
        $previous = null;
        foreach ($lines as $line) {
            if ($first !== null && $previous !== null && $previous + 1 !== $line) {
                $runs[] = [$first, $previous];
                $first = null;
            }
            $first ??= $line;
            $previous = $line;
        }
        if ($first !== null && $previous !== null) {
            $runs[] = [$first, $previous];
        }

        return $runs;
    }

    /** @return list<int> */
    private static function lines(mixed $runs): array
    {
        $lines = [];
        foreach (is_array($runs) ? $runs : [] as $run) {
            if (is_array($run) && count($run) === 2) {
                array_push($lines, ...range(RowCast::int($run[0]), max(RowCast::int($run[0]), RowCast::int($run[1]))));
            }
        }

        return $lines;
    }
}
