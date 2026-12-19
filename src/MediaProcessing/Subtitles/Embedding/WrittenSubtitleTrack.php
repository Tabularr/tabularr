<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * A subtitle track whose text a mux wrote into a video, which the run's report offers to view, to
 * compare, and to edit.
 *
 * `ordinal` is the track's place among the subtitle tracks of the written video, counted from 0 as
 * ffmpeg's `0:s:N` counts it, `title` its title, and `format` the text format it was written in,
 * by extension. `before` is the place of the track that holds the text it was made from, read in
 * `beforeFormat`: with `beforeInSource` that track is in the video the run read, at the same place,
 * because a rewrite keeps every track where it was, and without it the track stands in the written
 * video beside the new one, as a track added from an ASS track keeps the ASS track. `before` is
 * null when no text came before the track, as for a track Tesseract read from an image-based track
 * or a blank track.
 */
final readonly class WrittenSubtitleTrack
{
    public function __construct(
        public int $ordinal,
        public string $title,
        public string $format,
        public ?int $before = null,
        public string $beforeFormat = '',
        public bool $beforeInSource = false,
    ) {}

    /**
     * Each subtitle track of a rewrite plan that takes new text, at its place in the video, with the
     * same track of the source as its text before when the source track holds text.
     *
     * @param list<PlannedTrack> $plan
     * @return list<self>
     */
    public static function rewritten(array $plan): array
    {
        $written = [];
        $ordinal = -1;
        foreach ($plan as $track) {
            if (!$track->source->isSubtitle()) {
                continue;
            }
            $ordinal++;
            if (!$track->replacesContent()) {
                continue;
            }
            $before = self::textFormatOf($track->source);
            $written[] = new self(
                $ordinal,
                (string) $track->properties->name,
                self::formatOfFile((string) $track->contentPath),
                $before === '' ? null : $ordinal,
                $before,
                $before !== '',
            );
        }

        return $written;
    }

    /**
     * Each new subtitle track of an insertion plan, at its place in the written video. With
     * `$madeFromSource` the track right before it is the one it was made from, and its text
     * before when that track holds text, and without it the new track was made from nothing.
     *
     * @return list<self>
     */
    public static function added(SubtitleInsertionPlan $plan, bool $madeFromSource = true): array
    {
        $written = [];
        foreach ($plan->placements() as $index => $placement) {
            $addition = $plan->additions[$index] ?? null;
            if ($addition === null) {
                continue;
            }
            $source = $madeFromSource ? self::subtitleAt($plan, $placement['sourceOrdinal']) : null;
            $before = $source === null ? '' : self::textFormatOf($source);
            $written[] = new self(
                $placement['ordinal'],
                (string) $addition->properties->name,
                self::formatOfFile((string) $addition->contentPath),
                $before === '' ? null : $placement['sourceOrdinal'],
                $before,
            );
        }

        return $written;
    }

    /**
     * The text format of a container track by extension, `srt`, `ass`, or `vtt`, or empty for an
     * image-based track or one in a format Tabularr does not read as text.
     */
    public static function textFormatOf(ContainerTrack $track): string
    {
        // ffprobe names an MP4 text track `mov_text`, which ffmpeg reads as SRT.
        $codec = strtolower($track->codecId) === 'mov_text' ? 'tx3g' : $track->codecId;

        return self::textExtension(SubtitleFormat::resolveExtension($codec, $codec));
    }

    /** @return array{track: int, title: string, format: string, before?: int, before_format?: string, before_in_source?: true} */
    public function toArray(): array
    {
        return ['track' => $this->ordinal, 'title' => $this->title, 'format' => $this->format]
            + ($this->before === null ? [] : ['before' => $this->before, 'before_format' => $this->beforeFormat])
            + ($this->before !== null && $this->beforeInSource ? ['before_in_source' => true] : []);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $ordinal = $data['track'] ?? null;
        if (!is_int($ordinal) || $ordinal < 0) {
            return null;
        }
        $before = is_int($data['before'] ?? null) && $data['before'] >= 0 ? $data['before'] : null;

        return new self(
            $ordinal,
            Cast::toString($data['title'] ?? ''),
            Cast::toString($data['format'] ?? ''),
            $before,
            $before === null ? '' : Cast::toString($data['before_format'] ?? ''),
            $before !== null && ($data['before_in_source'] ?? false) === true,
        );
    }

    private static function subtitleAt(SubtitleInsertionPlan $plan, int $ordinal): ?ContainerTrack
    {
        $at = -1;
        foreach ($plan->tracks as $track) {
            if ($track->source->isSubtitle() && ++$at === $ordinal) {
                return in_array($track, $plan->additions, true) ? null : $track->source;
            }
        }

        return null;
    }

    private static function formatOfFile(string $path): string
    {
        return self::textExtension(SubtitleFormat::fromExtension(pathinfo($path, PATHINFO_EXTENSION))->sidecarExtension());
    }

    /** The extension when a file of it holds text Tabularr reads, as `srt`, `ass`, or `vtt`, or empty. */
    private static function textExtension(string $extension): string
    {
        return $extension !== '' && SubtitleFormat::fromExtension($extension)->isText() ? $extension : '';
    }
}
