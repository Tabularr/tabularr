<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Merge\MetadataSourceCounts;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\VideoResolution;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\PageResolvedFields;
use App\MediaTable\Fields\VideoBitrateColumn;
use App\Web\Models\MediaTableRow;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterValueConditions;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;

/**
 * Fills the columns of a page of rows that the row query leaves to PHP: multi-track values,
 * remote ids and JSON lists as names, and the style rules the database decides.
 *
 * It reads no setting and no connection, so the Media Table and the preset preview share it.
 * {@see MediaRowEnricher} supplies what the app's settings decide.
 */
class MediaRowColumnResolver
{
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaRowEnrichmentRepository $mediaRowEnrichmentRepository,
        private readonly MediaManagerLookupRepository $mediaManagerLookupRepository,
        private readonly FilterConditionBuilder $filterConditionBuilder,
    ) {}

    /**
     * Resolves what a file's own columns show beyond the row's statement, each through one read
     * for the page: `file.library_id` becomes the library's name, and `entry.volume_plus_entry`,
     * whose statement holds the number of the first episode, gets every episode of a file that
     * holds several, under {@see EpisodeOrdinal::EPISODES}.
     *
     * Each lookup runs only when its column is present in $visibleColumnKeys, so an
     * unselected column never costs an extra query.
     *
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @param callable(): array<int, string> $libraryNames The names by library id, read only when the column shows.
     * @return list<MediaTableRow>
     */
    public function resolveFileColumnLookups(array $rows, array $visibleColumnKeys, callable $libraryNames): array
    {
        if ($rows === []) {
            return $rows;
        }
        if (in_array('entry.' . EpisodeOrdinal::FIELD, $visibleColumnKeys, true)) {
            $this->attachEpisodes($rows);
        }

        $needsLibrary = in_array('file.library_id', $visibleColumnKeys, true);

        if (!$needsLibrary) {
            return $rows;
        }

        $libraryMap = $libraryNames();

        foreach ($rows as $row) {
            if (array_key_exists('col_file_library_id', $row->extra)) {
                $id = Cast::toInt($row->extra['col_file_library_id']);
                $row->extra['col_file_library_id'] = $libraryMap[$id] ?? Cast::toString($id);
            }
        }

        return $rows;
    }

    /**
     * Keeps every episode or track of the rows whose file holds several, as a season or disc and a
     * number each. A read that fails is logged and leaves the first episode, which the row has.
     *
     * @param list<MediaTableRow> $rows
     */
    private function attachEpisodes(array $rows): void
    {
        $read = $this->mediaRowEnrichmentRepository
            ->fetchEpisodesOfSeveral(array_values(array_unique(array_map(static fn(MediaTableRow $row): int => $row->id, $rows))))
            ->log($this->resultHandler, __METHOD__);
        $episodes = $read->isSuccess() ? $read->getValue() : [];
        foreach ($rows as $row) {
            if (isset($episodes[$row->id])) {
                $row->extra['col_entry_' . EpisodeOrdinal::FIELD . EpisodeOrdinal::EPISODES] = $episodes[$row->id];
            }
        }
    }

    /**
     * Batch-fetches and pivots the multi-track video, audio and text column values for a
     * page of rows. MediaTableQueryBuilder does not emit correlated subqueries for them.
     * See baseSelectSql() and buildSingleRowQuery().
     *
     * It runs after the repository has returned one row per file, and issues one
     * `WHERE media_file_id IN (...)` query per visible multi-track group. It never joins,
     * because a JOIN multiplies row counts and breaks the LIMIT and OFFSET pagination math
     * upstream, the folder view's interleaved pagination included.
     *
     * A column whose tracks have a label also keeps the form it does not show, under
     * {@see MediaColumnReferenceCatalog::unshownFormKey()}, so a style reads the stored value and
     * the label as a filter does, whichever the setting shows.
     *
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @param bool $friendlyLabels Whether a MediaInfo value shows as its friendly label.
     * @return list<MediaTableRow>
     */
    public function resolveMultiTrackColumns(array $rows, array $visibleColumnKeys, bool $friendlyLabels): array
    {
        if ($rows === []) {
            return $rows;
        }

        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys($visibleColumnKeys);
        if ($partition['multiTrack'] === []) {
            return $rows;
        }

        $mediaFileIds = array_values(array_unique(array_map(static fn(MediaTableRow $r): int => $r->id, $rows)));

        foreach ($partition['multiTrack'] as $group => $groupInfo) {
            /** @var array{table: string, columns: array<string, string[]>, rowKeys: array<string, string>} $groupInfo */
            $groupStartedAt = $this->monotonicClock->now();
            $rawColumns = array_values(array_unique(array_merge(...array_values($groupInfo['columns']))));
            // The Bitrate column reads where each track's figure comes from too, for its tooltip.
            $bitrateRowKey = $group === 'video' ? ($groupInfo['rowKeys']['bit_rate'] ?? null) : null;
            if ($bitrateRowKey !== null) {
                $rawColumns[] = VideoBitrateColumn::SOURCE_FIELD;
            }

            $fetchResult = $this->mediaRowEnrichmentRepository
                ->fetchMultiTrackColumns($group, $groupInfo['table'], $rawColumns, $mediaFileIds)
                ->log($this->resultHandler, __METHOD__);

            if ($fetchResult->isFailure()) {
                // This is best effort. A failed batch fetch leaves this group's
                // multi-track cells empty rather than failing the whole row fetch, which
                // matches the tolerance the Servarr and file lookups above have.
                continue;
            }
            $tracksByFileId = $fetchResult->getValue();

            foreach ($rows as $row) {
                $tracks = $tracksByFileId[$row->id] ?? [];
                if ($bitrateRowKey !== null) {
                    $why = VideoBitrateColumn::tooltip(array_map(static fn(array $track): ?string => RowCast::nullableString($track[VideoBitrateColumn::SOURCE_FIELD] ?? null), $tracks));
                    if ($why !== '') {
                        $row->extra[$bitrateRowKey . PageResolvedFields::WHY] = $why;
                    }
                }
                foreach ($groupInfo['columns'] as $outputColumn => $rawCols) {
                    $rowKey = $groupInfo['rowKeys'][$outputColumn];
                    $shown = $this->pivotMultiTrackValue(Cast::toString($group), $outputColumn, $tracks, $friendlyLabels);
                    $row->extra[$rowKey] = $shown;
                    if (MediaInfoDisplayLabels::translates(Cast::toString($group), $outputColumn)) {
                        $unshown = $this->pivotMultiTrackValue(Cast::toString($group), $outputColumn, $tracks, !$friendlyLabels);
                        if ($unshown !== $shown) {
                            $row->extra[MediaColumnReferenceCatalog::unshownFormKey($rowKey)] = $unshown;
                        }
                    }
                }
            }

            $groupMs = ($this->monotonicClock->now() - $groupStartedAt) * 1000;
            $this->logger->debug(sprintf(
                'Multi-track columns for %s in %.2fms (files=%d).',
                $group,
                $groupMs,
                count($mediaFileIds),
            ), LogCategory::forClass(self::class));
        }

        return $rows;
    }

    /**
     * Decides in SQL which rows a style rule on a General-grain `extra` or `misc` column
     * matches, because the rendered cell cannot answer it.
     *
     * That projection is capped at
     * {@see MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP} characters. See
     * {@see MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn()}. A style evaluated
     * against the cell text therefore sees a preview and answers "no match" for every
     * document whose key sits past the cap. On the production library that is 518 of the
     * 607 files carrying `"IsTruncated"`, so a damaged-file badge decorates 89 files where
     * the identically worded filter finds 607. Reading the full documents into PHP is not
     * the alternative, because a single `misc` reaches 829 KB.
     *
     * There is one query per rule, scoped to this page's ids, which is an index seek per
     * file and 0.4 ms for a 100-row page. The result reaches the evaluator as a match set
     * that decides that rule for those rows. A rule whose query fails gets no set and keeps
     * its in-memory evaluation, degrading to the preview rather than losing the page, which
     * is the tolerance {@see resolveMultiTrackColumns()} applies to its batch fetch.
     *
     * The multi-track grains need none of this. Their `extra` and `misc` top out at a
     * measured 828 characters, reach the row uncapped through the batch fetch above, and
     * are matched from the row value.
     *
     * @param list<int> $mediaFileIds
     * @param string[] $visibleColumnKeys
     */
    public function resolveJsonBlobStyleMatches(array $mediaFileIds, array $visibleColumnKeys, StyleEvaluator $styleEvaluator): void
    {
        foreach ($visibleColumnKeys as $columnKey) {
            $parts = explode('.', $columnKey, 2);
            if (count($parts) !== 2) {
                continue;
            }
            [$group, $column] = $parts;
            if (!MediaColumnReferenceCatalog::isTruncatedJsonPreviewColumn($group, $column)) {
                continue;
            }

            foreach ($styleEvaluator->rulesFor($columnKey) as $entry) {
                $rule = $entry['rule'];
                $negated = FilterValueConditions::isNegativeOperator($rule->operator);
                $startedAt = $this->monotonicClock->now();

                // The column reference is the catalog's physical column, qualified by its
                // table, and only `extra` and `misc` reach here. The rule's values are bound
                // inside the builder.
                $condition = $this->filterConditionBuilder->buildJsonBlobCondition(
                    $group,
                    $column,
                    (string) SqlIdentifier::quote(
                        MediaColumnReferenceCatalog::fieldTable($group, $column)
                        . '.' . MediaColumnReferenceCatalog::physicalColumn($group, $column),
                    ),
                    FilterValueConditions::positiveOperator($rule->operator),
                    $rule->values,
                    new SqlPlaceholderAllocator(),
                );
                if ($condition === null) {
                    continue;
                }

                $matchResult = $this->mediaRowEnrichmentRepository
                    ->fetchJsonBlobStyleMatches($group, $condition, $mediaFileIds)
                    ->log($this->resultHandler, __METHOD__);
                if ($matchResult->isFailure()) {
                    continue;
                }

                /** @var array<int, true> $matched */
                $matched = $matchResult->getValue();
                if ($negated) {
                    // The files outside the positive form's set, one with no track row included.
                    $matched = array_diff_key(array_fill_keys($mediaFileIds, true), $matched);
                }
                $styleEvaluator->applyMatchSet($entry['ref'], $matched);

                $this->logger->debug(sprintf(
                    'JSON style match for %s (%s) in %.2fms (files=%d, matched=%s).',
                    $columnKey,
                    $rule->operator,
                    ($this->monotonicClock->now() - $startedAt) * 1000,
                    count($mediaFileIds),
                    CountFormatter::format(count($matched)),
                ), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Joins displayed track values in stream order.
     * Missing values appear as dashes when another track has a value.
     * @param list<array<string, mixed>> $tracks
     */
    private function pivotMultiTrackValue(string $group, string $outputColumn, array $tracks, bool $friendlyLabels): ?string
    {
        $values = [];
        $translate = $friendlyLabels && MediaInfoDisplayLabels::translates($group, $outputColumn);

        if ($outputColumn === 'resolution') {
            foreach ($tracks as $track) {
                $width = RowCast::nullableInt($track['width'] ?? null);
                $height = RowCast::nullableInt($track['height'] ?? null);
                $label = VideoResolution::label($width, $height, RowCast::nullableFloat($track['frame_rate'] ?? null));
                $values[] = $label === null ? null : sprintf('%s:%d:%d', $label, $width ?? 0, $height ?? 0);
            }
        } else {
            // A track that carried no leftover tags stores an empty document, which reads as
            // absent, as on the General grain, rather than as "[]".
            $emptyDocuments = MediaColumnReferenceCatalog::holdsJsonDocument($group, $outputColumn) ? MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS : [];
            foreach ($tracks as $track) {
                $value = RowCast::nullableString($track[$outputColumn] ?? null);
                if ($value !== null && in_array(trim($value), $emptyDocuments, true)) {
                    $value = null;
                }
                if ($value === null) {
                    $values[] = null;
                    continue;
                }
                if ($translate) {
                    $value = MediaInfoDisplayLabels::label(
                        $group,
                        $value,
                        RowCast::nullableString($track['format_profile'] ?? null),
                    ) ?? $value;
                }
                $values[] = $value;
            }
        }

        if (!array_any($values, static fn(?string $value): bool => $value !== null)) {
            return null;
        }

        return implode(' | ', array_map(static fn(?string $value): string => $value ?? '-', $values));
    }

    /**
     * Resolves Servarr tag ids and custom format ids into their textual names, and renders
     * every column {@see MediaColumnReferenceCatalog::holdsJsonNameList()} names as a readable
     * list, whichever source it belongs to. Each lookup runs only when its column is present in
     * $visibleColumnKeys, so an unselected column costs no extra work.
     *
     * Remote tag and custom-format ids are namespaced per instance type, so each row is
     * resolved against the map for the type of its title's connection. The same id names a
     * different tag in radarr than in sonarr.
     *
     * Every list column is joined with the ' | ' multi-track separator, so the cell
     * renderer's per-part style evaluation decorates each element independently.
     *
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @param array<string, array<int, string>>|null $tagMapsByType Pre-loaded per-type tag maps.
     * @param array<string, array<int, string>>|null $cfMapsByType Pre-loaded per-type custom-format maps.
     * @return list<MediaTableRow>
     */
    public function resolveMediaManagerLookupColumns(array $rows, array $visibleColumnKeys, ?array $tagMapsByType = null, ?array $cfMapsByType = null): array
    {
        if ($rows === []) {
            return $rows;
        }

        $needsTags = in_array('mediamanager_title.tags', $visibleColumnKeys, true);
        $needsCf = in_array('mediamanager_file.custom_formats', $visibleColumnKeys, true);
        $nameLists = self::visibleJsonNameLists($visibleColumnKeys);

        if (!$needsTags && !$needsCf && $nameLists === []) {
            return $rows;
        }

        if ($needsTags && $tagMapsByType === null) {
            $r = $this->mediaManagerLookupRepository->loadTagMapsByType();
            $tagMapsByType = $r->isSuccess() ? $r->getValue() : [];
        }
        $tagMapsByType = $needsTags ? ($tagMapsByType ?? []) : [];
        if ($needsCf && $cfMapsByType === null) {
            $r = $this->mediaManagerLookupRepository->loadCustomFormatMapsByType();
            $cfMapsByType = $r->isSuccess() ? $r->getValue() : [];
        }
        $cfMapsByType = $needsCf ? ($cfMapsByType ?? []) : [];

        // Resolve each row's instance type from its title's connection, so a remote id is
        // mapped against the right radarr or sonarr namespace.
        $typeByTitleId = [];
        if ($needsTags || $needsCf) {
            $titleIds = [];
            foreach ($rows as $row) {
                $titleId = Cast::toInt($row->extra['media_title_id'] ?? 0);
                if ($titleId > 0) {
                    $titleIds[] = $titleId;
                }
            }
            $typeResult = $this->mediaManagerLookupRepository->loadTitleConnectionTypeMap($titleIds);
            $typeByTitleId = $typeResult->isSuccess() ? $typeResult->getValue() : [];
        }

        foreach ($rows as $row) {
            $rowType = $typeByTitleId[Cast::toInt($row->extra['media_title_id'] ?? 0)] ?? '';

            if ($needsTags && array_key_exists('col_mediamanager_title_tags', $row->extra)) {
                $map = $tagMapsByType[$rowType] ?? [];
                $row->extra['col_mediamanager_title_tags'] = $this->resolveIdArrayToString($row->extra['col_mediamanager_title_tags'], $map, 'mediamanager_titles', 'tags_json', 'media_title_id=' . Cast::toInt($row->extra['media_title_id'] ?? 0) . ':lowest connection_id');
            }
            if ($needsCf && array_key_exists('col_mediamanager_file_custom_formats', $row->extra)) {
                $map = $cfMapsByType[$rowType] ?? [];
                $row->extra['col_mediamanager_file_custom_formats'] = $this->resolveIdArrayToString($row->extra['col_mediamanager_file_custom_formats'], $map, 'mediamanager_files', 'custom_formats_json', 'media_file_id=' . $row->id);
            }
            foreach ($nameLists as $rowKey => $origin) {
                if (array_key_exists($rowKey, $row->extra)) {
                    $row->extra[$rowKey] = $this->resolveTextArrayToString($row->extra[$rowKey], $origin['table'], $origin['column'], 'winning row for media_file_id=' . $row->id);
                }
            }
        }

        return $rows;
    }

    /**
     * The visible columns that hold a JSON array of names, or an object whose keys are names, keyed by row key, with the table
     * and column a decode warning names.
     *
     * @param string[] $visibleColumnKeys
     * @return array<string, array{table: string, column: string}>
     */
    private static function visibleJsonNameLists(array $visibleColumnKeys): array
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $lists = [];
        foreach ($visibleColumnKeys as $key) {
            $column = $columns[$key] ?? null;
            if ($column === null) {
                continue;
            }
            $group = Cast::toString($column['group'] ?? '');
            $field = Cast::toString($column['field'] ?? '');
            if (!MediaColumnReferenceCatalog::holdsJsonNameList($group, $field) && !MediaColumnReferenceCatalog::holdsJsonNameKeys($group, $field)) {
                continue;
            }
            $lists[Cast::toString($column['row_key'] ?? '')] = [
                'table'  => MediaColumnReferenceCatalog::fieldTable($group, $field),
                'column' => MediaColumnReferenceCatalog::physicalColumn($group, $field),
            ];
        }

        return $lists;
    }

    /**
     * Decodes a JSON integer array and maps each id to a name through $map. An id the map
     * does not hold falls back to its raw integer string. Elements are joined with ' | ' so
     * the cell renderer styles each independently.
     *
     * @param mixed $raw the raw database value, a JSON string such as "[1,4,7]", or null
     * @param array<int, string> $map remote id to name, for the row's instance type
     */
    private function resolveIdArrayToString(mixed $raw, array $map, string $table, string $column, int|string $recordId): string
    {
        if ($raw === null || $raw === '' || $raw === '[]') {
            return '';
        }

        $jsonError = null;
        $ids = is_array($raw) ? $raw : Json::decodeValue(Cast::toString($raw), $jsonError);
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row($table, $column, $recordId, $jsonError, 'no labels'), LogCategory::forClass(self::class));
        }
        if (!is_array($ids) || $ids === []) {
            return '';
        }

        $labels = [];
        foreach ($ids as $id) {
            $intId = Cast::toInt($id);
            $labels[] = $map[$intId] ?? (string) $intId;
        }

        return implode(' | ', $labels);
    }

    /**
     * Decodes a JSON text array and formats it as a string separated by the ' | '
     * multi-track separator, so each element is styled independently.
     */
    private function resolveTextArrayToString(mixed $raw, string $table, string $column, int|string $recordId): string
    {
        if ($raw === null || $raw === '' || $raw === '[]') {
            return '';
        }

        $jsonError = null;
        $values = is_array($raw) ? $raw : Json::decodeValue(Cast::toString($raw), $jsonError);
        if ($jsonError !== null) {
            $this->logger->warning(StoredJsonProblem::row($table, $column, $recordId, $jsonError, 'no labels'), LogCategory::forClass(self::class));
        }
        if (!is_array($values) || $values === []) {
            return '';
        }

        $labels = [];
        // An object's names are its keys, such as the sources of `{"radarr":14,"plex":2}`, the one
        // such column, whose names follow each media manager with its upstream as the band does.
        foreach (array_is_list($values) ? $values : MetadataSourceCounts::withUpstreams(array_map(strval(...), array_keys($values))) as $value) {
            $name = mb_trim(Cast::toString($value));
            if ($name !== '') {
                $labels[] = $name;
            }
        }

        if ($labels === []) {
            return '';
        }

        $labels = array_values(array_unique($labels));
        return implode(' | ', $labels);
    }
}
