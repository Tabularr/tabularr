<?php

declare(strict_types=1);

namespace Site\Brand;

use Site\Releases\ReleaseFile;

/**
 * One download of the Brand page: its link text, its URL and its size.
 */
final readonly class BrandFile
{
    /**
     * @param string $label The link text, such as `SVG` or `PNG 1200 × 267`.
     * @param int $width The PNG's width in pixels, which orders a version's files, or 0 for an SVG.
     */
    public function __construct(
        public string $label,
        public string $url,
        public int $bytes,
        public int $width = 0,
    ) {}

    public function sizeLabel(): string
    {
        return ReleaseFile::label($this->bytes);
    }
}
