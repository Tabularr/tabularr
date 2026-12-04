<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/** The files and explanations produced by one title export. */
final readonly class ArtworkExportResult
{
    /**
     * @param list<string> $written
     * @param list<string> $trashed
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
