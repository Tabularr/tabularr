<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Web\Services\Files\MediaInfoVersionReader;

/**
 * Which two versions of a file Compare opens, and the row each of them is read from.
 *
 * A rename, a move, and a file that came back write another row for a version that was there, with the
 * same size and checksum. Nothing is kept for the row the version left, so a version is read from
 * whichever row of its content on its line still has the file on the disk, its copy in the trash, or the
 * MediaInfo that was kept when it was replaced.
 *
 * The next version is the next one with other content. Where none of its rows can be read, Compare does
 * not open, because against a later version it would show the changes of two steps as one.
 *
 * @phpstan-type Version = array{line: string, content: string, ended_at: string, extension: string, is_live: bool, readable_copy: bool, has_snapshot: bool}
 */
final readonly class ComparableVersions
{
    /** @var list<int> The ids in the order the versions ended, a live one last. */
    private array $order;

    /** @param array<int, Version> $versions by id, where `ended_at` is when the row was closed and empty while it is live */
    public function __construct(private array $versions)
    {
        $ids = array_keys($versions);
        usort($ids, static fn(int $a, int $b): int => [$versions[$a]['ended_at'] === '', $versions[$a]['ended_at'], $a] <=> [$versions[$b]['ended_at'] === '', $versions[$b]['ended_at'], $b]);
        $this->order = $ids;
    }

    /** Whether the two rows hold one version, which stood at two paths or at two times. */
    public function sameContent(int $one, int $other): bool
    {
        return ($this->versions[$one]['content'] ?? null) === ($this->versions[$other]['content'] ?? '');
    }

    /** The first row after `$id` on its line with other content, or 0 when `$id` is the last version. */
    public function next(int $id): int
    {
        $after = false;
        foreach ($this->order as $other) {
            if ($after && $this->versions[$other]['line'] === $this->versions[$id]['line'] && !$this->sameContent($id, $other)) {
                return $other;
            }
            $after = $after || $other === $id;
        }

        return 0;
    }

    /**
     * The row the version of `$id` is read from, or 0 when no row of it can be read: its own, or else the
     * live file, then a copy in the trash, then kept MediaInfo, and of several the one nearest to it.
     */
    public function readFrom(int $id): int
    {
        $version = $this->versions[$id] ?? null;
        if ($version === null || self::readRank($version) !== null) {
            return $version === null ? 0 : $id;
        }
        $place = (int) array_search($id, $this->order, true);
        $best = null;
        foreach ($this->order as $otherPlace => $other) {
            $rank = $this->versions[$other]['line'] === $version['line'] && $this->sameContent($id, $other) ? self::readRank($this->versions[$other]) : null;
            if ($rank !== null && ($best === null || [$rank, abs($otherPlace - $place)] < $best[0])) {
                $best = [[$rank, abs($otherPlace - $place)], $other];
            }
        }

        return $best[1] ?? 0;
    }

    /** Whether Compare opens between the two versions, which are two subtitle files or two video or audio files that can both be read. */
    public function opens(int $older, int $newer): bool
    {
        $before = $this->readFrom($older);
        $after = $this->readFrom($newer);

        return $before > 0 && $after > 0 && !$this->sameContent($older, $newer)
            && CueListLoader::canRead($this->versions[$before]['extension']) === CueListLoader::canRead($this->versions[$after]['extension']);
    }

    /**
     * Whether Compare opens a split's parts against the original, which keeps no MediaInfo, so it is read
     * from the file or its copy in the trash.
     */
    public function opensSplit(int $original): bool
    {
        $version = $this->versions[$this->readFrom($original)] ?? null;

        return $version !== null && MediaInfoVersionReader::reads($version['extension']) && ($version['is_live'] || $version['readable_copy']);
    }

    /**
     * How well a row can be read: 0 for the live file, 1 for a copy in the trash, 2 for kept MediaInfo,
     * which a subtitle file has none of, and null for a row that cannot be read.
     *
     * @param Version $version
     */
    private static function readRank(array $version): ?int
    {
        $subtitle = CueListLoader::canRead($version['extension']);

        return match (true) {
            !$subtitle && !MediaInfoVersionReader::reads($version['extension']) => null,
            $version['is_live'] => 0,
            $version['readable_copy'] => 1,
            $version['has_snapshot'] && !$subtitle => 2,
            default => null,
        };
    }
}
