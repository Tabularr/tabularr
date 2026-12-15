<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/** The files and explanations produced by one title export. */
final readonly class ArtworkExportResult
{
    /**
     * @param list<string> $written
     * @param array<string, string> $trashed the trash path of each replaced image, by the path it left
     * @param list<array{text: string, action: string}> $details
     */
    public function __construct(
        public array $written = [],
        public array $trashed = [],
        public array $details = [],
        public bool $failed = false,
        public bool $wouldWrite = false,
    ) {}
}
