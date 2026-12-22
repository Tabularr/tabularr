<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\IdConflictFields;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaFieldColumns;
use App\MediaTable\Fields\ProviderEpisodeMapFields;
use App\MediaTable\Fields\TitleDetailFields;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Nfo\Source\NfoColumnGroups;

/**
 * Names the alias, the quoted column and the joined table a filter on a source reads, so a
 * condition qualifies its column with an alias the query builder joined.
 */
final class FilterColumns
{
    /**
     * One alias per filter source, naming what the query builder joined it under. The
     * media-server groups are absent, because their aliases are generated per service by
     * {@see MediaServerColumnGroups::alias()} and resolved in {@see filterTableAlias()}, so
     * a filter cannot qualify a column with an alias the join did not create.
     */
    private const array FILTER_TABLE_ALIAS = [
        'file'          => 'mf',
        'general'       => 'mg',
        'title'         => 'mt',
        'mediamanager_title' => 'mmt',
        'volume'        => 'mvo',
        'entry'         => 'me',
        'mediamanager_volume' => 'mmv',
        'mediamanager_entry' => 'mme',
        'mediamanager_file'  => 'mmf',
        'release'       => 'mfr',
        'music'         => 'mm',
    ];

    /**
     * The SQL alias a filter on `$source` must qualify its column with, or null when the
     * source has no single joined row (multi-track groups, calculated fields).
     */
    public static function filterTableAlias(string $source): ?string
    {
        $mediaServer = MediaServerColumnGroups::parse($source);
        if ($mediaServer !== null) {
            $alias = MediaServerColumnGroups::alias($mediaServer['service'], $mediaServer['grain']);
            return $alias === '' ? null : $alias;
        }
        $provider = MetadataProviderColumnGroups::parse($source);
        if ($provider !== null) {
            $alias = MetadataProviderColumnGroups::alias($provider['type'], $provider['grain']);
            return $alias === '' ? null : $alias;
        }
        if (NfoColumnGroups::isGroup($source)) {
            return NfoColumnGroups::alias($source);
        }

        return self::FILTER_TABLE_ALIAS[$source] ?? null;
    }

    /**
     * A qualified reference to the physical column holding `$source.$field`, resolved through
     * {@see MediaColumnReferenceCatalog::physicalColumn()}, sanitized to `[a-z0-9_]` and then
     * quoted, which is the one spelling that survives a column whose name is an SQL
     * keyword. A column holding a shared string id reads the string, through
     * {@see MediaColumnReferenceCatalog::fieldValueSql()}.
     *
     * `mediainfo_video_tracks`, `mediainfo_audio_tracks` and `mediainfo_text_tracks` each declare a `"default"`
     * column, which is mediainfo's own name for the track's default flag, and the schema
     * quotes it for that reason. The projection side quotes it too, in
     * {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog}, so the Default column renders. A
     * filter compiling the bare `_fmv.default` is refused with
     * `near "default": syntax error`, which makes all six operators on all three track
     * kinds a database failure on a field the filter catalog offers.
     *
     * The sanitizer stays, because the quoting makes a keyword safe rather than an
     * injection. A name that survives `[^a-z0-9_]` removal cannot contain a quote to escape
     * with, so the
     * `str_replace` below is belt-and-braces on an already-closed hole.
     */
    public static function qualifiedColumn(string $alias, string $source, string $field): string
    {
        $column = MediaColumnReferenceCatalog::physicalColumn($source, $field);
        $safeColumn = preg_replace('/[^a-z0-9_]/', '', strtolower($column)) ?? $column;
        if (IdConflictFields::holds($source, $field)) {
            // ID Conflict reads its table beside the row `$alias` names.
            return IdConflictFields::columnSql($alias, $source);
        }
        if (ProviderEpisodeMapFields::holds($source, $field)) {
            // A field of the episode map's row reads that row of the provider row `$alias` names.
            return MediaColumnReferenceCatalog::fieldValueSql($source, $field, ProviderEpisodeMapFields::columnSql($alias, $safeColumn));
        }

        return MediaColumnReferenceCatalog::fieldValueSql(
            $source,
            $field,
            TitleDetailFields::alias($source, $field, $alias) . '."' . str_replace('"', '""', $safeColumn) . '"',
        );
    }

    /**
     * The FROM of a `title` semi-join to `media_items _smi`, over the one table holding
     * `$field`, aliased as {@see qualifiedColumn()} qualifies it beside `_smt`.
     *
     * A field in `media_title_details` reads that table alone. Joined from `media_titles`,
     * SQLite drives from the wider table and seeks every title's side row: 66 ms against
     * 9.5 ms for `rating_metacritic IS NOT NULL` on the reference library. The release date
     * reads {@see shownDateSemiJoinSelect()} instead.
     */
    public static function titleSemiJoinSource(string $field): string
    {
        if (TitleDetailFields::holds('title', $field)) {
            $side = TitleDetailFields::sideAlias('_smt');

            return TitleDetailFields::TABLE . ' ' . $side
                . ' JOIN media_items _smi ON _smi.media_title_id = ' . $side . '.media_title_id';
        }

        return 'media_titles _smt JOIN media_items _smi ON _smi.media_title_id = _smt.id';
    }

