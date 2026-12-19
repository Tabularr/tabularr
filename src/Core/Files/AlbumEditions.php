<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The edition each song of one album is stored on, where two releases of the album hold a song at
 * the same disc and number, as docs/MEDIA_IDENTITY.md "Two releases in one album folder" says.
 *
 * A track is the song, told apart by its edition as well as its disc and number. Most albums hold one
 * release, and every song is on the album's own edition, the empty one. When two songs at one disc
 * and number come from different releases, the song of the release that holds most of the album's
 * songs stays on the empty edition, and each other song goes to the edition of its own release, named
 * by its MusicBrainz release ID, else by its album tag. A tie between releases goes to the release of
 * the song with the lowest file ID, the one found first. Songs are told apart by their release IDs
 * when every song at the place has one, else by their album tags, compared without case, when every
 * song there has one, and are left together otherwise, because nothing then says they are not one
 * song. Only a song at a place it shares with another release moves, so a release's songs that hold
 * a place of their own stay where they are.
 *
 * The scan's {@see \App\Library\Identity\MusicTagIdentityRefiner} and the schema step that split the
 * tracks already shared ask this one class, so a scan after the update decides every album as the
 * update did.
 */
final class AlbumEditions
{
    /**
     * @param array<int, array{release: ?string, album: ?string}> $songs Every song of the album, by file ID.
     * @param list<list<int>> $places The file IDs of the songs that share each disc and number.
     * @return array<int, string> The edition of each song that leaves the empty edition, by file ID.
     */
    public static function decide(array $songs, array $places): array
    {
        $ranks = ['release' => self::ranks($songs, 'release'), 'album' => self::ranks($songs, 'album')];
        $editions = [];
        foreach ($places as $place) {
            $place = array_values(array_filter($place, static fn(int $fileId): bool => isset($songs[$fileId])));
            if (count($place) < 2) {
                continue;
            }
            $basis = self::basis($songs, $place);
            if ($basis === null) {
                continue;
            }
            $keys = [];
            foreach ($place as $fileId) {
                $keys[$fileId] = (string) self::key($songs[$fileId], $basis);
            }
            if (count(array_unique($keys)) < 2) {
                continue;
            }
            $staying = null;
            foreach (array_unique($keys) as $key) {
                if ($staying === null || $ranks[$basis][$key] < $ranks[$basis][$staying]) {
                    $staying = $key;
                }
            }
            foreach ($keys as $fileId => $key) {
                if ($key !== $staying) {
                    $editions[$fileId] = self::name($songs[$fileId]);
                }
            }
        }

        return $editions;
    }

    /**
     * What tells the songs at one place apart: their release IDs when every one has one, else their
     * album tags when every one has one, else nothing.
     *
     * @param array<int, array{release: ?string, album: ?string}> $songs
     * @param list<int> $place
     */
    private static function basis(array $songs, array $place): ?string
    {
        foreach (['release', 'album'] as $basis) {
            $all = true;
            foreach ($place as $fileId) {
                if (self::key($songs[$fileId], $basis) === null) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return $basis;
            }
        }

        return null;
    }

    /**
     * Each release's rank in the album, 0 for the release that holds most songs, a tie going to the
     * release of the lowest file ID.
     *
     * @param array<int, array{release: ?string, album: ?string}> $songs
     * @return array<string, int>
     */
    private static function ranks(array $songs, string $basis): array
    {
        /** @var array<string, array{int, int}> $counts the songs of each release and its lowest file ID */
        $counts = [];
        foreach ($songs as $fileId => $song) {
            $key = self::key($song, $basis);
            if ($key === null) {
                continue;
            }
            $counts[$key] = [($counts[$key][0] ?? 0) + 1, min($counts[$key][1] ?? $fileId, $fileId)];
        }
        uasort($counts, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_flip(array_map(strval(...), array_keys($counts)));
    }

    /** @param array{release: ?string, album: ?string} $song */
    private static function key(array $song, string $basis): ?string
    {
        $value = trim((string) $song[$basis]);

        return $value === '' ? null : mb_strtolower($value);
    }

    /**
     * The name of a song's edition: its release ID, else its album tag.
     *
     * @param array{release: ?string, album: ?string} $song
     */
    private static function name(array $song): string
    {
        $release = trim((string) $song['release']);

        return $release !== '' ? $release : trim((string) $song['album']);
    }
}
