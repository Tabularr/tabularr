<?php

declare(strict_types=1);

namespace Site\Changelog;

/**
 * The parsed changelog: every version, newest first, as `ChangelogReader` prepares it.
 *
 * @phpstan-import-type VersionArray from ChangelogVersion
 * @phpstan-type ChangelogArray list<VersionArray>
 */
final readonly class Changelog
{
    /**
     * @param list<ChangelogVersion> $versions
     */
    public function __construct(
        public array $versions,
    ) {}

    /**
     * @param ChangelogArray $data
     */
    public static function fromArray(array $data): self
    {
        return new self(array_map(ChangelogVersion::fromArray(...), $data));
    }

    public function find(string $slug): ?ChangelogVersion
    {
        foreach ($this->versions as $version) {
            if ($version->slug === $slug) {
                return $version;
            }
        }

        return null;
    }
}
