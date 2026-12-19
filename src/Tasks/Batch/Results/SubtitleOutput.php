<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Utils\Cast;

/**
 * A subtitle track a run wrote into the video of its row, which the task monitor and Staged
 * Files offer to view, to compare, and to edit.
 *
 * `track` is the track's place among the subtitle tracks of the video, counted from 0 as
 * ffmpeg's `0:s:N` counts it, `name` is the name the monitor shows for it, and `format` is the
 * text format it holds, by extension. `before` is the place of the track that holds the text it
 * was made from, with that track's format in `beforeFormat`. With `beforeInSource` that track is
 * in the video the run read, at the same place, as a cleaned track replaced the track it was
 * cleaned from, and without it the track stands in the same video beside the new one, as an SRT
 * track converted from an ASS track keeps the ASS track beside it. `before` is null for a track
 * that has no text before it, as a track Tesseract read from an image-based subtitle has none, so
 * it is never compared.
 */
final readonly class SubtitleOutput
{
    public function __construct(
        public int $track,
        public string $name,
        public ?int $before = null,
        public string $beforeFormat = '',
        public string $format = 'srt',
        public bool $beforeInSource = false,
    ) {}

    /** Whether the output has a text it was made from, which Compare shows beside it. */
    public function hasBefore(): bool
    {
        return $this->before !== null && $this->beforeFormat !== '';
    }

    /** @return array{track: int, name: string, format?: string, before?: int, before_format?: string, before_in_source?: true} */
    public function toArray(): array
    {
        return ['track' => $this->track, 'name' => $this->name]
            + ($this->format !== 'srt' ? ['format' => $this->format] : [])
            + ($this->hasBefore() ? ['before' => (int) $this->before, 'before_format' => $this->beforeFormat] : [])
            + ($this->hasBefore() && $this->beforeInSource ? ['before_in_source' => true] : []);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $track = $data['track'] ?? null;
        if (!is_int($track) || $track < 0 || !is_string($data['name'] ?? null)) {
            return null;
        }
        $before = is_int($data['before'] ?? null) && $data['before'] >= 0 ? $data['before'] : null;
        $format = Cast::toString($data['format'] ?? 'srt');

        return new self(
            $track,
            $data['name'],
            $before,
            $before === null ? '' : Cast::toString($data['before_format'] ?? ''),
            $format === '' ? 'srt' : $format,
            $before !== null && ($data['before_in_source'] ?? false) === true,
        );
    }
}
