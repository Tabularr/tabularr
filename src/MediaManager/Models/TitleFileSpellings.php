<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * The live files of some titles, found by {@see PathNormalizer::onDiskKey()} of their NFC
 * form rather than by their stored bytes.
 *
 * A Sonarr or Radarr on Windows keeps a file name's old letter case after a case-only
 * rename, so its path misses the exact `media_files.file_path` match. A service also builds
 * a series folder from its composed title while the disk may hold the folder decomposed.
 * Two stored files with one key match nothing, because the key cannot tell which of them
 * the service means.
 */
final readonly class TitleFileSpellings
{
    /**
     * @param array<string, array{media_file_id: int, media_title_id: int, file_path: string}|null> $byKey null marks a key two files share
     */
    private function __construct(
        private array        $byKey,
        private HostPlatform $platform,
    ) {}

    /**
     * Keys the files by their on-disk spelling on the given host.
     *
     * @param list<array{media_file_id: int, media_title_id: int, file_path: string}> $files
     */
    public static function fromFiles(array $files, HostPlatform $platform): self
    {
        $byKey = [];
        foreach ($files as $file) {
            $key = PathNormalizer::onDiskKey(PathNormalizer::composed($file['file_path']), $platform);
            $byKey[$key] = array_key_exists($key, $byKey) ? null : $file;
        }

        return new self($byKey, $platform);
    }

    /**
     * The one live file a candidate names on disk, or null when none or several do.
     *
     * @param list<string> $candidates
     * @return array{media_file_id: int, media_title_id: int, file_path: string}|null
     */
    public function find(array $candidates): ?array
    {
        $found = null;
        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            $key = PathNormalizer::onDiskKey(PathNormalizer::composed($candidate), $this->platform);
            if (!array_key_exists($key, $this->byKey)) {
                continue;
            }
            $file = $this->byKey[$key];
            if ($file === null || ($found !== null && $found['media_file_id'] !== $file['media_file_id'])) {
                return null;
            }
            $found = $file;
        }

        return $found;
    }
}
