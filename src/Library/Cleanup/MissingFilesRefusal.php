<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * One scan {@see MissingFilesGuard} refused, kept for Settings, Status until a later scan reads
 * its folders and is not refused.
 */
final readonly class MissingFilesRefusal
{
    /**
     * @param string $at When it was refused.
     * @param list<string> $paths The folders still to be read. No path means every library.
     * @param int $files The files it would have marked missing.
     * @param int $liveTotal The live files it was measured against.
     * @param int $earlier The files automatic scans marked before it, or 0 when its own were past the limit.
     * @param list<string>|null $unread The folders it could not read, where none of its files are,
     *        or null when they are too many to keep.
     */
    public function __construct(
        public string $at,
        public array $paths,
        public int $files,
        public int $liveTotal,
        public int $earlier,
        public ?array $unread = [],
    ) {}

    /**
     * @param list<string> $paths
     * @param list<string> $unread
     */
    public static function of(string $at, array $paths, array $unread, BulkDeletionAssessment $assessment): self
    {
        return new self(
            $at,
            $paths,
            $assessment->affected,
            $assessment->liveTotal,
            $assessment->tripsAlone() ? 0 : $assessment->earlier,
            count($unread) > SettingsRegistry::BULK_DELETE_GUARD_CONFIRMED_FOLDERS ? null : $unread,
        );
    }

    /** @param array<mixed> $stored */
    public static function fromStored(array $stored): self
    {
        $unread = $stored['unread'] ?? null;

        return new self(
            Cast::toString($stored['at'] ?? ''),
            self::strings($stored['paths'] ?? []),
            Cast::toInt($stored['files'] ?? 0),
            Cast::toInt($stored['live_total'] ?? 0),
            Cast::toInt($stored['earlier'] ?? 0),
            is_array($unread) ? self::strings($unread) : null,
        );
    }

    /** @return array{at: string, paths: list<string>, files: int, live_total: int, earlier: int, unread: list<string>|null} */
    public function toStored(): array
    {
        return [
            'at' => $this->at,
            'paths' => $this->paths,
            'files' => $this->files,
            'live_total' => $this->liveTotal,
            'earlier' => $this->earlier,
            'unread' => $this->unread,
        ];
    }

    /** Whether it says what `$other` does, at whatever time. */
    public function repeats(self $other): bool
    {
        return clone($this, ['at' => $other->at]) == $other;
    }

    /**
     * What is left to read after a scan read `$read`, or null when nothing is. A folder that
     * could not be read when the scan was refused holds none of its files, so it is not waited
     * for. One that can no longer be read stands for the folder around it.
     */
    public function after(MissingFilesConfirmation $read): ?self
    {
        if ($this->paths === [] && $read->paths !== []) {
            return $this;
        }
        $left = [];
        foreach ($this->paths === [] ? [null] : $this->paths as $path) {
            $parts = array_values(array_filter($read->unreadPartsOf($path), fn(string $part): bool => $part === $path || !$this->knewUnread($part)));
            array_push($left, ...($path !== null && count($parts) > SettingsRegistry::BULK_DELETE_GUARD_REFUSED_FOLDERS ? [$path] : $parts));
        }

        return $left === [] ? null : $this->overFolders($left);
    }

    private function knewUnread(string $folder): bool
    {
        return $this->unread === null
            || array_any($this->unread, static fn(string $unread): bool => PathNormalizer::isAncestorOrEqualOnDisk($unread, $folder));
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return array_values(array_map(static fn(mixed $value): string => Cast::toString($value), is_array($values) ? $values : []));
    }

    /** @param list<string> $paths */
    public function overFolders(array $paths): self
    {
        return clone($this, ['paths' => $paths]);
    }

    /** This refusal standing for an earlier one too, until a scan reads every library. */
    public function overEveryLibrary(): self
    {
        return $this->overFolders([]);
    }
}
