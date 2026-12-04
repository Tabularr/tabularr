<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\PathNormalizer;

/**
 * The library paths that name one connection, carried by its run so every satellite write
 * checks the same list.
 *
 * The overlap gate admits a whole server library when any of its folders overlaps one of
 * these paths, and a library can also hold folders under a path that names another server or
 * none. {@see MediaServerSatelliteWriter} therefore refuses a file or a title outside them.
 *
 * It remembers the answer for each title it was asked about, because the show-level guid
 * fallback asks once per show and the answer cannot change during one run.
 */
final class MediaServerServedPaths
{
    /** @var array<int, bool> media_title_id to whether its folder sits under a served path */
    private array $titleAnswers = [];

    /** @param list<string> $paths normalized, non-blank */
    private function __construct(public readonly array $paths) {}

    /**
     * Builds the list from {@see \App\MediaServer\Support\MediaServerPathPolicy::pathsFor()}.
     *
     * @param list<string> $paths
     */
    public static function of(array $paths): self
    {
        $normalized = [];
        foreach ($paths as $path) {
            $path = PathNormalizer::normalize($path);
            if ($path !== '') {
                $normalized[$path] = true;
            }
        }

        return new self(array_keys($normalized));
    }

    /** Whether a local file or folder sits under one of the paths, or is one. */
    public function holds(string $localPath): bool
    {
        foreach ($this->paths as $path) {
            if (PathNormalizer::isDescendantOrSelf($localPath, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts of a local folder this connection serves. That is the folder itself when a
     * path holds it, and otherwise every path inside it.
     *
     * @return list<string>
     */
    public function within(string $localFolder): array
    {
        if ($this->holds($localFolder)) {
            return [PathNormalizer::normalize($localFolder)];
        }
        $inside = [];
        foreach ($this->paths as $path) {
            if (PathNormalizer::isDescendantOrSelf($path, $localFolder)) {
                $inside[] = $path;
            }
        }

        return $inside;
    }

    /** The remembered answer for a title, or null when it has not been asked about. */
    public function titleAnswer(int $mediaTitleId): ?bool
    {
        return $this->titleAnswers[$mediaTitleId] ?? null;
    }

    public function rememberTitle(int $mediaTitleId, bool $served): void
    {
        $this->titleAnswers[$mediaTitleId] = $served;
    }
}
