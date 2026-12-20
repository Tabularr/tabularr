<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

/**
 * What a file name itself states of a release, as Sonarr or Radarr reads it. Null and '' stand for what
 * the name does not state, which the media manager fills in from somewhere else.
 */
final readonly class ServarrNameReading
{
    /**
     * @param array<string, mixed>|null $quality The quality the name states, or a part of it.
     * @param bool $hasSource Whether the name states where the release is from, such as WEBDL, rather than a resolution alone.
     * @param bool $hasResolution Whether the name states a resolution, such as 1080p, rather than a source alone.
     * @param array<string, mixed>|null $revision
     * @param list<array<string, mixed>>|null $languages
     */
    public function __construct(
        public ?array $quality = null,
        public bool $hasSource = false,
        public bool $hasResolution = false,
        public ?array $revision = null,
        public ?array $languages = null,
        public string $releaseGroup = '',
        public string $edition = '',
    ) {}
}
