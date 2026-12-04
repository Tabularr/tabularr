<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * What a media server's change feed, read up to the present, lets a walk of that server leave
 * out of its two checks for files Tabularr tracked since the library's last full walk: the
 * stamp gate's check that walks a library the server reports unchanged, and the Jellyfin and
 * Emby check that sends a proven filtered walk to the full walk. See docs/LIBRARY_SCAN_CONTRACT.md
 * "A file the feed does not name is not on the server yet".
 *
 * A server saves an item when it scans its file, and its feed lists every item it saved since the
 * cursor, so a new file whose title the feed did not name is one the server has not scanned yet,
 * which no walk can find. Such a file waits for the feed to name it, as the owed reads wait, and
 * does not count. Three kinds of file still count, because the feed cannot speak for them:
 *
 * - a file under a title folder the feed named, because the server saved something of that title;
 * - a file under a title folder the pass walks without having asked the server about it by its
 *   stored id, by the id the feed gave, or by a search for its name, such as a title with no movie
 *   or series kind, because the server may have held it long before Tabularr tracked it;
 * - a file of a library the scan fills for the first time on this server, such as one whose
 *   library path was just added, because a first fill exists to find what the server held before.
 *
 * A connection whose feed was not read up to the present has no cover, and its checks count every
 * file as they did before.
 */
final readonly class MediaServerWalkCover
{
    /** @var array<string, true> */
    private array $named;

    /** @var array<string, true> */
    private array $unasked;

    /** @var list<string> */
    private array $firstFills;

    /**
     * @param list<string> $namedTitlePaths every title folder the feed named, as local paths
     * @param list<string> $unaskedTitlePaths the title folders the pass walks without having asked the server about them
     * @param list<string> $firstFillPaths the library roots the scan fills for the first time on this server
     */
    public function __construct(array $namedTitlePaths = [], array $unaskedTitlePaths = [], array $firstFillPaths = [])
    {
        $this->named = self::set($namedTitlePaths);
        $this->unasked = self::set($unaskedTitlePaths);
        $this->firstFills = array_keys(self::set($firstFillPaths));
    }

    /**
     * The same cover with the title folders a pass walks without having asked the server about them.
     *
     * @param list<string> $unaskedTitlePaths
     */
    public function withUnasked(array $unaskedTitlePaths): self
    {
        return new self(array_keys($this->named), [...array_keys($this->unasked), ...$unaskedTitlePaths], $this->firstFills);
    }

    /**
     * The same cover with the library roots the scan fills for the first time.
     *
     * @param list<string> $firstFillPaths
     */
    public function withFirstFills(array $firstFillPaths): self
    {
        return new self(array_keys($this->named), array_keys($this->unasked), [...$this->firstFills, ...$firstFillPaths]);
    }

    /**
     * Whether a library folder holds, or lies under, a library root the scan fills for the first
     * time, which keeps the library's checks as they were without the feed.
     */
    public function fills(string $libraryFolder): bool
    {
        $folder = PathNormalizer::normalize($libraryFolder);
        if ($folder === '') {
            return false;
        }
        foreach ($this->firstFills as $root) {
            if (PathNormalizer::isDescendantOrSelf($root, $folder) || PathNormalizer::isDescendantOrSelf($folder, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the feed named the title folder `$titlePath`, which says the server has saved
     * something of that title since the cursor, so the server has scanned it.
     */
    public function names(string $titlePath): bool
    {
        return isset($this->named[PathNormalizer::normalize($titlePath)]);
    }

    /**
     * Whether a new file still counts toward the check, which is when it lies under a title
     * folder the feed named or one the pass walks without having asked the server about it.
     */
    public function counts(string $filePath): bool
    {
        if ($this->named === [] && $this->unasked === []) {
            return false;
        }
        // Each folder above the file is looked up, because a title folder holds its files at any
        // depth, such as a series folder over its season folders.
        $path = PathNormalizer::normalize($filePath);
        while ($path !== '') {
            if (isset($this->named[$path]) || isset($this->unasked[$path])) {
                return true;
            }
            $slash = strrpos($path, '/');
            if ($slash === false || $slash === 0) {
                return false;
            }
            $path = substr($path, 0, $slash);
        }

        return false;
    }

    /**
     * @param array<array-key, string> $paths
     * @return array<string, true>
     */
    private static function set(array $paths): array
    {
        $set = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $set[$normalized] = true;
            }
        }

        return $set;
    }

    /**
     * This cover as plain values, which a wave 2 lane reads back with {@see fromSaved()}.
     *
     * @return array{named: list<string>, unasked: list<string>, firstFills: list<string>}
     */
    public function toSaved(): array
    {
        return [
            'named' => array_map(strval(...), array_keys($this->named)),
            'unasked' => array_map(strval(...), array_keys($this->unasked)),
            'firstFills' => $this->firstFills,
        ];
    }

    /** The cover {@see toSaved()} wrote, or one that covers nothing from a value of another shape. */
    public static function fromSaved(mixed $saved): self
    {
        if (!is_array($saved)) {
            return new self();
        }

        return new self(
            Cast::toNonEmptyStringList($saved['named'] ?? null),
            Cast::toNonEmptyStringList($saved['unasked'] ?? null),
            Cast::toNonEmptyStringList($saved['firstFills'] ?? null),
        );
    }
}
