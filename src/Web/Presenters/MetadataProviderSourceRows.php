<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;

/**
 * The metadata provider rows of Explore Library's Sources section, chosen from the counts a
 * statistics payload keeps for each provider type and title kind.
 *
 * The payload counts every kind a provider holds records of, and a row counts only the kinds the
 * Movie Matching and Series Matching settings require that provider for, which
 * {@see \App\MetadataProvider\RequiredProviders::kindsByType()} answers for Metadata Matches too.
 * The choice is made each time the panel draws, so a saved change to either setting shows at once
 * and the two pages agree on what a provider is needed for. A provider Tabularr cannot ask, which
 * {@see \App\Config\Registry\ProviderAvailability::sourceKeys()} leaves out, gets no row, because
 * the media table says it is not connected and the row's link would list no title.
 */
final class MetadataProviderSourceRows
{
    /**
     * One row for each provider type that can be asked and is required for a kind the scope
     * holds, in the order of the provider types, with the totals of those kinds summed.
     *
     * @param mixed $coverage the payload's `metadata_provider_coverage`, `{type: {kind: {total, linked}}}`
     * @param array<string, list<string>> $requiredKinds the `media_titles.kind` values each type is required for
     * @param list<string> $usableTypes the provider types Tabularr can ask
     * @return list<array{type: string, kinds: non-empty-list<string>, total: int, linked: int}>
     */
    public static function rows(mixed $coverage, array $requiredKinds, array $usableTypes): array
    {
        if (!is_array($coverage)) {
            return [];
        }

        $rows = [];
        foreach (MetadataProviderColumnGroups::types() as $type) {
            $byKind = $coverage[$type] ?? null;
            if (!is_array($byKind) || !in_array($type, $usableTypes, true)) {
                continue;
            }
            $kinds = [];
            $total = 0;
            $linked = 0;
            foreach ($requiredKinds[$type] ?? [] as $kind) {
                $counts = $byKind[$kind] ?? null;
                if (!is_array($counts) || Cast::toInt($counts['total'] ?? 0) <= 0) {
                    continue;
                }
                $kinds[] = $kind;
                $total += Cast::toInt($counts['total'] ?? 0);
                $linked += Cast::toInt($counts['linked'] ?? 0);
            }
            if ($kinds !== []) {
                $rows[] = ['type' => $type, 'kinds' => $kinds, 'total' => $total, 'linked' => min($linked, $total)];
            }
        }

        return $rows;
    }
}
