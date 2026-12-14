<?php

declare(strict_types=1);

namespace Tests\Support\MetadataProvider;

use App\Core\Models\Result;
use App\MetadataProvider\SearchMatchHolds;

/**
 * The titles a test holds back as matched only by search, with no database: each held title's id
 * and the providers that hold it, and the title each library file belongs to. {@see none()} holds
 * nothing back, which is what a test of a file writer that is not about the hold passes.
 */
final class FixedSearchMatchHolds extends SearchMatchHolds
{
    /** @var list<int> the titles {@see heldBy()} was asked about, in order */
    public array $asked = [];

    /**
     * @param array<int, list<string>> $titles each held title's providers, by title id
     * @param array<int, int> $fileTitles each library file's title, by file id
     */
    public function __construct(
        private readonly array $titles = [],
        private readonly array $fileTitles = [],
        private readonly bool $fails = false,
    ) {}

    public static function none(): self
    {
        return new self();
    }

    #[\Override]
    public function heldBy(int $titleId): Result
    {
        $this->asked[] = $titleId;
        if ($this->fails) {
            return Result::databaseFailure('The library could not be read.');
        }

        return Result::successWithArray($this->titles[$titleId] ?? []);
    }

    #[\Override]
    public function heldByFile(int $mediaFileId): Result
    {
        return $this->heldBy($this->fileTitles[$mediaFileId] ?? 0);
    }

    #[\Override]
    public function heldFiles(array $mediaFileIds): Result
    {
        $held = [];
        foreach ($mediaFileIds as $fileId) {
            $names = $this->titles[$this->fileTitles[$fileId] ?? 0] ?? [];
            if ($names !== []) {
                $held[$fileId] = $names;
            }
        }

        return $this->fails ? Result::databaseFailure('The library could not be read.') : Result::successWithArray($held);
    }
}
