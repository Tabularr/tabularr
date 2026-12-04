<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * The naming formats returned by `GET /api/v3/config/naming`.
 *
 * Stamping uses Standard only. Daily and Anime are kept so a pull can warn when they place
 * Custom Formats differently.
 */
final readonly class ServarrNamingConfig
{
    public function __construct(
        public string $type,
        public string $connectionName,
        public string $standardEpisodeFormat,
        public string $dailyEpisodeFormat,
        public string $animeEpisodeFormat,
        public string $standardMovieFormat,
    ) {}

    public function standardLayout(): string
    {
        return $this->type === 'radarr' ? $this->standardMovieFormat : $this->standardEpisodeFormat;
    }

    /**
     * Null when Daily and Anime agree with Standard, or are empty. Otherwise the warning
     * sentence shown on Pull and on connection save.
     */
    public function episodeFormatDisagreement(): ?string
    {
        if ($this->type !== 'sonarr') {
            return null;
        }

        $standard = self::customFormatsSlot($this->standardEpisodeFormat);
        foreach ([$this->dailyEpisodeFormat, $this->animeEpisodeFormat] as $other) {
            if (trim($other) === '') {
                continue;
            }
            if (self::customFormatsSlot($other) !== $standard) {
                return 'Stamps on Daily/Anime episode files may land in a different slot because those '
                    . 'formats place Custom Formats differently than Standard. Tabularr uses '
                    . 'the Standard format\'s position.';
            }
        }

        return null;
    }

    /**
     * Comparable slot: absent, before quality, or after quality.
     */
    public static function customFormatsSlot(string $layout): string
    {
        $cf = stripos($layout, 'Custom Formats');
        if ($cf === false) {
            return 'absent';
        }
        $quality = stripos($layout, 'Quality');
        if ($quality === false) {
            return 'present';
        }

        return $cf < $quality ? 'before_quality' : 'after_quality';
    }
}
