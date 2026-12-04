<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Utils\PathNormalizer;

/**
 * A removal of libraries the guard holds, as the tables and config.json stand now.
 *
 * {@see $fingerprint} names this one state. {@see HeldLibraries} reads one, and
 * {@see \App\Library\Services\LibraryConfigSyncService::settleHeldRemoval()} acts on it while a fresh
 * reading has the same one.
 */
final readonly class HeldRemoval
{
    /** Names this state: the libraries of both stores, and the files that leave with the held ones. */
    public string $fingerprint;

    /** @var list<string> what removing takes out of the tables, named for a reader */
    public array $held;

    /** @var list<string> what keeping takes out of config.json, named for a reader */
    public array $replaced;

    /** @var list<string> the paths keeping writes to config.json that it does not name */
    public array $unnamed;

    /**
     * @param list<Library> $stored     the libraries and work folders of the tables
     * @param list<Library> $configured the libraries and work folders of config.json
     * @param int $files                the live files that leave with the held libraries
     * @param array{mtime: int, hash: string} $signature the config.json that was read
     */
    public function __construct(
        public array $stored,
        public array $configured,
        public int   $files,
        public array $signature,
    ) {
        $this->held = self::named($stored, $configured);
        $this->replaced = self::named($configured, $stored);
        $this->unnamed = self::pathsMissingFrom($configured, $stored);
        $this->fingerprint = sha1(serialize([self::shape($stored), self::shape($configured), $files]));
    }

    /**
     * What of `$from` the other store does not have: a whole library by its name, and a path of a
     * library both have with that path. A name both lists show carries its paths in each.
     *
     * @param list<Library> $from
     * @param list<Library> $other
     * @return list<string>
     */
    private static function named(array $from, array $other): array
    {
        $byId = [];
        $names = [];
        foreach ($other as $library) {
            $byId[$library->id] = $library;
            $names[mb_strtolower($library->name, 'UTF-8')] = true;
        }

        $named = [];
        foreach ($from as $library) {
            $counterpart = $byId[$library->id] ?? null;
            $paths = array_map(static fn(LibraryPath $path): string => $path->path, $library->paths);
            if ($counterpart !== null) {
                $kept = array_map(static fn(LibraryPath $path): string => strtolower(trim($path->path)), $counterpart->paths);
                $paths = array_values(array_filter($paths, static fn(string $path): bool => !in_array(strtolower(trim($path)), $kept, true)));
                if ($paths === [] || $counterpart->refusedPaths !== []) {
                    continue;
                }
            }
            $where = $counterpart !== null || isset($names[mb_strtolower($library->name, 'UTF-8')]) ? $paths : [];
            $named[] = $library->name
                . ($library->isWorkFolder() ? ' (work folder)' : '')
                . ($where === [] ? '' : ' (' . implode(', ', $where) . ')');
        }

        return $named;
    }

    /**
     * The paths of `$from` no library of `$libraries` has.
     *
     * @param list<Library> $libraries
     * @param list<Library> $from
     * @return list<string>
     */
    private static function pathsMissingFrom(array $libraries, array $from): array
    {
        $known = [];
        foreach ($libraries as $library) {
            foreach ($library->paths as $path) {
                $known[PathNormalizer::onDiskKey($path->path)] = true;
            }
        }
        $missing = [];
        foreach ($from as $library) {
            foreach ($library->paths as $path) {
                if (!isset($known[PathNormalizer::onDiskKey($path->path)])) {
                    $missing[] = $path->path;
                }
            }
        }

        return $missing;
    }

    /**
     * @param list<Library> $libraries
     * @return list<array<string, mixed>>
     */
    private static function shape(array $libraries): array
    {
        return array_map(
            static fn(Library $library): array => [...$library->toConfigArray(), 'refused' => $library->refusedPaths],
            $libraries,
        );
    }
}
