<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\TitleDetailFields;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Nfo\Source\NfoColumnGroups;
use App\Web\Models\MediaQueryState;

/**
 * Builds the {@see FlatSortPlan} that pages an unscoped flat table by a key that lives on a
 * title, volume, entry or file satellite, reading the key once per source row rather than
 * once per file.
 */
final class FlatSortPlanBuilder
{
    /** Builds source-grain sort keys for an unscoped, bounded flat page. */
    public static function buildFlatSortPlan(MediaQueryState $state): ?FlatSortPlan
    {
        if ($state->view !== 'flat' || $state->perPage === null
            || $state->q !== '' || $state->path !== '' || $state->type !== 'all'
            || $state->scopeLibraryIds() !== [] || $state->taskResultJobId !== null
            || $state->filterRules !== [] || $state->materializedFilterSets !== []
            || $state->filterMembership !== null || $state->titleExtentPath !== null || $state->waitingSortSql !== null
            || MediaTableOrdering::usesNaturalOrder($state)
            || in_array(MediaTableOrdering::indexedSortKey($state->sort), [
                'created_at', 'filename', 'size', 'duration', 'file.file_path', 'file.file_extension',
                'file.created_at', 'file.file_mtime',
            ], true)
        ) {
            return null;
        }

        $meta = MediaTableOrdering::resolveSortColumnMeta($state->sort);
        if ($meta === null) {
            return null;
        }
        $key = Cast::toString($meta['key'] ?? '');
        $group = Cast::toString($meta['group'] ?? '');
        $rowKey = Cast::toString($meta['row_key'] ?? '');
        $projection = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$key]);
        if ($rowKey === '' || count($projection) !== 1) {
            return null;
        }

        $source = self::flatSortSource($group, $key, $state);
        if ($source === null) {
            return null;
        }
        [$grain, $sourceId, $from] = $source;
        $where = $source[3] ?? '';
        $quotedKey = '"' . str_replace('"', '""', $rowKey) . '"';
        $sortExpression = match ($state->sort) {
            'title' => $quotedKey . ' COLLATE NOCASE',
            'duration' => $quotedKey,
            default => MediaTableOrdering::buildDynamicSortExpression($state),
        };
        // The source's own table and alias lead every FROM, so joining it on nothing gives the one
        // row of NULLs the ordinary sort reads for a file that has no source row. Every other join
        // joins on nothing too, which reads the same NULLs, because a calculated column's join
        // would otherwise count the whole library to join none of it.
        $nothing = preg_match('/\A[a-z_]+ [a-z_]+/', $from, $base) === 1
            ? '(SELECT 1 AS one) no_source LEFT JOIN ' . $base[0] . ' ON 0'
                . preg_replace('/ ON (?!0 )/', ' ON 0 AND ', substr($from, strlen($base[0])))
            : null;

        return new FlatSortPlan(
            'SELECT source_id, ' . $sortExpression . ' AS k FROM (SELECT '
            . $sourceId . ' AS source_id, ' . $projection[0] . ' FROM ' . $from . $where . ') sort_source',
            $nothing === null ? 'SELECT NULL AS k' : 'SELECT ' . $sortExpression . ' AS k FROM (SELECT ' . $projection[0] . ' FROM ' . $nothing . ') sort_source',
            $grain,
            !in_array($state->sort, ['title', 'duration'], true),
            $grain !== 'file',
        );
    }

    /**
     * The grain, the source id, and the FROM of a sort, and for a source a connection feeds, the
     * WHERE that keeps only the rows of connections in use. A row of a connection that is off sorts
     * as a file with no source row.
     *
     * @return array{0: string, 1: string, 2: string, 3?: string}|null
     */
    private static function flatSortSource(string $group, string $key, MediaQueryState $state): ?array
    {
        if ($group === 'title' || $group === 'mediamanager_title'
            || (MediaServerColumnGroups::parse($group)['grain'] ?? '') === 'title'
            || MetadataProviderColumnGroups::isGrain($group, 'title')
            || $group === NfoColumnGroups::TITLE
        ) {
            $joins = '';
            if ($group === 'mediamanager_title') {
                $joins = ' LEFT JOIN mediamanager_titles mmt ON mmt.id = '
                    . MediaManagerWinningRow::titleWinningIdSubquery('mt.id');
            } elseif ($group !== 'title') {
                $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
                $joins = ' ' . implode(' ', MediaTableJoins::mediaServerJoinsForGrain($dependencies, 'title'));
            }
            if (MetadataProviderColumnGroups::isGrain($group, 'title')) {
                $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
                $joins = ' ' . implode(' ', MediaTableJoins::metadataProviderJoinsForGrain($dependencies, 'title'));
            }
            if ($group === NfoColumnGroups::TITLE) {
                $joins = ' ' . MediaTableJoins::nfoJoin(MediaTableJoins::composeDependencies([$group], [], [], true), $group);
            }
            $details = MediaTableJoins::readsTitleDetails([$key], []) ? TitleDetailFields::joinSql('mt') : '';
            return ['title', 'mt.id', 'media_titles mt' . $details . $joins];
        }

        if ($group === 'calc_title') {
            $field = substr($key, strlen('calc_title.'));
            $joins = CalculatedFieldCatalog::derivedJoins(
                CalculatedFieldCatalog::derivedTablesFor('calc_title', $field),
                $state->useMaterializedCalcRollups,
            );
            $joins = str_replace('mi.media_title_id', 'mt.id', implode(' ', $joins));
            $expression = CalculatedFieldCatalog::expression('calc_title', $field) ?? '';
            if (str_contains($joins . $expression, 'mf.') || str_contains($joins . $expression, 'mi.')
                || str_contains($joins . $expression, 'me.') || str_contains($joins . $expression, 'mei_primary.')
            ) {
                return null;
            }
            $details = in_array('title_details', CalculatedFieldCatalog::resolveRequirements([$key])['needs'], true)
                ? TitleDetailFields::joinSql('mt')
                : '';
            return ['title', 'mt.id', 'media_titles mt' . $details . ' ' . $joins];
        }

        if ($group === 'entry') {
            return ['entry', 'me.id', 'media_entries me LEFT JOIN media_volumes mvo ON mvo.id = me.media_volume_id'];
        }
        if ($group === 'mediamanager_entry') {
            return ['entry', 'me.id', 'media_entries me LEFT JOIN mediamanager_entries mme ON mme.id = '
                . MediaManagerWinningRow::entryWinningIdSubquery('me.id')];
        }
        if ((MediaServerColumnGroups::parse($group)['grain'] ?? '') === 'entry') {
            $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
            $joins = str_replace(
                'mei_primary.media_entry_id',
                'me.id',
                implode(' ', MediaTableJoins::mediaServerJoinsForGrain($dependencies, 'entry')),
            );
            return ['entry', 'me.id', 'media_entries me ' . $joins];
        }
        if ($group === NfoColumnGroups::ENTRY) {
            return ['entry', 'me.id', 'media_entries me ' . MediaTableJoins::nfoJoin(MediaTableJoins::composeDependencies([$group], [], [], true), $group)];
        }
        foreach (['entry', 'match'] as $providerGrain) {
            if (MetadataProviderColumnGroups::isGrain($group, $providerGrain)) {
                $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
                return ['entry', 'me.id', 'media_entries me '
                    . implode(' ', MediaTableJoins::metadataProviderJoinsForGrain($dependencies, $providerGrain))];
            }
        }
        if ($group === 'calc_entry') {
            $field = substr($key, strlen('calc_entry.'));
            $joins = CalculatedFieldCatalog::derivedJoins(
                CalculatedFieldCatalog::derivedTablesFor('calc_entry', $field),
                $state->useMaterializedCalcRollups,
            );
            // These counts are of a file's own line, because a line of two episodes counts the files of both.
            $joins = str_replace('mf.media_item_id', 'mi.id', implode(' ', $joins));
            $expression = CalculatedFieldCatalog::expression('calc_entry', $field) ?? '';
            if (str_contains($joins . $expression, 'mf.') || str_contains($joins . $expression, 'me.')
                || str_contains($joins . $expression, 'mei_primary.')
            ) {
                return null;
            }
            return ['item', 'mi.id', 'media_items mi ' . $joins];
        }
        if ($group === 'volume') {
            return ['volume', 'mvo.id', 'media_volumes mvo'];
        }
        if ($group === 'mediamanager_volume') {
            return ['volume', 'mvo.id', 'media_volumes mvo LEFT JOIN mediamanager_volumes mmv ON mmv.id = '
                . MediaManagerWinningRow::volumeWinningIdSubquery('mvo.id')];
        }
        if ((MediaServerColumnGroups::parse($group)['grain'] ?? '') === 'volume') {
            $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
            $joins = str_replace(
                'me.media_volume_id',
                'mvo.id',
                implode(' ', MediaTableJoins::mediaServerJoinsForGrain($dependencies, 'volume')),
            );
            return ['volume', 'mvo.id', 'media_volumes mvo ' . $joins];
        }
        if ($group === NfoColumnGroups::VOLUME) {
            return ['volume', 'mvo.id', 'media_volumes mvo ' . MediaTableJoins::nfoJoin(MediaTableJoins::composeDependencies([$group], [], [], true), $group)];
        }
        if (MetadataProviderColumnGroups::isGrain($group, 'volume')) {
            $dependencies = MediaTableJoins::composeDependencies([$group], [], [], true);
            $joins = str_replace(
                'me.media_title_id',
                'mvo.media_title_id',
                implode(' ', MediaTableJoins::metadataProviderJoinsForGrain($dependencies, 'volume')),
            );
            return ['volume', 'mvo.id', 'media_volumes mvo ' . $joins];
        }
        if ($group === 'calc_volume') {
            $field = substr($key, strlen('calc_volume.'));
            $joins = CalculatedFieldCatalog::derivedJoins(
                CalculatedFieldCatalog::derivedTablesFor('calc_volume', $field),
                $state->useMaterializedCalcRollups,
            );
            $joins = str_replace('me.media_volume_id', 'mvo.id', implode(' ', $joins));
            $expression = CalculatedFieldCatalog::expression('calc_volume', $field) ?? '';
            if (str_contains($joins . $expression, 'mf.') || str_contains($joins . $expression, 'mi.')
                || str_contains($joins . $expression, 'me.') || str_contains($joins . $expression, 'mei_primary.')
            ) {
                return null;
            }
            return ['volume', 'mvo.id', 'media_volumes mvo ' . $joins];
        }

        $fileGroups = [
            'general' => ['mediainfo_general_tracks mg', 'mg.media_file_id'],
            'mediamanager_file' => ['mediamanager_files mmf', 'mmf.media_file_id', ' WHERE ' . ConnectionInUseSql::predicate('mmf.connection_id')],
            'release' => ['media_file_releases mfr', 'mfr.media_file_id'],
            'music' => ['mediainfo_music_tags mm', 'mm.media_file_id'],
        ];
        if (isset($fileGroups[$group])) {
            return ['file', $fileGroups[$group][1], $fileGroups[$group][0], $fileGroups[$group][2] ?? ''];
        }

        return null;
    }
}
