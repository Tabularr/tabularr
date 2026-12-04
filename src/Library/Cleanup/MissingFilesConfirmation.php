<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * What a scan read while a refusal stood. The files already marked missing there when a person's
 * scan began its walk stop counting against automatic scans.
 */
final readonly class MissingFilesConfirmation
{
    /**
     * @param string $at When the walk began.
     * @param list<string> $paths The folders it read. No path means every library.
     * @param list<string> $unread The folders in them it could not read.
     */
    public function __construct(
        public string $at,
        public array $paths = [],
        public array $unread = [],
    ) {}

    /** @param array<mixed> $stored */
    public static function fromStored(array $stored): self
    {
        return new self(Cast::toString($stored['at'] ?? ''), self::strings($stored['paths'] ?? []), self::strings($stored['unread'] ?? []));
    }

    /** @return array{at: string, paths: list<string>, unread: list<string>} */
    public function toStored(): array
    {
        return ['at' => $this->at, 'paths' => $this->paths, 'unread' => $this->unread];
    }

    public function readEveryLibrary(): bool
    {
        return $this->paths === [] && $this->unread === [];
    }

    /** Whether it read all that `$earlier` did, so that one says nothing more. */
    public function replaces(self $earlier): bool
    {
        if ($this->unread !== [] || $earlier->paths === []) {
            return $this->readEveryLibrary();
        }
        foreach ($earlier->paths as $path) {
            if (!$this->covers($path)) {
                return false;
            }
        }

        return true;
    }

    /** Whether it is small enough to keep among the confirmations of a standing refusal. */
    public function canBeKept(): bool
    {
        return count($this->paths) <= SettingsRegistry::BULK_DELETE_GUARD_CONFIRMED_FOLDERS
            && count($this->unread) <= SettingsRegistry::BULK_DELETE_GUARD_CONFIRMED_FOLDERS;
    }

    /**
     * The parts of `$folder` it did not read: the folder itself, or the folders in it that could
     * not be read. No folder names every library.
     *
     * @return list<string>
     */
    public function unreadPartsOf(?string $folder): array
    {
        if ($folder === null) {
            return $this->unread;
        }
        if (!$this->covers($folder)) {
            return [$folder];
        }

        return array_values(array_filter(
            $this->unread,
            static fn(string $unread): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $unread),
        ));
    }

    /** Whether a file marked missing at `$deletedAt` was already missing when this read its folder. */
    public function confirms(string $deletedAt, string $path): bool
    {
        return $deletedAt < $this->at && $this->covers($path);
    }

    private function covers(string $path): bool
    {
        return ($this->paths === [] || self::isBeneathAny($path, $this->paths)) && !self::isBeneathAny($path, $this->unread);
    }

    /** @param list<string> $folders */
    private static function isBeneathAny(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($folder, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        $strings = array_map(static fn(mixed $value): string => Cast::toString($value), is_array($values) ? $values : []);

        return array_values(array_filter($strings, static fn(string $value): bool => $value !== ''));
    }
}
