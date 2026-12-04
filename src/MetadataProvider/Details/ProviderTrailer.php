<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * One trailer TheTVDB lists for a title, which is one `metadataprovider_trailers` row.
 */
final readonly class ProviderTrailer
{
    /**
     * @param string $name The trailer's name as TheTVDB gives it, such as `Official Trailer`, or ''.
     * @param string $url The address of the video, an http or https link.
     * @param string $language The ISO 639-2 code of the trailer's language, such as `eng`, or ''.
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $language = '',
    ) {}
}
