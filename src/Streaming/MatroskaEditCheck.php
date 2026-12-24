<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Process\WindowsLongPath;

/**
 * Tells a header that an edit left half written from one that holds together.
 *
 * mkvpropedit takes a part out, writes it again, and only then has the SeekHead name its new place
 * (MKVToolNix, `kax_analyzer.cpp`, `update_element()`). So a kill between two of its writes leaves a SeekHead that
 * names a place where the part no longer stands, a part that no SeekHead names any more, or bytes that
 * are no element. An edit that takes a part out for good, as a person's own MKVToolNix makes, ends with a
 * SeekHead that names it no longer, and is whole. What was so before the edit is never counted against it.
 */
final class MatroskaEditCheck
{
    /** The parts without which a player opens no file, so no program takes them out. */
    private const array IDS_EVERY_FILE_HAS = [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS];

    private function __construct() {}

    /**
     * What the file at `$path`, whose layout was `$before` an edit, shows of that edit now.
     *
     * @param list<int> $writes The IDs of the parts the edit writes, so a change of any other is another program's.
     */
    public static function of(string $path, MatroskaLayout $before, array $writes): MatroskaEditTrace
    {
        $now = MatroskaLayout::read($path);
        $handle = $now === null ? false : @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($now === null || $handle === false) {
            return MatroskaEditTrace::Torn;
        }
        // An edit leaves a part behind the clusters where it stood, or writes it after another one or at the file's end.
        $standing = $now->parts + $now->partsBehindTheClusters($handle, [...array_keys($before->parts), $before->fileBytes]);
        fclose($handle);

        $torn = ($before->clean && !$now->clean) || $now->tracks < $before->tracks;
        $stood = self::placesOf($before->parts);
        $stands = self::placesOf($standing);
        foreach ($stood as $id => $places) {
            $wasNamed = $before->named[$id] ?? false;
            $isNamed = isset($now->named[$id]);
            $places = ['before' => $places, 'now' => $stands[$id] ?? []];
            $isThere = $places['now'] !== [];
            $torn = $torn
                || ($isNamed && !$now->named[$id] && ($before->named[$id] ?? true))
                // A part that no SeekHead names is found only where a player reads on its way to the picture.
                || ($isThere && !$isNamed && ($wasNamed || min($places['now']) > max($places['before'])))
                || count($places['now']) > count($places['before'])
                || (!$isThere && in_array($id, self::IDS_EVERY_FILE_HAS, true));
        }
        $isGone = !isset($stands[MatroskaSegment::ID_TAGS]) && isset($stood[MatroskaSegment::ID_TAGS]) && !isset($before->named[MatroskaSegment::ID_TAGS]);

        return match (true) {
            $torn => self::isChangedSince($before, $standing, $writes) ? MatroskaEditTrace::TornAndChangedSince : MatroskaEditTrace::Torn,
            $isGone && !self::isChangedSince($before, $standing, $writes) => MatroskaEditTrace::TagsGone,
            default => MatroskaEditTrace::Whole,
        };
    }

    /**
     * @param array<int, array{id: int, bytes: int|null}> $parts
     * @return array<int, non-empty-list<int>> Where the parts of each ID stand.
     */
    private static function placesOf(array $parts): array
    {
        $places = [];
        foreach ($parts as $at => ['id' => $id]) {
            $places[$id][] = $at;
        }

        return $places;
    }

    /**
     * Whether a part that the stopped edit does not write has another place or length now, or is gone.
     *
     * @param array<int, array{id: int, bytes: int|null}> $standing
     * @param list<int> $writes
     */
    private static function isChangedSince(MatroskaLayout $before, array $standing, array $writes): bool
    {
        return array_any($before->parts, static fn(array $part, int $at): bool => !in_array($part['id'], $writes, true) && ($standing[$at] ?? null) !== $part);
    }
}