    /**
     * The `media_items` ids of the titles whose release date a person sees passes `$condition`, a
     * condition on a date expression, as one statement whose rows are named `id`, or null when
     * `$condition` builds none.
     *
     * The date a person sees is the title's own, else a provider's, {@see ShownTitleIdentity::dateSql()}.
     * The statement reads `media_title_details` alone, as every other title field's semi-join does,
     * and asks a provider only for a row with no date of its own, so a library whose titles hold
     * their own dates pays what it paid for the stored date: about 3 ms for a year on a library of
     * about 13,800 titles. Every title has a details row, which a new title gets with its title row
     * and the update's schema step gave every older one, so no title whose date only a provider
     * gives is left out. Reading `media_titles` beside the details to find a title without one cost
     * about 12 ms more there.
     *
     * @param \Closure(string): ?SqlFragment $condition
     */
    public static function shownDateSemiJoinSelect(\Closure $condition): ?SqlFragment
    {
        $side = TitleDetailFields::sideAlias('_smt');
        $own = $condition(ShownTitleIdentity::detailsDateSql($side));
        if ($own === null) {
            return null;
        }

        return new SqlFragment(
            'SELECT _smi.id AS id FROM ' . TitleDetailFields::TABLE . ' ' . $side . ' JOIN media_items _smi ON _smi.media_title_id = ' . $side . '.media_title_id'
            . ' WHERE (' . $own->sql . ')',
            $own->bindings,
        );
    }

    /** True when `$source` is a media-server group of `$grain`. */
    public static function isMediaServerGrain(string $source, string $grain): bool
    {
        $parsed = MediaServerColumnGroups::parse($source);

        return $parsed !== null && $parsed['grain'] === $grain;
    }

    /**
     * The alias a media-server satellite takes inside the entry-linked EXISTS, which runs
     * its own copy of the identity chain as `me_filter` and `mvo_filter` and so cannot
     * reuse the outer query's alias. Plex keeps `pvo_filter` and `pe_filter` verbatim.
     */
    public static function mediaServerFilterAlias(string $source): string
    {
        $parsed = MediaServerColumnGroups::parse($source);
        if ($parsed === null) {
            return '';
        }
        $alias = MediaServerColumnGroups::alias($parsed['service'], $parsed['grain']);

        return $alias === '' ? '' : $alias . '_filter';
    }

    /**
     * The satellite JOIN clause for a metadata provider filter below the title, appended
     * inside {@see LinkedRowFilterConditions::buildAnyLinkedEntryCondition()}'s EXISTS. It joins
     * the row the media table shows for the entry, by the merge's rule, as `<alias>_filter`.
     */
    public static function metadataProviderEntryFilterJoin(string $source): string
    {
        $parsed = MetadataProviderColumnGroups::parse($source);
        if ($parsed === null || MetadataProviderColumnGroups::isGrain($source, 'title')) {
            return '';
        }
        $alias = self::metadataProviderFilterAlias($source);
        $winningId = match ($parsed['grain']) {
            'volume' => MetadataProviderWinningRow::volumeIdSubquery('me_filter.media_title_id', 'mvo_filter.' . MediaFieldColumns::column('media_volumes', 'number'), $parsed['type']),
            'match'  => MetadataProviderWinningRow::matchIdSubquery('me_filter.id', $parsed['type']),
            default  => MetadataProviderWinningRow::entryIdSubquery('me_filter.media_title_id', 'me_filter.id', $parsed['type']),
        };

        return ' JOIN ' . MetadataProviderColumnGroups::tableFor($parsed['grain']) . ' ' . $alias . ' ON ' . $alias . '.id = ' . $winningId;
    }

    /** The alias a metadata provider season or episode row takes inside the entry-linked EXISTS. */
    public static function metadataProviderFilterAlias(string $source): string
    {
        $parsed = MetadataProviderColumnGroups::parse($source);
        $alias = $parsed === null ? '' : MetadataProviderColumnGroups::alias($parsed['type'], $parsed['grain']);

        return $alias === '' ? '' : $alias . '_filter';
    }

    /**
     * The satellite JOIN clause for a volume/entry-grain media-server filter, appended
     * inside {@see LinkedRowFilterConditions::buildAnyLinkedEntryCondition()}'s EXISTS.
     *
     * Each group carries the service predicate so it reads only that server's
     * rows.
     */
    public static function mediaServerEntryFilterJoin(string $source): string
    {
        $parsed = MediaServerColumnGroups::parse($source);
        if ($parsed === null || ($parsed['grain'] !== 'volume' && $parsed['grain'] !== 'entry')) {
            return '';
        }

        $alias = self::mediaServerFilterAlias($source);
        if ($alias === '') {
            return '';
        }
        $correlation = $parsed['grain'] === 'volume'
            ? $alias . '.media_volume_id = mvo_filter.id'
            : $alias . '.media_entry_id = me_filter.id';
        $scope = ($parsed['service'] === null
            ? ''
            : MediaServerWinningRow::servicePredicate($alias, $parsed['service']))
            . MediaServerWinningRow::inUsePredicate($alias);

        return ' JOIN ' . MediaServerColumnGroups::tableFor($parsed['grain']) . ' ' . $alias
            . ' ON ' . $correlation . $scope;
    }
}
