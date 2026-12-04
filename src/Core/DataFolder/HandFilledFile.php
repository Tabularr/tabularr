<?php

declare(strict_types=1);

namespace App\Core\DataFolder;

/** One file of a {@see HandFilledFolder}, with the bytes read and their fingerprint. */
final readonly class HandFilledFile
{
    public function __construct(
        public string $name,
        public string $path,
        public string $contents,
        public string $sha256,
    ) {}
}
