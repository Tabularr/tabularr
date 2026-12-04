<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * Decides the disc and track each song of one album is stored as, from its tag, its file name
 * and the media servers. See docs/METADATA_SOURCES.md "Music tags".
 *
 * When two songs' tags give the same disc and track, the album's tags collide, and every song
 * whose file name starts with a number takes the name's number. Collections built from singles
 * do this, each song keeping its single's track 1.
 *
 * Otherwise the tag wins, except for a song whose file name starts with a number, differs
 * from the tag, and every media server listing the song agrees with the name. A name's number
 * that would land on another song's position is dropped again, so that rule never makes a
 * collision.
 */
final class AlbumTrackNumbers
{
    /**
     * @param list<AlbumTrackFile> $files
     * @return array<int, array{disc: int, track: int}> keyed by file id; a file with no number
     *         from either source is absent
     */
    public static function decide(array $files): array
    {
        if (self::tagsCollide($files)) {
            $positions = [];
            foreach ($files as $file) {
                $position = $file->namePosition() ?? $file->tagPosition();
                if ($position !== null) {
                    $positions[$file->fileId] = $position;
                }
            }

            return $positions;
        }

        $positions = [];
        $renamed = [];
        foreach ($files as $file) {
            $tag = $file->tagPosition();
            $name = $file->namePosition();
            if ($name !== null && $name !== $tag && $file->serversAgreeWithName()) {
                $positions[$file->fileId] = $name;
                $renamed[$file->fileId] = $tag;
                continue;
            }
            if ($tag !== null) {
                $positions[$file->fileId] = $tag;
            }
        }

        return self::withoutNewCollisions($positions, $renamed);
    }

    /** @param list<AlbumTrackFile> $files */
    private static function tagsCollide(array $files): bool
    {
        $seen = [];
        foreach ($files as $file) {
            $tag = $file->tagPosition();
            if ($tag === null) {
                continue;
            }
            $key = $tag['disc'] . '.' . $tag['track'];
            if (isset($seen[$key])) {
                return true;
            }
            $seen[$key] = true;
        }

        return false;
    }

    /**
     * Returns each song that took its name's number to its tag's while two songs share a
     * position. Each pass returns at least one song, so the loop ends.
     *
     * @param array<int, array{disc: int, track: int}> $positions
     * @param array<int, array{disc: int, track: int}|null> $renamed each renamed song's tag position
     * @return array<int, array{disc: int, track: int}>
     */
    private static function withoutNewCollisions(array $positions, array $renamed): array
    {
        while ($renamed !== []) {
            $holders = [];
            foreach ($positions as $fileId => $position) {
                $holders[$position['disc'] . '.' . $position['track']][] = $fileId;
            }
            $returned = false;
            foreach ($holders as $fileIds) {
                if (count($fileIds) < 2) {
                    continue;
                }
                foreach ($fileIds as $fileId) {
                    if (!array_key_exists($fileId, $renamed)) {
                        continue;
                    }
                    $tag = $renamed[$fileId];
                    unset($renamed[$fileId]);
                    if ($tag === null) {
                        unset($positions[$fileId]);
                    } else {
                        $positions[$fileId] = $tag;
                    }
                    $returned = true;
                }
            }
            if (!$returned) {
                break;
            }
        }

        return $positions;
    }
}
