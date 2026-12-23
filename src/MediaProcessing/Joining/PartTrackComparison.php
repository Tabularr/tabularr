<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Core\Utils\LanguageUtils;

/**
 * Compares the parts' tracks before mkvmerge joins them, and names the first difference.
 *
 * mkvmerge refuses another codec, sample rate, or channel count, but only warns on another
 * resolution or frame rate, and says nothing of another shape. A value one container does not state is not compared. An MP4 and an
 * AVI file state no frame rate, for example.
 */
final readonly class PartTrackComparison
{
    /** Two frame lengths this share apart are one rate. 23.976 and 24 are 0.1 % apart. */
    private const float FRAME_TOLERANCE = 0.0002;

    /** Two shapes this share apart are one. 4:3 and 16:9 are 33 % apart. */
    private const float SHAPE_TOLERANCE = 0.01;

    /** The codecs whose bit depth is part of the stream, where a lossy codec's is the decoder's. */
    private const array DEPTH_CODECS = ['PCM', 'FLAC', 'ALAC'];

    /**
     * The audio mkvmerge appends no track of, by the name it gives each. The numbers are those an AVI gives a format
     * mkvmerge cannot read there. mkvmerge 92 appended every other kind of audio and subtitle track FFmpeg could
     * make on a lab guest on 2026-12-23.
     */
    private const array NOT_JOINED = [
        'FLAC' => 'FLAC', self::UNREAD . '0xf1ac)' => 'FLAC',
        self::UNREAD . '0x0160)' => 'WMA', self::UNREAD . '0x0161)' => 'WMA', self::UNREAD . '0x0162)' => 'WMA', self::UNREAD . '0x0163)' => 'WMA',
    ];

    /** How mkvmerge names the format of a track it cannot read, before its number. */
    private const string UNREAD = 'unsupported (';

    /**
     * The first format among a part's audio tracks that mkvmerge cannot append, '' for one with no name here, or
     * null when it appends each. The parts have the same formats once {@see difference()} found none.
     *
     * @param list<PartTrack> $tracks
     */
    public static function audioNotJoined(array $tracks): ?string
    {
        foreach ($tracks as $track) {
            if ($track->type === 'audio' && (isset(self::NOT_JOINED[$track->codec]) || str_starts_with($track->codec, self::UNREAD))) {
                return self::NOT_JOINED[$track->codec] ?? '';
            }
        }

        return null;
    }

    /**
     * The first difference that keeps the parts from being joined, or null.
     *
     * @param array<int, list<PartTrack>> $tracksByPart By part number, part 1 first.
     */
    public static function difference(array $tracksByPart): ?PartDifference
    {
        $first = $tracksByPart[1] ?? [];
        foreach ($tracksByPart as $part => $tracks) {
            $difference = $part === 1 ? null : self::between($first, $tracks, $part);
            if ($difference !== null) {
                return $difference;
            }
        }

        return null;
    }

    /**
     * The tracks whose language, name, or flags differ, as `Audio track 1 language`. The joined
     * file keeps part 1's value.
     *
     * @param array<int, list<PartTrack>> $tracksByPart
     * @return list<string>
     */
    public static function labelDifferences(array $tracksByPart): array
    {
        $first = $tracksByPart[1] ?? [];
        $names = [];
        foreach ($tracksByPart as $tracks) {
            foreach ($tracks as $index => $track) {
                if (!isset($first[$index])) {
                    continue;
                }
                foreach ([
                    'language'     => $track->language !== $first[$index]->language,
                    'name'         => $track->name !== $first[$index]->name,
                    'default flag' => $track->default !== $first[$index]->default,
                    'forced flag'  => $track->forced !== $first[$index]->forced,
                ] as $value => $differs) {
                    if ($differs) {
                        $names[self::trackName($first, $index) . ' ' . $value] = true;
                    }
                }
            }
        }

        return array_keys($names);
    }

    /**
     * Each audio and subtitle track whose language differs, as `Audio track 1 is English in part 1
     * and Japanese in part 2`. The joined track holds both, under part 1's language, because
     * mkvmerge joins the tracks by their position.
     *
     * @param array<int, list<PartTrack>> $tracksByPart By part number, part 1 first.
     * @return list<string>
     */
    public static function languageDifferences(array $tracksByPart, LanguageUtils $languages): array
    {
        $first = $tracksByPart[1] ?? [];
        $found = [];
        foreach ($tracksByPart as $part => $tracks) {
            foreach ($tracks as $index => $track) {
                $own = $first[$index] ?? null;
                if ($own === null || isset($found[$index]) || $track->type === 'video' || self::comparableTag($own, $languages) === self::comparableTag($track, $languages)) {
                    continue;
                }
                [$ownName, $name] = [self::languageName($own, $languages), self::languageName($track, $languages)];
                // Two regions can have one name, as es-ES and es-AR.
                $found[$index] = sprintf(
                    '%s is %s in part 1 and %s in part %d',
                    self::trackName($first, $index),
                    $ownName === $name ? $own->languageTag : $ownName,
                    $ownName === $name ? $track->languageTag : $name,
                    $part,
                );
            }
        }
        ksort($found);

        return array_values($found);
    }

    private static function comparableTag(PartTrack $track, LanguageUtils $languages): string
    {
        $tag = strtolower(trim($track->languageTag));

        return $languages->wholeTag($tag) ?? ($tag === '' ? 'und' : $tag);
    }

    private static function languageName(PartTrack $track, LanguageUtils $languages): string
    {
        $name = $languages->displayName($track->languageTag);

        return $name === '' ? 'Undetermined' : $name;
    }

    /**
     * @param list<PartTrack> $first
     * @param list<PartTrack> $tracks
     */
    private static function between(array $first, array $tracks, int $part): ?PartDifference
    {
        if (count($first) !== count($tracks)) {
            return new PartDifference(PartDifferenceKind::TrackCount, $part, '', (string) count($first), (string) count($tracks));
        }
        foreach ($tracks as $index => $track) {
            $own = $first[$index];
            if ($track->type !== $own->type) {
                return new PartDifference(PartDifferenceKind::TrackType, $part, 'Track ' . ($index + 1), self::typeName($own->type), self::typeName($track->type));
            }
            $found = self::valueDifference($own, $track);
            if ($found !== null) {
                return new PartDifference($found[0], $part, self::trackName($first, $index), $found[1], $found[2]);
            }
        }

        return null;
    }

    /** @return array{PartDifferenceKind, string, string}|null */
    private static function valueDifference(PartTrack $first, PartTrack $other): ?array
    {
        if ($first->codec !== $other->codec) {
            return [PartDifferenceKind::Codec, $first->codec, $other->codec];
        }
        if (self::differ($first->codecId, $other->codecId)) {
            return [PartDifferenceKind::Codec, (string) $first->codecId, (string) $other->codecId];
        }
        if (self::differ($first->dimensions, $other->dimensions)) {
            return [PartDifferenceKind::Dimensions, (string) $first->dimensions, (string) $other->dimensions];
        }
        if (self::shapesDiffer($first->displayDimensions, $other->displayDimensions)) {
            return [PartDifferenceKind::Dimensions, 'shown at ' . $first->displayDimensions, 'shown at ' . $other->displayDimensions];
        }
        if ($first->type === 'video' && self::frameLengthsDiffer($first->frameNanoseconds, $other->frameNanoseconds)) {
            return [PartDifferenceKind::FrameRate, self::frameRate($first->frameNanoseconds), self::frameRate($other->frameNanoseconds)];
        }
        if (self::differ($first->channels, $other->channels)) {
            return [PartDifferenceKind::Channels, (string) $first->channels, (string) $other->channels];
        }
        if (self::differ($first->sampleRate, $other->sampleRate)) {
            return [PartDifferenceKind::SampleRate, (string) $first->sampleRate, (string) $other->sampleRate];
        }
        if (in_array($first->codec, self::DEPTH_CODECS, true) && self::differ($first->bitsPerSample, $other->bitsPerSample)) {
            return [PartDifferenceKind::BitDepth, (string) $first->bitsPerSample, (string) $other->bitsPerSample];
        }

        return null;
    }

    private static function differ(string|int|null $first, string|int|null $other): bool
    {
        return $first !== null && $other !== null && $first !== $other;
    }

    /** Whether two sizes such as `853x480` have another shape. Containers round one shape to sizes a pixel apart. */
    private static function shapesDiffer(?string $first, ?string $other): bool
    {
        [$firstShape, $otherShape] = [self::shape($first), self::shape($other)];

        return $firstShape !== null && $otherShape !== null && abs($firstShape - $otherShape) / $firstShape > self::SHAPE_TOLERANCE;
    }

    private static function shape(?string $dimensions): ?float
    {
        return preg_match('/^([1-9]\d*)x([1-9]\d*)$/D', (string) $dimensions, $sides) === 1 ? (int) $sides[1] / (int) $sides[2] : null;
    }

    private static function frameLengthsDiffer(?int $first, ?int $other): bool
    {
        return $first !== null && $other !== null && $first > 0 && abs($first - $other) / $first > self::FRAME_TOLERANCE;
    }

    /** A frame length in nanoseconds as frames per second, as `23.976`. */
    private static function frameRate(?int $nanoseconds): string
    {
        return $nanoseconds === null || $nanoseconds <= 0
            ? '0'
            : rtrim(rtrim(sprintf('%.3f', 1_000_000_000 / $nanoseconds), '0'), '.');
    }

    /**
     * The track as a reader counts it: its type, then its number among the tracks of that type.
     *
     * @param list<PartTrack> $tracks
     */
    private static function trackName(array $tracks, int $index): string
    {
        $type = $tracks[$index]->type;
        $number = 0;
        for ($at = 0; $at <= $index; $at++) {
            $number += $tracks[$at]->type === $type ? 1 : 0;
        }

        return ucfirst(self::typeName($type)) . ' track ' . $number;
    }

    private static function typeName(string $type): string
    {
        return $type === 'subtitles' ? 'subtitle' : $type;
    }
}
