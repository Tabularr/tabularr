<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\MetadataProviderTitleSources;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\Nfo\Storage\NfoTitleIdRepository;

/**
 * Gives titles the ids their NFO files may anchor them by, judged by what the other sources name.
 * See docs/METADATA_PROVIDERS.md "An ID from an NFO file".
 */
class NfoIdSources
{
    public function __construct(
        private readonly NfoTitleIdRepository $nfoIds,
        private readonly MetadataProviderSourceIdRepository $sourceIds,
        private readonly MetadataSourcePrecedence $precedence,
        private readonly NfoRecordIds $records,
    ) {}

    /**
     * The given titles with their NFO files' ids.
     *
     * @param array<int, MetadataProviderTitleSources> $sources
     * @return Result<array<int, MetadataProviderTitleSources>>
     */
    public function withFileIds(array $sources): Result
    {
        $named = $this->nfoIds->idsFor(array_keys($sources));
        if ($named->isFailure()) {
            return $named;
        }
        foreach ($named->getValue() as $titleId => $ids) {
            $judgment = NfoIdJudgment::of($sources[$titleId]->idsBySource, $ids->ids);
            $sources[$titleId] = $sources[$titleId]->withFileIds(array_diff_key($judgment->usable, $ids->repeated));
        }

        return Result::successWithArray($sources, 'NFO IDs judged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids of the title's NFO file that a media manager, a media server, a provider's record, or the
     * folder contradicts.
     *
     * @return Result<list<NfoIdConflict>>
     */
    public function conflicts(int $mediaTitleId): Result
    {
        $conflicts = $this->conflictsOf([$mediaTitleId]);

        return $conflicts->isFailure()
            ? $conflicts
            : Result::successWithArray($conflicts->getValue()[$mediaTitleId] ?? [], 'NFO ID conflicts read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The same for each of the given titles that has any, by title id.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<array<int, non-empty-list<NfoIdConflict>>>
     */
    public function conflictsOf(array $mediaTitleIds): Result
    {
        $named = $this->nfoIds->idsFor($mediaTitleIds);
        if ($named->isFailure()) {
            return $named;
        }
        $sources = $named->getValue() === []
            ? Result::successWithArray([], '', LogLevel::Debug)
            : $this->sourceIds->sourcesFor(array_keys($named->getValue()), MetadataProviderTitleSync::sourceOrderOf($this->precedence));
        if ($sources->isFailure()) {
            return $sources;
        }
        $records = $named->getValue() === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->records->of(array_keys($named->getValue()));
        if ($records->isFailure()) {
            return $records;
        }
        $out = [];
        foreach ($named->getValue() as $titleId => $ids) {
            $title = $sources->getValue()[$titleId] ?? null;
            $idsBySource = $title->idsBySource ?? [];
            $judgment = NfoIdJudgment::of($idsBySource, $ids->ids);
            $usable = array_diff_key($judgment->usable, $ids->repeated);
            $folder = NfoIdJudgment::withFolder($idsBySource, $usable, $title->titlePath ?? '');
            $record = NfoIdJudgment::withRecords($idsBySource, $usable, $records->getValue()[$titleId] ?? [], $folder);
            $conflicts = [...$judgment->conflicts, ...$record, ...$folder];
            if ($conflicts !== []) {
                $out[$titleId] = $conflicts;
            }
        }

        return Result::successWithArray($out, 'NFO ID conflicts read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
