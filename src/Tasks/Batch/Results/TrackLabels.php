<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoRecord;

/**
 * Names a file's audio and subtitle tracks for a file report, such as "Audio 2 (English)".
 * Each kind is numbered from 1 over every track of that kind, with or without a duration, so
 * two tasks that report on one file give each track the same name.
 */
#[ScriptTaskApi("Names a file's audio and subtitle tracks in a report as the built-in tasks do.")]
final class TrackLabels
{
    public function __construct(private readonly LanguageUtils $languageUtils) {}

    /**
     * Each audio track, then each subtitle track, as its name and its duration in seconds.
     *
     * @return list<array{string, ?float}>
     */
    public function withDurations(MediaInfoRecord $record): array
    {
        return [...$this->audioWithDurations($record), ...$this->subtitlesWithDurations($record)];
    }

    /**
     * Each audio track, as its name and its duration in seconds.
     *
     * @return list<array{string, ?float}>
     */
    public function audioWithDurations(MediaInfoRecord $record): array
    {
        $tracks = [];
        foreach (array_values($record->audioTracks) as $index => $track) {
            $tracks[] = [$this->name('Audio', $index + 1, $track->language), $track->duration];
        }

        return $tracks;
    }

    /**
     * Each subtitle track, as its name and its duration in seconds.
     *
     * @return list<array{string, ?float}>
     */
    public function subtitlesWithDurations(MediaInfoRecord $record): array
    {
        $tracks = [];
        foreach (array_values($record->textTracks) as $index => $track) {
            $tracks[] = [$this->name('Subtitle', $index + 1, $track->language), $track->duration];
        }

        return $tracks;
    }

    /** The kind and number, with the language's display name when the track names one. */
    public function name(string $kind, int $number, ?string $language): string
    {
        $name = $kind . ' ' . $number;
        $code = $this->languageUtils->normalizeToIso2($language);
        $display = $code === null ? '' : $this->languageUtils->displayName($code);

        return $display === '' ? $name : $name . ' (' . $display . ')';
    }
}
