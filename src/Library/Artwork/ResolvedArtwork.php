<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\ImageCache\CoverImage;

/** An image and the display name of the connection that supplied it. */
final readonly class ResolvedArtwork
{
    public function __construct(public CoverImage $image, public string $sourceName) {}
}
