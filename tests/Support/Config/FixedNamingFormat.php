<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\Model\NamingFormat;
use App\Core\Files\NamingFormatOfFile;

/** Gives every file the same naming format, or none, as a library that holds no series does. */
final readonly class FixedNamingFormat implements NamingFormatOfFile
{
    public function __construct(private ?NamingFormat $format = null) {}

    public function formatOf(string $path): ?NamingFormat
    {
        return $this->format;
    }
}
