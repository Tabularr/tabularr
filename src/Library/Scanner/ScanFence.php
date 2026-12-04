<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\PathNormalizer;

/**
 * The folders a scan over selected paths may read from the media servers, the media managers,
 * and the metadata providers, which every pass of the scan hands on with its work, so no pass
 * reads a title outside them. docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays
 * inside them" states the rule.
 *
 * A fence holds a title when the title's folder lies at or below one of its folders. The scan
 * builds it from the folders and files it was given and adds the title folder of each one that
 * lies below a title, so a scan of one season folder reads the show that holds it and nothing
 * else, and a library root that holds a scanned folder is never held by it. A fence for every
 * library holds every title, which is what a scan of every library and every task that is not
 * a scan use.
 *
 * A fence over selected paths also knows the libraries it holds whole, which are the libraries
 * whose every path lies at or below one of its folders. A scan reads each such library from the
 * media servers and the media managers as a scan of every library reads it, and stays inside its
 * folders everywhere else, as docs/LIBRARY_SCAN_CONTRACT.md "A scan of a whole library" states.
 * {@see wholeLibraries()} is the part of the fence that holds them.
 *
 * Only the scan builds a fence over selected paths, which `ScanWorkStaysInsideItsPathsRule`
 * enforces, and scan code hands a media server, a media manager, or a metadata provider no plain
 * path, only the fence or the {@see ScanPaths} it selected, so a pass added later cannot leave
 * the paths either.
 */
final readonly class ScanFence
{
    /**
     * @param list<string>|null $paths the normalized folders the fence holds, or null for every library
     * @param list<string> $wholeLibraryPaths the normalized paths of the libraries the fence holds whole
     */
    private function __construct(private ?array $paths, private array $wholeLibraryPaths = []) {}

    /** A fence that holds every title, for a scan of every library and for a task that is not a scan. */
    public static function everyLibrary(): self
    {
        return new self(null);
    }

    /**
     * A fence that holds no title, for a read that may ask about no title beyond the ones it was
     * given, such as a sync of one folder that lists no media manager's catalog.
     */
    public static function nothing(): self
    {
        return new self([]);
    }

    /**
     * A fence over the scan's selected folders and files, each given with the title folder that
     * holds it where it lies below one. An empty list holds nothing. `$libraries` lists the paths
     * of each library, as {@see librariesOf()} reads them, and the fence holds whole each library
     * whose every path it holds.
     *
     * @param list<string> $paths
     * @param list<list<string>> $libraries
     */
    public static function selected(array $paths, array $libraries = []): self
    {
        $normalized = [];
        foreach ($paths as $path) {
            $path = PathNormalizer::normalize($path);
            if ($path !== '') {
                $normalized[$path] = true;
            }
        }
        $fence = new self(array_map(strval(...), array_keys($normalized)));
        $whole = [];
        foreach ($libraries as $libraryPaths) {
            $libraryPaths = array_values(array_filter(array_map(PathNormalizer::normalize(...), $libraryPaths), static fn(string $path): bool => $path !== ''));
            if ($fence->holdsAll($libraryPaths)) {
                foreach ($libraryPaths as $libraryPath) {
                    $whole[$libraryPath] = true;
                }
            }
        }

        return $whole === [] ? $fence : new self($fence->paths, array_map(strval(...), array_keys($whole)));
    }

    /**
     * The paths of each configured library, which {@see selected()} takes to learn the libraries
     * a scan holds whole.
     *
     * @return list<list<string>>
     */
    public static function librariesOf(LibraryRegistry $registry): array
    {
        $libraries = [];
        foreach ($registry->getLibraries() as $library) {
            $paths = [];
            foreach ($library->paths as $path) {
                $paths[] = $path->path;
            }
            if ($paths !== []) {
                $libraries[] = $paths;
            }
        }

        return $libraries;
    }

    /**
     * The fence a scan's lane process saved with {@see toSaved()}, which is the same fence its
     * scan built.
     */
    public static function fromSaved(mixed $saved): self
    {
        if (!is_array($saved) || !array_key_exists('paths', $saved) || $saved['paths'] === null) {
            return self::everyLibrary();
        }
        $whole = array_values(array_filter(is_array($saved['whole'] ?? null) ? $saved['whole'] : [], is_string(...)));

        return self::selected(array_values(array_filter(is_array($saved['paths']) ? $saved['paths'] : [], is_string(...))), $whole === [] ? [] : [$whole]);
    }

    /** @return array{paths: list<string>|null, whole: list<string>} */
    public function toSaved(): array
    {
        return ['paths' => $this->paths, 'whole' => $this->wholeLibraryPaths];
    }

    /** Whether the fence holds every title, as a scan of every library does. */
    public function coversEveryLibrary(): bool
    {
        return $this->paths === null;
    }

    /**
     * The part of the fence that holds whole libraries: every library for a fence of every
     * library, and otherwise the paths of the libraries the fence holds whole, which hold nothing
     * when it holds no library whole. A scan reads what this part holds as a scan of every library
     * reads it, which is each media server library that lies over those paths in full and the
     * catalog of each media manager that serves them.
     */
    public function wholeLibraries(): self
    {
        return $this->paths === null ? $this : new self($this->wholeLibraryPaths, $this->wholeLibraryPaths);
    }

    /** Whether the fence holds at least one library whole, as a fence of every library does. */
    public function holdsAWholeLibrary(): bool
    {
        return $this->paths === null || $this->wholeLibraryPaths !== [];
    }

    /**
     * The folders the fence holds, or null for every library.
     *
     * @return list<string>|null
     */
    public function paths(): ?array
    {
        return $this->paths;
    }

    /** Whether the folder or file lies at or below one of the fence's folders. */
    public function holds(string $path): bool
    {
        if ($this->paths === null) {
            return true;
        }
        if (trim($path) === '') {
            return false;
        }
        foreach ($this->paths as $fencePath) {
            if (PathNormalizer::isDescendantOrSelf($path, $fencePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the fence holds each of the paths, so a read of all of them stays inside it. A
     * library root holds a scanned folder below it and is held only by a scan of that root or a
     * folder above it.
     *
     * @param list<string> $paths
     */
    public function holdsAll(array $paths): bool
    {
        return $paths !== [] && array_all($paths, $this->holds(...));
    }

    /**
     * The paths the fence holds, in their order, each once.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function keep(array $paths): array
    {
        $kept = [];
        foreach ($paths as $path) {
            if ($this->holds($path)) {
                $kept[$path] = true;
            }
        }

        return array_map(strval(...), array_keys($kept));
    }

    /**
     * The paths the fence holds, as the value a scan hands a media server, a media manager, or a
     * metadata provider.
     *
     * @param list<string> $paths
     */
    public function select(array $paths): ScanPaths
    {
        return ScanPaths::inside($this, $paths);
    }
}
