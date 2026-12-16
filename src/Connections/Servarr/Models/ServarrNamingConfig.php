<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Config\Model\MediaKind;
use App\Config\Model\NamingFormat;

/**
 * The naming formats returned by `GET /api/v3/config/naming`.
 *
 * `$folderFormats` holds the folder formats by their field in the answer, such as
 * `seriesFolderFormat`, which the File Naming page's Naming Formats copy with the file formats.
 */
final readonly class ServarrNamingConfig
{
    /**
     * @param array<string, string> $folderFormats
     * @param bool|null $renames Whether Rename Episodes, or Rename Movies, is checked in the media manager's Media Management settings, null when the answer did not say.
     */
    public function __construct(
        public string $type,
        public string $connectionName,
        public string $standardEpisodeFormat,
        public string $dailyEpisodeFormat,
        public string $animeEpisodeFormat,
        public string $standardMovieFormat,
        public array $folderFormats = [],
        public ?bool $renames = null,
    ) {}

    /**
     * Every format of this media manager the Naming Formats hold, by its field in the answer, as
     * `standardEpisodeFormat`. A folder format the answer left out reads empty.
     *
     * @return array<string, string>
     */
    public function formats(): array
    {
        $formats = [];
        foreach (NamingFormat::ofKind($this->type === 'radarr' ? MediaKind::Movie : MediaKind::Series) as $format) {
            $formats[$format->apiField()] = match ($format) {
                NamingFormat::StandardEpisode => $this->standardEpisodeFormat,
                NamingFormat::DailyEpisode    => $this->dailyEpisodeFormat,
                NamingFormat::AnimeEpisode    => $this->animeEpisodeFormat,
                NamingFormat::StandardMovie   => $this->standardMovieFormat,
                default                       => $this->folderFormats[$format->apiField()] ?? '',
            };
        }

        return $formats;
    }

    public function standardLayout(): string
    {
        return $this->type === 'radarr' ? $this->standardMovieFormat : $this->standardEpisodeFormat;
    }
}
