<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\ValueObjects\TitleMetadata;

/**
 * The immutable per-file value object built up in stages during `LibraryScanner::scan()`.
 *
 * Its fields are assembled in three stages through `with*()` copy methods:
 *
 *   1. `readScannedFile()` sets filePath, fileSize, fileMtime, filename, fileExtension and
 *      titlePath.
 *   2. `withEdgeHash()` sets edgeHash, on the slow path.
 *   3. `withParsedMetadata()` sets titleMetadata, mediaKind, the volume and entry
 *      numbers, and now. A null mediaKind there is a path with no kind.
 *
 * It is the single typed carrier passed between the per-file helper methods of the scan loop,
 * and it is immutable, so a change is a `with*()` copy rather than a setter. See
 * docs/CODING_STANDARDS.md.
 */
final readonly class ScannedFile
{
    public function __construct(
        public string         $filePath,
        public int            $fileSize,
        public int            $fileMtime,
        public string         $filename,
        public string         $fileExtension,
        public string         $titlePath,
        public ?string        $edgeHash = null,
        public ?TitleMetadata $titleMetadata = null,
        public ?MediaKind     $mediaKind = null,
        public ?int           $volumeNumber = null,
        /** @var list<int> */
        public array          $entryNumbers = [],
        /** @var list<int> */
        public array          $absoluteNumbers = [],
        public ?string        $now = null,
    ) {}

    public function withEdgeHash(?string $edgeHash): self
    {
        return new self(
            $this->filePath,
            $this->fileSize,
            $this->fileMtime,
            $this->filename,
            $this->fileExtension,
            $this->titlePath,
            $edgeHash,
            $this->titleMetadata,
            $this->mediaKind,
            $this->volumeNumber,
            $this->entryNumbers,
            $this->absoluteNumbers,
            $this->now,
        );
    }

    /**
     * @param list<int> $entryNumbers
     * @param list<int> $absoluteNumbers
     */
    public function withParsedMetadata(
        TitleMetadata $titleMetadata,
        ?MediaKind    $mediaKind,
        ?int          $volumeNumber,
        array         $entryNumbers,
        string        $now,
        array         $absoluteNumbers = [],
    ): self {
        /** @var list<int> $normalizedEntries */
        $normalizedEntries = [];
        foreach ($entryNumbers as $entryNumber) {
            if ($entryNumber > 0 && !in_array($entryNumber, $normalizedEntries, true)) {
                $normalizedEntries[] = $entryNumber;
            }
        }

        /** @var list<int> $normalizedAbsoluteNumbers */
        $normalizedAbsoluteNumbers = [];
        foreach ($absoluteNumbers as $absoluteNumber) {
            if ($absoluteNumber > 0) {
                $normalizedAbsoluteNumbers[] = $absoluteNumber;
            }
        }

        return new self(
            $this->filePath,
            $this->fileSize,
            $this->fileMtime,
            $this->filename,
            $this->fileExtension,
            $this->titlePath,
            $this->edgeHash,
            $titleMetadata,
            $mediaKind,
            $volumeNumber,
            $normalizedEntries,
            $normalizedAbsoluteNumbers,
            $now,
        );
    }
}
