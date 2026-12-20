<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

/** A cover picture taken out of a Matroska file, with the file name and MIME type it is attached under. */
final readonly class MatroskaCover
{
    public function __construct(
        public string $path,
        public string $name,
        public string $mimetype,
    ) {}
}
