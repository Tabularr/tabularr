<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The folders {@see AppFileBoundary::writeRefusal()} compares a path against, as comparison keys.
 *
 * {@see AppFileBoundary::writeBoundary()} builds it, and reading the environment and normalizing
 * each folder is most of what a write check costs. {@see refusal()} asks the disk nothing, so one
 * value answers every path of a table or a batch for as long as its inputs hold.
 * {@see AppFileBoundary::writeBoundaryKey()} names those inputs.
 */
final readonly class WriteBoundary
{
    /**
     * @param list<array{root: string, entries: array<string, string>}> $dataRoots each spelling of
     *        the data root with the entries no write touches, each entry keyed to its prefix
     * @param array<string, string> $programFolders each spelling of the program folder, keyed to its prefix
     * @param array<string, array{prefix: string, exempt: array<string, string>}> $installedPrograms
     *        each folder of installed programs, with the data roots and the temp folder inside it
     * @param array<string, string> $signInFolders each of this host's {@see SignInFolders::hostFolders()},
     *        keyed to its prefix
     */
    public function __construct(
        private array $dataRoots,
        private array $programFolders,
        private array $installedPrograms,
        private array $signInFolders,
    ) {}

    /** The sentence refusing a write at $path by its spelling, or null when this boundary allows it. */
    public function refusal(string $path): ?string
    {
        $key = AppFileBoundary::comparisonKey($path);
        $keyPrefix = rtrim($key, '/') . '/';
        foreach ($this->dataRoots as $dataRoot) {
            if ($key !== '' && ($dataRoot['root'] === $key || str_starts_with($dataRoot['root'], $keyPrefix))) {
                return 'Tabularr cannot write to ' . $path . ', because it holds Tabularr\'s data folder.';
            }
            if (self::isInsideAny($key, $dataRoot['entries'])) {
                return 'Tabularr cannot write to ' . $path . ', because only a person at the server may change it.';
            }
        }

        if ($this->isInsideProgramFolder($key)) {
            return 'Tabularr cannot write to ' . $path . ', because it is inside Tabularr\'s program folder.';
        }

        if ($this->isInsideInstalledPrograms($key)) {
            return 'Tabularr cannot write to ' . $path . ', because it is inside a folder of installed programs.';
        }

        return SignInFolders::holdsSpelling($key) || self::isInsideAny($key, $this->signInFolders)
            ? 'Tabularr cannot write to ' . $path . ', because ' . SignInFolders::REASON . '.'
            : null;
    }

    /** Whether $key sits in the program folder. A data root kept beside `web/` and `bin/` is not program. */
    private function isInsideProgramFolder(string $key): bool
    {
        foreach ($this->dataRoots as $dataRoot) {
            $root = $dataRoot['root'];
            if ($root !== '' && self::isInside($key, $root, rtrim($root, '/') . '/')) {
                return false;
            }
        }

        return self::isInsideAny($key, $this->programFolders);
    }

    /**
     * Whether $key sits in a folder of installed programs. A data root or the temp folder inside
     * that folder wins over it, and a folder listed inside either still counts.
     */
    private function isInsideInstalledPrograms(string $key): bool
    {
        foreach ($this->installedPrograms as $folder => $program) {
            if (self::isInside($key, (string) $folder, $program['prefix']) && !self::isInsideAny($key, $program['exempt'])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $folders each folder keyed to its prefix */
    private static function isInsideAny(string $key, array $folders): bool
    {
        foreach ($folders as $folder => $prefix) {
            if (self::isInside($key, (string) $folder, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Whether $key is $folder or sits under it, where $prefix is $folder with one trailing slash. */
    private static function isInside(string $key, string $folder, string $prefix): bool
    {
        return $key === $folder || str_starts_with($key, $prefix);
    }
}
