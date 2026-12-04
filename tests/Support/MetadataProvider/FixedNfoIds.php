<?php

declare(strict_types=1);

namespace Tests\Support\MetadataProvider;

use App\Core\Models\Result;
use App\MetadataProvider\NfoIds\NfoIdConflict;
use App\MetadataProvider\NfoIds\NfoIdSources;
use Override;

/** An {@see NfoIdSources} whose NFO files anchor no title and contradict the sources as given. */
final class FixedNfoIds extends NfoIdSources
{
    /** @param list<NfoIdConflict> $conflicts */
    private function __construct(private readonly array $conflicts)
    {
        // Parent dependencies are not constructed. Every read is overridden below.
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param list<NfoIdConflict> $conflicts */
    public static function conflicting(array $conflicts): self
    {
        return new self($conflicts);
    }

    #[Override]
    public function withFileIds(array $sources): Result
    {
        return Result::successWithArray($sources);
    }

    #[Override]
    public function conflicts(int $mediaTitleId): Result
    {
        return Result::successWithArray($this->conflicts);
    }

    #[Override]
    public function conflictsOf(array $mediaTitleIds): Result
    {
        return Result::successWithArray($this->conflicts === [] ? [] : array_fill_keys($mediaTitleIds, $this->conflicts));
    }
}
