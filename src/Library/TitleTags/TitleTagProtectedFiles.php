<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Utils\PathNormalizer;

/**
 * Every title and live file the enabled policies protect from one run, read once at its start.
 *
 * A file is protected by its library row, or by its title folder when no scan has read it yet.
 * Each lookup is a hash read, so a run over a whole library pays no query per file.
 */
final class TitleTagProtectedFiles
{
    /** The last title folder asked about, because a run reads its files folder by folder. */
    private ?string $lastTitlePath = null;
    private ?TitleTagProtection $lastTitle = null;

    /**
     * @param array<string, TitleTagProtection> $titles by on-disk key of the title folder
     * @param array<string, TitleTagProtection> $apart by on-disk key of a live file the layout places in another title's folder
     * @param array<string, int> $mediaFileIds by on-disk key of a live file
     */
    public function __construct(
        private readonly array $titles,
        private readonly array $apart,
        private readonly array $mediaFileIds,
    ) {}

    /** The policy that protects this file, or null. `$titlePath` is empty outside every library. */
    public function protectionOf(string $filePath, string $titlePath): ?TitleTagProtection
    {
        if ($this->titles === []) {
            return null;
        }
        if ($titlePath !== $this->lastTitlePath) {
            $this->lastTitlePath = $titlePath;
            $this->lastTitle = $titlePath === '' ? null : ($this->titles[PathNormalizer::onDiskKey($titlePath)] ?? null);
        }
        if ($this->lastTitle !== null) {
            return $this->lastTitle;
        }

        return $this->apart === [] ? null : ($this->apart[PathNormalizer::onDiskKey($filePath)] ?? null);
    }

    /** The library row of a protected file, or 0 when no scan has read it. */
    public function mediaFileIdOf(string $filePath): int
    {
        return $this->mediaFileIds[PathNormalizer::onDiskKey($filePath)] ?? 0;
    }
}
