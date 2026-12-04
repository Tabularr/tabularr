<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\PathNormalizer;

/**
 * The titles whose stored media-server rows one pass may update, carried by its run.
 *
 * A plain scan's pass may update the titles it found or changed, which are the titles under
 * its scope paths: the ledger's title folders, the owed files' title folders and the root of a
 * library no scan filled. A walk lists a whole library, and every other title it lists keeps
 * its rows for Scan & Update, as docs/LIBRARY_SCAN_CONTRACT.md "A pass writes only what
 * changed" says. A refreshing pass, or one with no scope, may update every title.
 *
 * It remembers the answer for each title, because a show's leaves ask once each. A first scan's
 * scope holds every title folder it found, so a lookup reads the folder and its ancestors in a
 * set rather than every scope path.
 */
final class MediaServerUpdateScope
{
    /** @var array<int, bool> media_title_id to whether the pass may update its rows */
    private array $titleAnswers = [];

    /** @var array<string, true> the scope paths as a set */
    private readonly array $pathSet;

    /** @param list<string>|null $paths normalized, non-blank, or null for every title */
    private function __construct(public readonly ?array $paths)
    {
        $set = [];
        foreach ($paths ?? [] as $path) {
            $set[$path] = true;
        }
        $this->pathSet = $set;
    }

    /** @param list<string>|null $scopePaths */
    public static function of(bool $refreshes, ?array $scopePaths): self
    {
        if ($refreshes || $scopePaths === null) {
            return new self(null);
        }
        $normalized = [];
        foreach ($scopePaths as $path) {
            $path = PathNormalizer::normalize($path);
            if ($path !== '') {
                $normalized[$path] = true;
            }
        }

        return new self(array_keys($normalized));
    }

    /** Whether the pass may update every title, so no title needs a lookup. */
    public function coversEveryTitle(): bool
    {
        return $this->paths === null;
    }

    /**
     * Whether a title folder lies under one of the scope paths, or is one, by the rule of
     * {@see PathNormalizer::isDescendantOrSelf()}: the folder or the part before one of its
     * separators is a scope path.
     */
    public function holds(string $titlePath): bool
    {
        if ($this->paths === null) {
            return true;
        }
        $path = PathNormalizer::normalize($titlePath);
        if ($path === '') {
            return false;
        }
        if (isset($this->pathSet[$path])) {
            return true;
        }
        for ($slash = strpos($path, '/', 1); $slash !== false; $slash = strpos($path, '/', $slash + 1)) {
            if (isset($this->pathSet[substr($path, 0, $slash)])) {
                return true;
            }
        }

        return false;
    }

    /** The remembered answer for a title, or null when it has not been asked about. */
    public function titleAnswer(int $mediaTitleId): ?bool
    {
        return $this->paths === null ? true : ($this->titleAnswers[$mediaTitleId] ?? null);
    }

    public function rememberTitle(int $mediaTitleId, bool $updates): void
    {
        $this->titleAnswers[$mediaTitleId] = $updates;
    }
}
