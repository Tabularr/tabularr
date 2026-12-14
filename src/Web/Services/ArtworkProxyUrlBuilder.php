<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * Single authority for source-agnostic media artwork URLs.
 *
 * The matching controller walks the configured Servarr/Plex precedence, so
 * callers identify only the canonical media title and requested artwork type.
 */
final class ArtworkProxyUrlBuilder
{
    /** The `source` value that asks the metadata providers for the image. */
    public const string PROVIDER_SOURCE = 'provider';

    /** The `source` value that asks for an album's cover from its own folder. */
    public const string FOLDER_SOURCE = 'folder';

    /**
     * @param string $type One of poster|fanart|banner.
     */
    public function build(?int $mediaTitleId, string $type): string
    {
        if ($mediaTitleId === null || $mediaTitleId <= 0) {
            return '';
        }

        return '/media/' . $mediaTitleId . '/artwork?type=' . $type;
    }

    /**
     * The URL of a title's image from its metadata providers, which a page shows with the
     * provider's credit beside it.
     *
     * @param string $type One of poster|fanart|banner.
     */
    public function buildProvider(?int $mediaTitleId, string $type): string
    {
        $url = $this->build($mediaTitleId, $type);

        return $url === '' ? '' : $url . '&source=' . self::PROVIDER_SOURCE;
    }

    /** The URL of an album's cover from its own folder. */
    public function buildFolder(?int $mediaTitleId): string
    {
        $url = $this->build($mediaTitleId, 'poster');

        return $url === '' ? '' : $url . '&source=' . self::FOLDER_SOURCE;
    }

    /**
     * The URL of a season's poster, from the media servers or, with `$provider`, from the
     * metadata providers.
     */
    public function buildSeason(int $mediaTitleId, int $seasonNumber, bool $provider = false): string
    {
        $url = $seasonNumber < 0 ? '' : $this->build($mediaTitleId, 'poster');

        return $url === '' ? '' : $url . '&season=' . $seasonNumber . ($provider ? '&source=' . self::PROVIDER_SOURCE : '');
    }

    /**
     * The URL of an episode's still, from the media servers or, with `$provider`, from the
     * metadata providers.
     */
    public function buildEpisode(int $mediaTitleId, int $seasonNumber, int $episodeNumber, bool $provider = false): string
    {
        $url = $episodeNumber < 1 ? '' : $this->buildSeason($mediaTitleId, $seasonNumber);

        return $url === '' ? '' : $url . '&episode=' . $episodeNumber . ($provider ? '&source=' . self::PROVIDER_SOURCE : '');
    }
}
