<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * Names tracks and languages the way the Edit Tracks rows do.
 * A label is the track's letter and its place among the kept tracks of its kind, so S2 is
 * the second subtitle the output writes. A removed track has no label.
 */
final readonly class TrackIssueLabels
{
    /** @param array<string,string> $labels */
    private function __construct(private array $labels) {}

    public static function forProjection(TrackOutputProjection $projection): self
    {
        $places = [];
        $labels = [];
        foreach ($projection->tracks as $track) {
            $places[$track->streamKind->value] = ($places[$track->streamKind->value] ?? 0) + 1;
            $labels[TrackIssueRef::fromSnapshot($track)->identity()] = self::letter($track->streamKind) . $places[$track->streamKind->value];
        }
        return new self($labels);
    }

    /** The output label, or an empty string for a removed track. */
    public function of(TrackSnapshot $track): string
    {
        return $this->labels[TrackIssueRef::fromSnapshot($track)->identity()] ?? '';
    }

    /**
     * Labels of the given tracks that the output keeps, keyed by track identity.
     * @param list<TrackSnapshot> $tracks
     * @return array<string,string>
     */
    public function map(array $tracks): array
    {
        $map = [];
        foreach ($tracks as $track) {
            $label = $this->of($track);
            if ($label !== '') {
                $map[TrackIssueRef::fromSnapshot($track)->identity()] = $label;
            }
        }
        return $map;
    }

    /**
     * Joins kept track labels as prose, such as "S1, S3 and S5".
     * @param list<TrackSnapshot> $tracks
     */
    public function list(array $tracks): string
    {
        return ListWords::joined(array_values($this->map($tracks)));
    }

    /** A comparison tag such as `en` or `en-gb` as a name, such as English or English (GB). */
    public static function language(LanguageUtils $languages, string $tag): string
    {
        $name = $languages->displayName($tag);
        if ($name !== '' && strcasecmp($name, $tag) !== 0) {
            return $name;
        }
        $parts = explode('-', $tag, 2);
        $base = $languages->displayName($parts[0]);
        if ($base === '' || strcasecmp($base, $parts[0]) === 0) {
            return strtoupper($tag);
        }
        return isset($parts[1]) ? $base . ' (' . strtoupper($parts[1]) . ')' : $base;
    }

    public static function noun(StreamKind $kind, int $count = 1): string
    {
        $noun = match ($kind) {
            StreamKind::Video => 'video track',
            StreamKind::Audio => 'audio track',
            StreamKind::Text => 'subtitle',
        };
        return CountFormatter::noun($count, $noun, $noun . 's');
    }

    private static function letter(StreamKind $kind): string
    {
        return match ($kind) {
            StreamKind::Video => 'V',
            StreamKind::Audio => 'A',
            StreamKind::Text => 'S',
        };
    }
}
