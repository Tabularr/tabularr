<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/** Accumulates one title's export effects and explanations. */
final class ArtworkExportProgress
{
    /** @var list<string> */
    public array $written = [];
    /** @var array<string, string> The trash path of each replaced image, by the path it left. */
    public array $trashed = [];
    /** @var list<array{text: string, action: string}> */
    public array $details = [];
    public bool $failed = false;
    public bool $wouldWrite = false;

    public function build(): ArtworkExportResult
    {
        return new ArtworkExportResult($this->written, $this->trashed, $this->details, $this->failed, $this->wouldWrite);
    }
}
