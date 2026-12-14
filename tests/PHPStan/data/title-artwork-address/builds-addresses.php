<?php

declare(strict_types=1);

namespace App\Fixture\TitleArtwork;

use App\Fixture\TitleArtwork\Builder;

final class PageThatBuildsItsOwnPoster
{
    public function __construct(private readonly Builder $urls) {}

    public function poster(int $id): string
    {
        return $this->urls->build($id, 'poster');
    }

    public function written(int $id): string
    {
        return '/media/' . $id . '/artwork?type=poster';
    }

    public function interpolated(int $id): string
    {
        return "/media/{$id}/artwork?type=fanart";
    }

    public function notTheRoute(): string
    {
        return 'https://artworks.thetvdb.com/banners/posters/1.jpg';
    }
}
