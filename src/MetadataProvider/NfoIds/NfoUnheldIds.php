<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\Nfo\Storage\NfoTitleIdRepository;

/**
 * The ids of NFO files that their own provider answered it holds nothing under, which fill no title.
 * See docs/NFO_FILES.md "IDs".
 *
 * An answer stands until the provider answers that it holds the id, or until it expires with the
 * provider's other data. A provider that was not reached answered nothing. Each title whose file names
 * an id is owed a merge before the answer is stored, so a process that ends between the two asks again.
 */
class NfoUnheldIds
{
    public function __construct(
        private readonly MetadataProviderConversionAbsenceRepository $misses,
        private readonly NfoTitleIdRepository $nfoIds,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
        private readonly MetadataProviderTitlesRegistry $titleServices,
    ) {}

    /**
     * Which of the given ids their own provider answered it holds nothing under, by
     * {@see MetadataProviderAnchors::conversionKey()}, each with the provider's type and when it
     * was last asked.
     *
     * @param list<array{kind: MediaKind, scheme: ExternalIdScheme, id: string}> $ids
     * @return Result<array<string, array{type: string, asked_at: string}>>
     */
    public function among(array $ids): Result
    {
        $unheld = [];
        foreach ($ids === [] ? [] : ConnectionRole::MetadataProvider->types() as $type) {
            $own = $this->titleServices->forType($type)?->idScheme();
            $keys = [];
            foreach ($ids as ['kind' => $kind, 'scheme' => $scheme, 'id' => $id]) {
                if ($scheme === $own) {
                    $keys[] = MetadataProviderAnchors::conversionKey($kind, $scheme, $id);
                }
            }
            $misses = $this->misses->missesOfType($type, $keys);
            if ($misses->isFailure()) {
                return $misses;
            }
            foreach ($misses->getValue() as $key => $askedAt) {
                $unheld[$key] ??= ['type' => $type, 'asked_at' => $askedAt];
            }
        }

        return Result::successWithArray($unheld, 'Unheld IDs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Owes a merge of each title whose file names one of the ids, which a provider just answered for.
     *
     * @param list<string> $keys
     * @return Result<null>
     */
    public function answered(ExternalIdScheme $own, array $keys): Result
    {
        $titles = $this->titlesNaming($own, $keys);

        // The merge takes back the id alone, so the stored values no source gives any more stay.
        return $titles->isFailure() ? $titles : $this->owedMerges->owe($titles->getValue(), false);
    }

    /**
     * The titles whose file names an id the connection last answered for before the instant, so the
     * provider is asked again before that answer expires.
     *
     * @return Result<list<int>>
     */
    public function titlesAnsweredBefore(int $connectionId, ExternalIdScheme $own, string $instant): Result
    {
        $keys = $this->misses->missesBefore($connectionId, $instant);

        return $keys->isFailure() ? $keys : $this->titlesNaming($own, $keys->getValue());
    }

    /**
     * @param list<string> $keys
     * @return Result<list<int>>
     */
    private function titlesNaming(ExternalIdScheme $own, array $keys): Result
    {
        $ids = [];
        foreach ($keys as $key) {
            [$kind, $scheme, $id] = explode(':', $key, 3) + ['', '', ''];
            $titleKind = MediaKind::tryFrom($kind)?->titleKind();
            // A refusal is one title's, and another scheme's miss says nothing of the id.
            if ($titleKind !== null && $scheme === $own->value && ctype_digit($id)) {
                $ids[$titleKind][] = $id;
            }
        }
        $titles = [];
        foreach ($ids as $titleKind => $named) {
            $found = $this->nfoIds->titlesNaming($titleKind, [$own->value => $named]);
            if ($found->isFailure()) {
                return $found;
            }
            $titles = [...$titles, ...$found->getValue()];
        }

        return Result::successWithArray(array_values(array_unique($titles)), 'Titles naming IDs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
