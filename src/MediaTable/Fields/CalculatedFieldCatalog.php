<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Files\FileTypeService;
use App\Core\Utils\NameMark;
use App\Library\Identity\MediaItemKind;
use App\Library\Identity\SameIdentitySql;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Statistics\LibraryAddedDates;
use App\MediaInfo\MainVideoStream;

/**
 * The single authority for calculated media-table fields, meaning values computed from
 * other rows rather than read from a column.
 *
 * Every physical column in the media table maps to `<alias>.<column>`, while a field
 * declared here maps to a SQL expression: a correlated aggregate, or a reference into a
 * grouped derived table joined once. They surface in the builders under their own `calc_*`
 * source groups, which the UI presents as one "Calculated" parent with the real groups as
 * its submenu, so a derived field does not clutter the physical ones.
 *
 * There are three evaluation strategies, benchmarked on a large live library:
 *
 * - Correlated is a scalar subquery per row, correlated on the indexed `media_file_id` FK.
 *   Every candidate planned as pure index seeks and ran 150 to 900 ms across the whole
 *   library, because the inner row count per file is tiny: nine in ten files carry one
 *   audio track.
 * - Derived is a `GROUP BY` subquery LEFT JOINed once. It is required when a filter, a
 *   sort or an unpaged result evaluates the whole library. Files-per-title measured
 *   12,919 ms correlated against 731 ms derived, and edge-hash duplicates 4,687 ms against
 *   755 ms.
 * - A page join groups the same derived declaration for one page of files, once for the
 *   page, after the page's files are known. A 200-row page reads what its own titles,
 *   volumes, entries, and folders hold, and nothing of the rest of the library.
 *
 * A field declares `derived` when its grain is wider than one media file. The query
 * builder chooses the global or the page shape from the request and emits only the
 * declarations referenced.
 *
 * Every expression here is a code-defined constant, and no user value is interpolated, so
 * these compile to raw {@see \App\Core\Database\SqlFragment} instances as the
 * `video.resolution` derived column does. A rule's values are still bound by the caller.
 */
final class CalculatedFieldCatalog
{
    /**
     * Calculated source groups, in the same order as the physical groups in
     * {@see \App\MediaTable\Fields\MediaTableMetadata::masterFilterCatalog()}. The UI renders
     * these as the "Calculated" submenu, and the order matches the main menu.
     *
     * @var array<string, string>
     */
    private const array SUBGROUPS = [
        'calc_file'    => 'Calc: File',
        'calc_title'   => 'Calc: Title',
        'calc_people'  => 'Calc: People',
        'calc_volume'  => 'Calc: Season / Disc',
        'calc_entry'   => 'Calc: Episode / Track',
        'calc_general' => 'Calc: Container',
        'calc_video'   => 'Calc: Video',
        'calc_audio'   => 'Calc: Audio',
        'calc_text'    => 'Calc: Subtitle',
    ];

    /**
     * Every answer `calc_file.parse_state` can give, in the order its branches are tried.
     *
     * It is public because it is a vocabulary rather than an implementation detail: the filter
     * builder offers these as the values of that field, and a test asserts the expression can
     * produce each one.
     *
     * @var list<string>
     */
    public const array PARSE_STATES = ['Episode', 'Track', 'Disc', 'Film', 'Extra', 'Loose title', 'Companion', 'Unparsed'];

    /**
     * The placeholder a declaration writes where it needs the companion test.
     *
     * What counts as a file that carries no media is
     * {@see \App\Core\Files\FileTypeService}'s list, and a `const array` cannot call it,
     * so the substitution happens in {@see collapse()}, through which every emitted expression
     * passes. Restating the extensions here would put a second copy of that list in the tree,
     * which is the thing the single-authority rule exists to prevent.
     */
    private const string CARRIES_NO_MEDIA = '{{CARRIES_NO_MEDIA}}';

    /**
     * The placeholder for the test that a rollup's counted file, `mf_c`, carries media. It is
     * the opposite of {@see CARRIES_NO_MEDIA}, read from the same list.
     */
    private const string COUNTED_FILE_CARRIES_MEDIA = '{{COUNTED_FILE_CARRIES_MEDIA}}';

    /**
     * The placeholders for the test that a video track under `_cvm` or `mv_c` is the video and no
     * cover image, which {@see MainVideoStream} owns and a `const array` cannot call, so
     * {@see collapse()} fills them in. A height a person reads is the video's, never a cover's.
     */
    private const string MAX_HEIGHT_TRACK_IS_VIDEO = '{{MAX_HEIGHT_TRACK_IS_VIDEO}}';

    private const string COUNTED_TRACK_IS_VIDEO = '{{COUNTED_TRACK_IS_VIDEO}}';

    /**
     * 0 for an analyzed file, and empty for a file MediaInfo has not read, whose tracks are
     * unknown. A per-file count reads it only where it counted nothing. A row no reader could
     * read has no count of its own.
     */
    private const string ZERO_WHEN_ANALYZED = '(SELECT 0 FROM mediainfo_general_tracks _cgz'
        . ' WHERE _cgz.media_file_id = mf.id AND _cgz.video_count IS NOT NULL)';

    /**
     * The rows a per-file count counts, for the counts that are a file's rows or 0 for an analyzed
     * file. A rule on one asks the rows once for every file, grouped by file, rather than counting
     * each file's rows on its own. `CalculatedFieldRowsTest` holds each to its expression.
     *
     * `from` is a table or a subquery with a `media_file_id`, `where` narrows its rows, and `count`
     * counts a file's rows.
     *
     * @var array<string, array{from: string, where: string, count: string}>
     */
    private const array PER_FILE_ROWS = [
        'calc_general.language_count_all' => [
            'from'  => '(SELECT media_file_id, language_normalized FROM mediainfo_audio_tracks WHERE language_normalized IS NOT NULL
                         UNION SELECT media_file_id, language_normalized FROM mediainfo_text_tracks WHERE language_normalized IS NOT NULL)',
            'where' => '1 = 1',
            'count' => 'COUNT(*)',
        ],
        'calc_video.track_count'             => ['from' => 'mediainfo_video_tracks', 'where' => '1 = 1', 'count' => 'COUNT(*)'],
        'calc_video.hdr_track_count'         => ['from' => 'mediainfo_video_tracks', 'where' => "hdr_format IS NOT NULL AND hdr_format != ''", 'count' => 'COUNT(*)'],
        'calc_audio.language_count'          => ['from' => 'mediainfo_audio_tracks', 'where' => 'language_normalized IS NOT NULL', 'count' => 'COUNT(DISTINCT language_normalized)'],
        'calc_audio.undefined_language_count' => ['from' => 'mediainfo_audio_tracks', 'where' => 'language_normalized IS NULL', 'count' => 'COUNT(*)'],
        'calc_audio.format_count'            => ['from' => 'mediainfo_audio_tracks', 'where' => 'format IS NOT NULL', 'count' => 'COUNT(DISTINCT format)'],
        'calc_audio.default_count'           => ['from' => 'mediainfo_audio_tracks', 'where' => '"default" = 1', 'count' => 'COUNT(*)'],
        'calc_audio.forced_count'            => ['from' => 'mediainfo_audio_tracks', 'where' => '"forced" = 1', 'count' => 'COUNT(*)'],
        'calc_audio.commentary_count'        => ['from' => 'mediainfo_audio_tracks', 'where' => "LOWER(COALESCE(title, '')) LIKE '%commentary%'", 'count' => 'COUNT(*)'],
        'calc_text.language_count'           => ['from' => 'mediainfo_text_tracks', 'where' => 'language_normalized IS NOT NULL', 'count' => 'COUNT(DISTINCT language_normalized)'],
        'calc_text.undefined_language_count' => ['from' => 'mediainfo_text_tracks', 'where' => 'language_normalized IS NULL', 'count' => 'COUNT(*)'],
        'calc_text.format_count'             => ['from' => 'mediainfo_text_tracks', 'where' => 'format IS NOT NULL', 'count' => 'COUNT(DISTINCT format)'],
        'calc_text.forced_count'             => ['from' => 'mediainfo_text_tracks', 'where' => '"forced" = 1', 'count' => 'COUNT(*)'],
        'calc_text.default_count'            => ['from' => 'mediainfo_text_tracks', 'where' => '"default" = 1', 'count' => 'COUNT(*)'],
        'calc_text.sdh_count'                => [
            'from'  => 'mediainfo_text_tracks',
            'where' => "(LOWER(COALESCE(title, '')) LIKE '%sdh%' OR LOWER(COALESCE(title, '')) LIKE '%hearing%')",
            'count' => 'COUNT(*)',
        ],
    ];

    /**
     * Every file's value of a field whose value is too dear to work out once a file: a statement
     * that yields `media_file_id` and `value` for every file with a value, in one grouped pass. A
     * rule on one asks it once. `CalculatedFieldRowsTest` holds each to its expression.
     *
     * A person or a role counts once whether the title or one of the item's entries credits it, so
     * a file's count is its title's plus the entries' credits the title does not hold.
     *
     * @var array<string, string>
     */
    private const array VALUE_ROWS = [
        'calc_people.credit_count' => self::PEOPLE_VALUE_ROWS_PERSON,
        'calc_people.role_count'   => self::PEOPLE_VALUE_ROWS_ROLE,
        'calc_general.container_overhead_bytes' => 'SELECT f.id AS media_file_id, f.file_size - s.total AS value
            FROM media_files f
            JOIN (SELECT media_file_id, SUM(stream_size) AS total FROM (
                    SELECT media_file_id, stream_size FROM mediainfo_video_tracks
                    UNION ALL SELECT media_file_id, stream_size FROM mediainfo_audio_tracks
                    UNION ALL SELECT media_file_id, stream_size FROM mediainfo_text_tracks)
                  GROUP BY media_file_id HAVING COUNT(stream_size) > 0) s ON s.media_file_id = f.id',
    ];

    /** {@see VALUE_ROWS} of the people a file's title and entries credit. */
    private const string PEOPLE_VALUE_ROWS_PERSON = 'SELECT f.id AS media_file_id, COALESCE(t.n, 0) + COALESCE(x.n, 0) AS value
        FROM media_files f
        LEFT JOIN media_items mi ON mi.id = f.media_item_id
        LEFT JOIN (SELECT _ct.media_title_id AS title_id, COUNT(DISTINCT _ct.person_id) AS n FROM media_title_people _ct WHERE (_ct.provider_connection_id IS NULL OR _ct.provider_connection_id <= 0 OR +_ct.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ') GROUP BY _ct.media_title_id) t
               ON t.title_id = mi.media_title_id
        LEFT JOIN (SELECT mei.media_item_id AS item_id, COUNT(DISTINCT ep.person_id) AS n
                     FROM media_entry_items mei
                     JOIN media_entry_people ep ON ep.media_entry_id = mei.media_entry_id
                     JOIN media_items emi ON emi.id = mei.media_item_id
                    WHERE NOT EXISTS (SELECT 1 FROM media_title_people tp WHERE tp.media_title_id = emi.media_title_id AND tp.person_id = ep.person_id AND (tp.provider_connection_id IS NULL OR tp.provider_connection_id <= 0 OR +tp.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . '))
                    GROUP BY mei.media_item_id) x
               ON x.item_id = f.media_item_id';

    /** {@see VALUE_ROWS} of the roles a file's title and entries credit. */
    private const string PEOPLE_VALUE_ROWS_ROLE = 'SELECT f.id AS media_file_id, COALESCE(t.n, 0) + COALESCE(x.n, 0) AS value
        FROM media_files f
        LEFT JOIN media_items mi ON mi.id = f.media_item_id
        LEFT JOIN (SELECT _ct.media_title_id AS title_id, COUNT(DISTINCT _ct.role_kind) AS n FROM media_title_people _ct WHERE (_ct.provider_connection_id IS NULL OR _ct.provider_connection_id <= 0 OR +_ct.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ') GROUP BY _ct.media_title_id) t
               ON t.title_id = mi.media_title_id
        LEFT JOIN (SELECT mei.media_item_id AS item_id, COUNT(DISTINCT ep.role_kind) AS n
                     FROM media_entry_items mei
                     JOIN media_entry_people ep ON ep.media_entry_id = mei.media_entry_id
                     JOIN media_items emi ON emi.id = mei.media_item_id
                    WHERE NOT EXISTS (SELECT 1 FROM media_title_people tp WHERE tp.media_title_id = emi.media_title_id AND tp.role_kind = ep.role_kind AND (tp.provider_connection_id IS NULL OR tp.provider_connection_id <= 0 OR +tp.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . '))
                    GROUP BY mei.media_item_id) x
               ON x.item_id = f.media_item_id';

    /** The placeholder for the quoted `media_titles.kind` of a movie, which {@see MediaKind} spells. */
    private const string MOVIE_TITLE_KIND = '{{MOVIE_TITLE_KIND}}';

    /** The placeholder for the quoted `media_titles.kind` of an album, which {@see MediaKind} spells. */
    private const string MUSIC_TITLE_KIND = '{{MUSIC_TITLE_KIND}}';

    /** The placeholder for the quoted `media_items.kind` of a film's extra, which {@see MediaItemKind} spells. */
    private const string EXTRA_ITEM_KIND = '{{EXTRA_ITEM_KIND}}';

    /** The placeholder for the quoted `media_items.kind` of a video or audio file's line, which {@see MediaItemKind} spells. */
    private const string MEDIA_ITEM_KIND = '{{MEDIA_ITEM_KIND}}';

    /** The placeholder for the test that the line `hi_c` holds its entries on the disk, {@see MediaItemKind::holdsItsEntriesSql()}. */
    private const string HOLDS_ITS_ENTRIES = '{{HOLDS_ITS_ENTRIES}}';

    /** The placeholder for the test that the line `mi_c` holds its entries on the disk, {@see MediaItemKind::holdsItsEntriesSql()}. */
    private const string ITEM_HOLDS_ITS_ENTRIES = '{{ITEM_HOLDS_ITS_ENTRIES}}';

    /**
     * The placeholder for the ids of the items that hold the identity of the item `mi_c`, it
     * included, which {@see SameIdentitySql::itemIds()} spells. Each copy of an episode or a film has
     * a line of versions, an item, of its own, so the files of an identity are on several items. It
     * searches the library for one item, so only a rollup's `page` form holds it.
     */
    private const string IDENTITY_ITEMS = '{{IDENTITY_ITEMS}}';

    /** The placeholder for the key the item `mi_c` shares with the items of its identity, {@see SameIdentitySql::key()}. */
    private const string IDENTITY_KEY = '{{IDENTITY_KEY}}';

    /** The placeholder for {@see self::IS_FIRST_PART_SQL}. */
    private const string IS_FIRST_PART = '{{IS_FIRST_PART}}';

    /** The placeholder for {@see self::FIRST_PARTS_SQL}. */
    private const string FIRST_PARTS = '{{FIRST_PARTS}}';

    /** Whether the character of the later part's name at the position is the index of its part. */
    private const string INDEX_OF_LATER_PART = "lower(substr(_cpl.filename, _cpc.at, 1)) IN (CAST(_cpi.part_number AS TEXT), substr('abcdefgh', _cpi.part_number, 1))";

    /**
     * Whether the file of the line `mi_c`, or of the video a side file follows, is the first part of a
     * film or an episode split into several files. `part_number` holds 1 for a first part and for a
     * whole file alike, so a first part is told by a later part on the disk that stacks with it, as
     * `MediaPartParser::stackPart()` reads a stack: a file of the same film or episode, in the same
     * folder, whose name differs in the one character of the part index. A whole copy beside the parts
     * is therefore no part, and a first part whose other parts are gone from the disk reads as whole,
     * because nothing tells it from a whole file that replaced the parts.
     *
     * It searches for one line, so only a rollup's `page` form holds it.
     */
    private const string IS_FIRST_PART_SQL = "EXISTS (
        SELECT 1 FROM media_files _cpf
         CROSS JOIN media_items _cpi ON _cpi.id IN (
             SELECT _cpo.media_item_id FROM media_entry_items _cpe JOIN media_entry_items _cpo ON _cpo.media_entry_id = _cpe.media_entry_id
              WHERE _cpe.media_item_id = _cpf.media_item_id
             UNION ALL
             SELECT _cpt.id FROM media_items _cpt
              WHERE _cpt.media_title_id = mi_c.media_title_id AND _cpt.part_number > 1
                AND NOT EXISTS (SELECT 1 FROM media_entry_items _cpn WHERE _cpn.media_item_id = _cpf.media_item_id)
         ) AND _cpi.part_number > 1 AND _cpi.video_item_id IS NULL
         CROSS JOIN media_files _cpl ON _cpl.media_item_id = _cpi.id AND _cpl.deleted_at IS NULL
          AND _cpl.directory = _cpf.directory AND length(_cpl.filename) = length(_cpf.filename)
         WHERE _cpf.media_item_id = COALESCE(mi_c.video_item_id, mi_c.id) AND _cpf.deleted_at IS NULL
           AND EXISTS (WITH RECURSIVE _cpc(at) AS (SELECT 1 UNION ALL SELECT at + 1 FROM _cpc WHERE at < length(_cpf.filename))
                SELECT 1 FROM _cpc WHERE substr(_cpf.filename, _cpc.at, 1) IN ('1', 'a', 'A') AND " . self::INDEX_OF_LATER_PART . "
                   AND substr(_cpf.filename, 1, _cpc.at - 1) = substr(_cpl.filename, 1, _cpc.at - 1)
                   AND substr(_cpf.filename, _cpc.at + 1) = substr(_cpl.filename, _cpc.at + 1)))";

    /**
     * The lines of every first part of the library, as {@see self::IS_FIRST_PART_SQL} tells one. Each
     * later part gives the paths its first part would have, so the few files in parts are looked up
     * by path and no other file is read.
     */
    private const string FIRST_PARTS_SQL = "SELECT _cpf.media_item_id FROM media_items _cpi
         CROSS JOIN media_files _cpl ON _cpl.media_item_id = _cpi.id AND _cpl.deleted_at IS NULL
         CROSS JOIN (WITH RECURSIVE _cpa(at) AS (SELECT 1 UNION ALL SELECT at + 1 FROM _cpa WHERE at < 255) SELECT at FROM _cpa) _cpc
          ON _cpc.at <= length(_cpl.filename) AND " . self::INDEX_OF_LATER_PART . "
         CROSS JOIN (SELECT '1' AS mark UNION ALL SELECT 'a' UNION ALL SELECT 'A') _cpm
         CROSS JOIN media_files _cpf ON _cpf.deleted_at IS NULL AND _cpf.file_path = substr(_cpl.file_path, 1, length(_cpl.file_path) - length(_cpl.filename) + _cpc.at - 1)
          || _cpm.mark || substr(_cpl.filename, _cpc.at + 1)
         CROSS JOIN media_items _cpg ON _cpg.id = _cpf.media_item_id AND _cpg.media_title_id = _cpi.media_title_id AND _cpg.part_number = 1
         WHERE _cpi.part_number > 1 AND _cpi.video_item_id IS NULL
           AND (NOT EXISTS (SELECT 1 FROM media_entry_items _cpn WHERE _cpn.media_item_id = _cpg.id)
                OR EXISTS (SELECT 1 FROM media_entry_items _cpe JOIN media_entry_items _cpo ON _cpo.media_entry_id = _cpe.media_entry_id
                            WHERE _cpe.media_item_id = _cpi.id AND _cpo.media_item_id = _cpg.id))";

    /** The placeholder for what the line `mi_c` holds at its link `mei_c`, {@see SameIdentitySql::heldKey()}. */
    private const string HELD_KEY = '{{HELD_KEY}}';

    /** The placeholder for the share of the file's running time the link `mei_c` takes, {@see SameIdentitySql::shareOfEach()}. */
    private const string DURATION_SHARE = '{{DURATION_SHARE}}';

    /** The placeholder for the list of the lines of several entries, each with the key of its part and its set of entries. */
    private const string LINES_OF_SEVERAL = '{{LINES_OF_SEVERAL}}';

    /** The placeholder for each set of several entries with one line that holds it, read from that list. */
    private const string SETS_OF_SEVERAL = '{{SETS_OF_SEVERAL}}';

    /** The placeholder for the join that gives the count of an entry, `ec_c`, to each line that holds that entry alone. */
    private const string LINES_OF_ONE = '{{LINES_OF_ONE}}';

    /** The placeholder for the test that the line of the link `mei_c` has a file that is there. */
    private const string ITEM_HAS_A_FILE = '{{ITEM_HAS_A_FILE}}';

    /** The placeholder for the quoted `media_items.kind` of a side file's line, which {@see MediaItemKind} spells. */
    private const string COMPANION_ITEM_KIND = '{{COMPANION_ITEM_KIND}}';

    /** The placeholder for the test that the link `mei_c` is its line's first to the volume of `me_c`. */
    private const string FIRST_LINK_IN_VOLUME = '{{FIRST_LINK_IN_VOLUME}}';

    /** Every item with its title, kind, and identity key, {@see SameIdentitySql::keyedItems()}. */
    private const string KEYED_ITEMS = '{{KEYED_ITEMS}}';

    /**
     * Where a rollup of two groupings takes its `scope`, in the inner one, because SQLite carries a
     * condition that names a page's files with a subquery through no grouping and would build every
     * group of the library for each page. A rollup without it takes its scope before its last grouping.
     */
    private const string SCOPE = '{{SCOPE}}';

    /** The placeholder for the test that a file sits in a disc folder below its title path, which {@see FilmFileRoleParser} spells. */
    private const string IN_DISC_FOLDER = '{{IN_DISC_FOLDER}}';

    /** The common table expression {@see pageJoins()} declares, which holds the page's file ids as `id`. */
    public const string PAGE_IDS = 'calc_page';

    /** The joins a page's rows reach `mi` and `me` through, as the media table spells them. */
    private const string ITEM_JOIN = ' LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
        . ' LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1';

    private const string ENTRY_JOIN = ' LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id';

    /** The parent menu entry the subgroups hang under. */
    public const string PARENT_KEY = 'calculated';

    public const string PARENT_LABEL = 'Calculated';

    /**
     * Grouped derived tables, keyed by an internal name. Each is a `GROUP BY` subquery
     * LEFT JOINed once when the whole result set must be evaluated. {@see pageJoins()} groups
     * the same declaration for one page of files.
     *
     * `needs` names the outer join this table's ON clause depends on:
     *   - `media_items` needs `mi` and `mei_primary`.
     *   - `entries` needs `me`, which implies media_items.
     *   - `''` correlates on `mf` alone and is always available.
     *
     * Inner aliases are suffixed `_c` so they can never collide with the outer query's.
     *
     * `scope` names the rollup's indexed key and the outer column it equals. A page join
     * narrows the rollup to the keys the page's files hold through it, which is far cheaper
     * than grouping the whole library to show 200 rows.
     *
     * `sql` is read for the whole library, so it works every group out in one pass and never
     * searches the library again for a row, which `WholeLibraryStatementsReadItOnceTest` counts.
     * `page` is declared where a page's few rows are read faster another way, and it is narrowed
     * by `scope` in place of `sql`. `PageRollupTest` and `FileIdentityFieldsTest` hold the two to
     * the same values.
     *
     * `scan_index` is the `media_files` index whose order matches this rollup's join key,
     * declared only where one exists. A statement that walks `media_files` and probes the
     * rollup once per row is the difference between reading the rollup's B-tree in key
     * order and reading it at random: measured for `calc_file.duplicate_group_size > 1` on
     * the 138,400-file reference library, the same statement reads about 1,120 MB unhinted and
     * about 8 MB pinned to `idx_media_files_edge_live`. The title, volume and entry grains
     * declare none, because their key lives on `mi`/`me` and no order of the
     * `media_files` scan aligns with it.
     *
     * @var array<string, array{alias: string, sql: string, page?: string, on: string, needs: string, scope: string, scan_index?: string}>
     */
    private const array DERIVED_TABLES = [
        // File-grain groupings (no identity chain needed)
        // Keyed on the full signature of `(edge_hash, file_size)` rather than the hash alone.
        // The hash is a content SAMPLE (xxh3 of the first and last 64KB), so it is only a
        // duplicate claim together with the size; that pair is what every other consumer
        // matches on, including the scan's rename/move detection
        // ({@see \App\Library\Files\MediaFileRepository::findLiveFileCandidatesByEdgeHashAndSize()})
        // and the index it rides, `idx_media_files_edge_live(edge_hash, file_size)`.
        'file_edge'           => [
            'alias' => 'cfe',
            'sql'   => '(SELECT mf_c.edge_hash AS edge_hash, mf_c.file_size AS file_size, COUNT(*) AS file_count
                         FROM media_files mf_c
                         WHERE mf_c.deleted_at IS NULL AND mf_c.edge_hash IS NOT NULL
                         GROUP BY mf_c.edge_hash, mf_c.file_size)',
            'on'    => 'cfe.edge_hash = mf.edge_hash AND cfe.file_size = mf.file_size',
            'scan_index' => 'idx_media_files_edge_live',
            'needs' => '',
            'scope' => 'mf_c.edge_hash = mf.edge_hash AND mf_c.file_size = mf.file_size',
        ],
        // The files of a line's identity. The library adds up the files of the lines that share a key,
        // which it works out once for each line. A page's few lines look for the others of their
        // identity, because a key would be worked out for every line of their titles.
        'file_item'           => [
            'alias' => 'cfi',
            'sql'   => '(SELECT mi_c.id AS item_id,
                                SUM((SELECT COUNT(*) FROM media_files mf_c
                                      WHERE mf_c.media_item_id = mi_c.id AND mf_c.deleted_at IS NULL))
                                    OVER (PARTITION BY mi_c.title_id, mi_c.identity_key) AS file_count
                         FROM ({{KEYED_ITEMS}}) mi_c)',
            'page'  => '(SELECT mi_c.id AS item_id,
                                (SELECT COUNT(*) FROM media_files mf_c
                                  WHERE mf_c.deleted_at IS NULL AND mf_c.media_item_id IN ({{IDENTITY_ITEMS}})) AS file_count
                         FROM media_items mi_c
                         GROUP BY mi_c.id)',
            'on'    => 'cfi.item_id = mf.media_item_id',
            'scan_index' => 'idx_media_files_media_item_id',
            'needs' => '',
            'scope' => 'mi_c.id = mf.media_item_id',
        ],
        // The episodes or tracks a line links, a side file's line the ones of its video.
        'file_entries'        => [
            'alias' => 'cfn',
            'sql'   => '(SELECT mei_c.media_item_id AS item_id, COUNT(*) AS entry_count
                         FROM media_entry_items mei_c
                         GROUP BY mei_c.media_item_id)',
            'on'    => 'cfn.item_id = mf.media_item_id',
            'scan_index' => 'idx_media_files_media_item_id',
            'needs' => '',
            'scope' => 'mei_c.media_item_id = mf.media_item_id',
        ],
        // The contents a line's versions had, each size and edge hash once, because a rename, a move,
        // and a file that left and came back write another row for the same bytes. Most lines had one,
        // so only the others have a row here.
        'file_versions'       => [
            'alias' => 'cfv',
            'sql'   => '(SELECT mf_c.media_item_id AS item_id,
                                COUNT(DISTINCT mf_c.file_size || \':\' || COALESCE(mf_c.edge_hash, \'\')) AS version_count
                         FROM media_files mf_c
                         WHERE mf_c.media_item_id IS NOT NULL
                         GROUP BY mf_c.media_item_id
                         HAVING version_count > 1)',
            'on'    => 'cfv.item_id = mf.media_item_id',
            'scan_index' => 'idx_media_files_media_item_id',
            'needs' => '',
            'scope' => 'mf_c.media_item_id = mf.media_item_id',
        ],
        // The part a file is of a film or an episode split into several, a side file its video's. A
        // line of a whole file has no row.
        'file_part'           => [
            'alias' => 'cfp',
            'sql'   => '(SELECT mi_c.id AS item_id, mi_c.part_number AS part_number
                         FROM media_items mi_c
                         WHERE mi_c.media_title_id IN (SELECT mi_p.media_title_id FROM media_items mi_p WHERE mi_p.part_number > 1)
                           AND (mi_c.part_number > 1 OR COALESCE(mi_c.video_item_id, mi_c.id) IN ({{FIRST_PARTS}}))
                         GROUP BY mi_c.id)',
            'page'  => '(SELECT mi_c.id AS item_id, mi_c.part_number AS part_number
                         FROM media_items mi_c
                         WHERE (mi_c.part_number > 1 OR {{IS_FIRST_PART}})
                         GROUP BY mi_c.id)',
            'on'    => 'cfp.item_id = mf.media_item_id',
            'scan_index' => 'idx_media_files_media_item_id',
            'needs' => '',
            'scope' => 'mi_c.id = mf.media_item_id',
        ],
        'file_dir'            => [
            'alias' => 'cfd',
            'sql'   => '(SELECT mf_c.directory AS directory,
                                COUNT(*) AS file_count,
                                COUNT(DISTINCT mf_c.file_extension) AS ext_count
                         FROM media_files mf_c
                         WHERE mf_c.deleted_at IS NULL
                         GROUP BY mf_c.directory)',
            'on'    => 'cfd.directory = mf.directory',
            'scan_index' => 'idx_media_files_sort_group_file_extension',
            'needs' => '',
            'scope' => 'mf_c.directory = mf.directory',
        ],

        // Title-grain groupings
        // Split from title_media, because media_files alone aggregates in about 700 ms,
        // and pulling mediainfo_general_tracks in quadruples that. "How many files does this
        // title have" is the common ask and must not pay for duration/bitrate averages
        // nobody selected.
        'title_files'         => [
            'alias' => 'ctf',
            'sql'   => '(SELECT mi_c.media_title_id AS title_id,
                                COUNT(*) AS file_count,
                                SUM(mf_c.file_size) AS total_file_size,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mf_c.file_size END) AS avg_file_size,
                                COUNT(DISTINCT mf_c.file_extension) AS ext_count,
                                COUNT(DISTINCT mf_c.directory) AS dir_count
                         FROM media_files mf_c
                         JOIN media_items mi_c ON mi_c.id = mf_c.media_item_id
                         WHERE mf_c.deleted_at IS NULL
                         GROUP BY mi_c.media_title_id)',
            'on'    => 'ctf.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mi_c.media_title_id = mi.media_title_id',
        ],
        'title_media'         => [
            'alias' => 'ctm',
            'sql'   => '(SELECT mi_c.media_title_id AS title_id,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mg_c.duration END) AS avg_duration,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mg_c.overall_bit_rate END) AS avg_bit_rate
                         FROM media_files mf_c
                         JOIN media_items mi_c ON mi_c.id = mf_c.media_item_id
                         JOIN mediainfo_general_tracks mg_c ON mg_c.media_file_id = mf_c.id
                         WHERE mf_c.deleted_at IS NULL
                         GROUP BY mi_c.media_title_id)',
            'on'    => 'ctm.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mi_c.media_title_id = mi.media_title_id',
        ],
        // A title's running time is the sum of the time of each episode or track, each part of one, and
        // the film, so two copies count once, by the longest, and the parts of one add up. A file of
        // several episodes gives each an equal share of its time, because nothing says where one ends,
        // so a double beside the files of its episodes is not added to them. An extra is not the
        // title's running time and is left out.
        // The plus keeps SQLite from seeking the lines of no extra, which are nearly all of them,
        // where a page asks for its own titles.
        'title_runtime'       => [
            'alias' => 'ctr',
            'sql'   => "(SELECT ti_c.title_id AS title_id, ROUND(SUM(ti_c.duration), 3) AS total_duration
                         FROM (SELECT mi_c.media_title_id AS title_id,
                                      MAX({{DURATION_SHARE}}) AS duration
                                 FROM media_items mi_c
                                 JOIN media_files mf_c ON mf_c.media_item_id = mi_c.id AND mf_c.deleted_at IS NULL
                                 JOIN mediainfo_general_tracks mg_c ON mg_c.media_file_id = mf_c.id
                                 LEFT JOIN media_entry_items mei_c ON mei_c.media_item_id = mi_c.id
                                WHERE +mi_c.media_title_extra_id IS NULL AND {{SCOPE}}
                                GROUP BY mi_c.media_title_id, {{HELD_KEY}}) ti_c
                         GROUP BY ti_c.title_id)",
            'on'    => 'ctr.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mi_c.media_title_id = mi.media_title_id',
        ],
        // A title's items are the episodes or tracks, the parts of one, the films, and the extras a
        // video or audio file of the title holds now, and each video no name identified. Two copies
        // count once, and a file of two episodes counts both. A side file is none of them.
        'title_items'         => [
            'alias' => 'cti',
            'sql'   => '(SELECT mi_c.media_title_id AS title_id, COUNT(DISTINCT {{HELD_KEY}}) AS item_count
                         FROM media_items mi_c
                         LEFT JOIN media_entry_items mei_c ON mei_c.media_item_id = mi_c.id
                         WHERE mi_c.kind <> {{COMPANION_ITEM_KIND}}
                           AND EXISTS (SELECT 1 FROM media_files mf_c WHERE mf_c.media_item_id = mi_c.id AND mf_c.deleted_at IS NULL)
                         GROUP BY mi_c.media_title_id)',
            'on'    => 'cti.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mi_c.media_title_id = mi.media_title_id',
        ],
        'title_entries'       => [
            'alias' => 'cte',
            'sql'   => '(SELECT me_c.media_title_id AS title_id, COUNT(*) AS entry_count
                         FROM media_entries me_c
                         GROUP BY me_c.media_title_id)',
            'on'    => 'cte.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'me_c.media_title_id = mi.media_title_id',
        ],
        // A volume counts through its entries, so a disc a song moved off, which keeps its row
        // and holds no track, is not counted.
        'title_volumes'       => [
            'alias' => 'ctv',
            'sql'   => '(SELECT me_v.media_title_id AS title_id, COUNT(DISTINCT me_v.media_volume_id) AS volume_count
                         FROM media_entries me_v
                         GROUP BY me_v.media_title_id)',
            'on'    => 'ctv.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'me_v.media_title_id = mi.media_title_id',
        ],
        // Entries that have a live file, which is the other half of "missing episodes".
        'title_filled'        => [
            'alias' => 'ctd',
            'sql'   => '(SELECT mei_c.media_title_id AS title_id,
                                COUNT(DISTINCT mei_c.media_entry_id) AS filled_count
                         FROM media_entry_items mei_c
                         JOIN media_items hi_c ON hi_c.id = mei_c.media_item_id AND {{HOLDS_ITS_ENTRIES}}
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         GROUP BY mei_c.media_title_id)',
            'on'    => 'ctd.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mei_c.media_title_id = mi.media_title_id',
        ],
        'title_people'        => [
            'alias' => 'ctp',
            'sql'   => '(SELECT mtp_c.media_title_id AS title_id, COUNT(DISTINCT mtp_c.person_id) AS person_count
                         FROM media_title_people mtp_c
                         WHERE (mtp_c.provider_connection_id IS NULL OR mtp_c.provider_connection_id <= 0 OR +mtp_c.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')
                         GROUP BY mtp_c.media_title_id)',
            'on'    => 'ctp.title_id = mi.media_title_id',
            'needs' => 'media_items',
            'scope' => 'mtp_c.media_title_id = mi.media_title_id',
        ],

        // Volume-grain groupings
        // A file holds several episodes of a season on several links, and it is read at the first of
        // them, so a sum or an average takes each file once for each season.
        'volume_files'        => [
            'alias' => 'cvf',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id,
                                COUNT(*) AS file_count,
                                SUM(mf_c.file_size) AS total_file_size,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mf_c.file_size END) AS avg_file_size
                         FROM media_entry_items mei_c
                         JOIN media_entries me_c ON me_c.id = mei_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         WHERE {{FIRST_LINK_IN_VOLUME}}
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cvf.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],
        'volume_media'        => [
            'alias' => 'cvm',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mg_c.duration END) AS avg_duration,
                                AVG(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mg_c.overall_bit_rate END) AS avg_bit_rate
                         FROM media_entry_items mei_c
                         JOIN media_entries me_c ON me_c.id = mei_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         JOIN mediainfo_general_tracks mg_c ON mg_c.media_file_id = mf_c.id
                         WHERE {{FIRST_LINK_IN_VOLUME}}
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cvm.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],
        'volume_entries'      => [
            'alias' => 'cve',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id, COUNT(*) AS entry_count
                         FROM media_entries me_c
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cve.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],
        'volume_filled'       => [
            'alias' => 'cvd',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id,
                                COUNT(DISTINCT mei_c.media_entry_id) AS filled_count
                         FROM media_entry_items mei_c
                         JOIN media_items hi_c ON hi_c.id = mei_c.media_item_id AND {{HOLDS_ITS_ENTRIES}}
                         JOIN media_entries me_c ON me_c.id = mei_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cvd.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],
        // The DB-truth replacements for FindMixedAudioLanguage / FindMixedResolution:
        // how many distinct audio languages, and video heights, a season's files carry.
        // Two tables rather than one, because joining mediainfo_audio_tracks and
        // mediainfo_video_tracks in a single GROUP BY multiplies each file's audio tracks by its
        // video tracks before aggregating, which measured 5.3 s against ~1 s apart.
        'volume_audio_spread' => [
            'alias' => 'cva',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id,
                                COUNT(DISTINCT ma_c.language_normalized) AS audio_lang_count
                         FROM media_entry_items mei_c
                         JOIN media_entries me_c ON me_c.id = mei_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         JOIN mediainfo_audio_tracks ma_c ON ma_c.media_file_id = mf_c.id
                              AND ma_c.language_normalized IS NOT NULL
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cva.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],
        'volume_video_spread' => [
            'alias' => 'cvv',
            'sql'   => '(SELECT me_c.media_volume_id AS volume_id,
                                COUNT(DISTINCT mv_c.height) AS height_count
                         FROM media_entry_items mei_c
                         JOIN media_entries me_c ON me_c.id = mei_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         JOIN mediainfo_video_tracks mv_c ON mv_c.media_file_id = mf_c.id
                              AND mv_c.height IS NOT NULL AND {{COUNTED_TRACK_IS_VIDEO}}
                         GROUP BY me_c.media_volume_id)',
            'on'    => 'cvv.volume_id = me.media_volume_id',
            'needs' => 'entries',
            'scope' => 'me_c.media_volume_id = me.media_volume_id',
        ],

        // Entry-grain groupings
        // One row for each line, over the files of every entry it holds, so a file of two episodes
        // counts the files of both. A file finds its row by its own line, which saves a filter the
        // two joins to its first entry. The files are counted once for each entry, whose count a line
        // of one entry takes, and once for each set of several entries, because a line that read the
        // other lines of its entries itself would make twice as many copies four times the work.
        // `file_count` counts every file on the entries, a subtitle named after the episode
        // included. `media_file_count` counts only the files that carry media, so two of them
        // mean two copies or versions of the episode or track.
        'entry_files'         => [
            'alias' => 'cef',
            'sql'   => '(WITH {{LINES_OF_SEVERAL}}, set_counts AS MATERIALIZED (
                            SELECT st_c.set_key AS set_key,
                                   COUNT(DISTINCT mf_c.id) AS file_count,
                                   COUNT(DISTINCT CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mf_c.id END) AS media_file_count
                            FROM {{SETS_OF_SEVERAL}} st_c
                            CROSS JOIN media_entry_items mep_c ON mep_c.media_item_id = st_c.first_item_id
                            CROSS JOIN media_entry_items mei_c ON mei_c.media_entry_id = mep_c.media_entry_id
                            CROSS JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id AND mf_c.deleted_at IS NULL
                            GROUP BY st_c.set_key)
                         SELECT mep_c.media_item_id AS item_id, ec_c.file_count AS file_count, ec_c.media_file_count AS media_file_count
                         FROM (SELECT mei_c.media_entry_id AS entry_id,
                                      COUNT(*) AS file_count,
                                      COUNT(CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN 1 END) AS media_file_count
                               FROM media_entry_items mei_c
                               JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id AND mf_c.deleted_at IS NULL
                               GROUP BY mei_c.media_entry_id) ec_c
                         {{LINES_OF_ONE}}
                         UNION ALL
                         SELECT ls_c.item_id, sc_c.file_count, sc_c.media_file_count
                         FROM lines_of_several ls_c CROSS JOIN set_counts sc_c ON sc_c.set_key = ls_c.set_key)',
            'page'  => '(SELECT mep_c.media_item_id AS item_id,
                                COUNT(DISTINCT mf_c.id) AS file_count,
                                COUNT(DISTINCT CASE WHEN {{COUNTED_FILE_CARRIES_MEDIA}} THEN mf_c.id END) AS media_file_count
                         FROM media_entry_items mep_c
                         JOIN media_entry_items mei_c ON mei_c.media_entry_id = mep_c.media_entry_id
                         JOIN media_files mf_c ON mf_c.media_item_id = mei_c.media_item_id
                              AND mf_c.deleted_at IS NULL
                         GROUP BY mep_c.media_item_id)',
            'on'    => 'cef.item_id = mf.media_item_id',
            'needs' => '',
            'scope' => 'mep_c.media_item_id = mf.media_item_id',
        ],
        // `item_count` counts the sets of episodes or tracks that hold an entry of the line, each copy
        // of a set once by its identity key, and a subtitle whose line names no video holds none. It is
        // a group of its own, so a count of the files does not wait for the keys.
        'entry_items'         => [
            'alias' => 'cei',
            'sql'   => '(WITH {{LINES_OF_SEVERAL}}, set_counts AS MATERIALIZED (
                            SELECT st_c.set_key AS set_key,
                                   COUNT(DISTINCT CASE WHEN {{ITEM_HOLDS_ITS_ENTRIES}} THEN {{IDENTITY_KEY}} END) AS item_count
                            FROM {{SETS_OF_SEVERAL}} st_c
                            CROSS JOIN media_entry_items mep_c ON mep_c.media_item_id = st_c.first_item_id
                            CROSS JOIN media_entry_items mei_c ON mei_c.media_entry_id = mep_c.media_entry_id
                            CROSS JOIN media_items mi_c ON mi_c.id = mei_c.media_item_id
                            WHERE {{ITEM_HAS_A_FILE}}
                            GROUP BY st_c.set_key)
                         SELECT mep_c.media_item_id AS item_id, ec_c.item_count AS item_count
                         FROM (SELECT mei_c.media_entry_id AS entry_id,
                                      COUNT(DISTINCT CASE WHEN {{ITEM_HOLDS_ITS_ENTRIES}} THEN {{IDENTITY_KEY}} END) AS item_count
                               FROM media_entry_items mei_c
                               JOIN media_items mi_c ON mi_c.id = mei_c.media_item_id
                               WHERE {{ITEM_HAS_A_FILE}}
                               GROUP BY mei_c.media_entry_id) ec_c
                         {{LINES_OF_ONE}}
                         UNION ALL
                         SELECT ls_c.item_id, sc_c.item_count
                         FROM lines_of_several ls_c CROSS JOIN set_counts sc_c ON sc_c.set_key = ls_c.set_key)',
            'page'  => '(SELECT mep_c.media_item_id AS item_id,
                                COUNT(DISTINCT CASE WHEN {{ITEM_HOLDS_ITS_ENTRIES}} THEN {{IDENTITY_KEY}} END) AS item_count
                         FROM media_entry_items mep_c
                         JOIN media_entry_items mei_c ON mei_c.media_entry_id = mep_c.media_entry_id
                         JOIN media_items mi_c ON mi_c.id = mei_c.media_item_id
                         WHERE {{ITEM_HAS_A_FILE}}
                         GROUP BY mep_c.media_item_id)',
            'on'    => 'cei.item_id = mf.media_item_id',
            'needs' => '',
            'scope' => 'mep_c.media_item_id = mf.media_item_id',
        ],
    ];

    /**
     * Every calculated field, keyed `<calc_group>.<field>`.
     *
     * - `label` is the builder label, and it is unique within its subgroup.
     * - `help` is the sentence the column picker and the column's header show in a tooltip, on a
     *   field whose label does not say what it counts or when it is empty.
     * - `type` drives value parsing, where bytes, seconds and bitrate accept "4GB" and
     *   "1h30m", and display formatting, as a physical field's type does.
     * - `sql` is the scalar expression. It correlates on `mf` unless `derived` is set.
     * - `derived` is a key into {@see self::DERIVED_TABLES}, and the expression then references
     *               that table's alias.
     * - `needs` is the outer join the expression references beyond `mf`, where `titles`
     *   means `mt`, `title_details` means `mt` and its `media_title_details` alias `mtd`,
     *   and `general` means `mg`. A derived table declares its own.
     * - `value_type`, `operators` and `static_values` are the filter shape, and a field that
     *   omits them is numeric and takes the range operators, which is what every field here
     *   was until one of them answered with a word.
     *
     * @var array<string, array{label: string, help?: string, type: string, sql: string, derived?: string,
     *     needs?: string, value_type?: string, operators?: list<string>,
     *     static_values?: list<string>}>
     */
    private const array FIELDS = [
        // File What the scan made of this file's name, in one word, which no column records
        // because every part of it is a shape in the identity chain rather than a value. An
        // unmanicured library is where it was asked for: the app and a media server can
        // recognize disjoint halves of one folder and nothing on the page says which half
        // happened to a given row.
        //
        // The order of the branches is the answer's precedence, not a convenience. An entry
        // outranks everything, because a file that resolved to one is parsed whatever else is true
        // of it, a subtitle whose line holds its episode included. An album is the exception, because
        // its companions name no track, and a cover on one was put there by an earlier version. `Disc` is next: every file of a
        // film's BDMV or VIDEO_TS tree, clips and navigation files alike, which the writing tasks
        // leave whole. A film is next, because a movie library has no episode to parse and a line of
        // a video there is the whole of a correct answer. `Extra` is a film's trailer or featurette
        // on a line of its extra, beside the film. `Loose title` is then the file that had to become
        // its own title, which is the split the lab measures. `Companion` is a file that is not media
        // and links no entry. `Unparsed` is what is left: a video on a line that links nothing,
        // which is what the resolver does with a name it could not read.
        //
        // NULL is a file no item owns yet, which is a row mid-scan rather than a state.
        'calc_file.parse_state'                     => [
            'label'         => 'Parse State',
            'type'          => 'text',
            'value_type'    => 'static_enum',
            'operators'     => ['eq', 'neq', 'is_null', 'is_not_null'],
            'static_values' => self::PARSE_STATES,
            'needs'         => 'titles',
            'sql'           => "(CASE
                                   WHEN mei_primary.media_entry_id IS NOT NULL
                                        AND NOT (mt.kind = {{MUSIC_TITLE_KIND}} AND ({{CARRIES_NO_MEDIA}}))
                                        THEN CASE WHEN mt.kind = {{MUSIC_TITLE_KIND}} THEN 'Track' ELSE 'Episode' END
                                   WHEN mt.kind = {{MOVIE_TITLE_KIND}} AND mt.title_path <> ''
                                        AND {{IN_DISC_FOLDER}} THEN 'Disc'
                                   WHEN mi.kind = {{MEDIA_ITEM_KIND}} AND mt.kind = {{MOVIE_TITLE_KIND}}
                                        AND NOT ({{CARRIES_NO_MEDIA}}) THEN 'Film'
                                   WHEN mi.kind = {{EXTRA_ITEM_KIND}} AND NOT ({{CARRIES_NO_MEDIA}}) THEN 'Extra'
                                   WHEN mt.title_path <> '' AND mt.title_path = mf.file_path THEN 'Loose title'
                                   WHEN {{CARRIES_NO_MEDIA}} THEN 'Companion'
                                   WHEN mi.kind = {{MEDIA_ITEM_KIND}} THEN 'Unparsed'
                                   ELSE NULL
                               END)",
        ],
        'calc_file.duplicate_group_size'            => [
            'label'   => 'Duplicate Group Size',
            'type'    => 'integer',
            'derived' => 'file_edge',
            'sql'     => 'COALESCE(cfe.file_count, 1)',
        ],
        'calc_file.item_file_count'                 => [
            'label'   => 'Files on This Item',
            'type'    => 'integer',
            'derived' => 'file_item',
            'sql'     => 'COALESCE(cfi.file_count, 0)',
        ],
        // Empty for a file that links no episode or track, such as a film, an extra, a picture of a
        // title, and a video whose name gave none, because it has none to count. A side file's line
        // links what its video's line links, so a subtitle or an NFO file counts its video's episodes.
        'calc_file.entry_count'                     => [
            'label'   => 'Episodes in File',
            'help'    => 'Counts the episodes or tracks that one file holds, so a file named S01E01-E03 counts 3. A subtitle or an NFO file beside a video counts the episodes of the video.',
            'type'    => 'integer',
            'derived' => 'file_entries',
            'sql'     => 'cfn.entry_count',
        ],
        // The number of versions the History dialog counts for the file.
        'calc_file.version_count'                   => [
            'label'   => 'File Versions',
            'help'    => 'Counts the versions of this file, the current one included, so 1 means the file was never replaced. Moving or renaming the file does not add a version.',
            'type'    => 'integer',
            'derived' => 'file_versions',
            'sql'     => 'COALESCE(cfv.version_count, 1)',
        ],
        // Empty for a whole file. See self::IS_FIRST_PART_SQL for how a first part is told.
        'calc_file.part_number'                     => [
            'label'   => 'Part Number',
            'help'    => 'Shows which part this file is when an episode or a movie is split into several files. It is empty for a file that holds all of it.',
            'type'    => 'integer',
            'derived' => 'file_part',
            'sql'     => 'cfp.part_number',
        ],
        // The file name the video has now, so a side file whose video is gone from the disk follows
        // none, as one whose name fits no video of its folder does.
        'calc_file.video_filename'                  => [
            'label'      => 'Belongs to Video',
            'help'       => 'Shows the file name of the video that this file, such as a subtitle or an NFO file, stands beside. It is empty for a video.',
            'type'       => 'text',
            'value_type' => 'free',
            'operators'  => ['eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_null', 'is_not_null'],
            'needs'      => 'media_items',
            'sql'        => '(SELECT _cbv.filename FROM media_files _cbv WHERE _cbv.media_item_id = mi.video_item_id AND _cbv.deleted_at IS NULL
                              ORDER BY _cbv.id DESC LIMIT 1)',
        ],
        'calc_file.directory_file_count'            => [
            'label'   => 'Files in Folder',
            'type'    => 'integer',
            'derived' => 'file_dir',
            'sql'     => 'COALESCE(cfd.file_count, 0)',
        ],
        'calc_file.directory_extension_count'       => [
            'label'   => 'Extensions in Folder',
            'type'    => 'integer',
            'derived' => 'file_dir',
            'sql'     => 'COALESCE(cfd.ext_count, 0)',
        ],
        // When the file joined the library by its sources. LibraryAddedDates owns the read.
        'calc_file.added_at'                        => [
            'label' => 'File Added',
            'type'  => 'unix_timestamp',
            'sql'   => LibraryAddedDates::FILE_SQL,
        ],

        // Title
        'calc_title.file_count'                     => [
            'label'   => 'Files in Title',
            'type'    => 'integer',
            'derived' => 'title_files',
            'sql'     => 'COALESCE(ctf.file_count, 0)',
        ],
        'calc_title.item_count'                     => [
            'label'   => 'Items in Title',
            'help'    => 'Counts the episodes or tracks, the parts, and the extras of the title that have a file now. Two copies of an episode count as one, and a file of two episodes counts as two.',
            'type'    => 'integer',
            'derived' => 'title_items',
            'sql'     => 'COALESCE(cti.item_count, 0)',
        ],
        'calc_title.entry_count'                    => [
            'label'   => 'Entries Defined',
            'type'    => 'integer',
            'derived' => 'title_entries',
            'sql'     => 'COALESCE(cte.entry_count, 0)',
        ],
        'calc_title.volume_count'                   => [
            'label'   => 'Seasons / Discs',
            'type'    => 'integer',
            'derived' => 'title_volumes',
            'sql'     => 'COALESCE(ctv.volume_count, 0)',
        ],
        'calc_title.entry_with_file_count'          => [
            'label'   => 'Entries with a File',
            'type'    => 'integer',
            'derived' => 'title_filled',
            'sql'     => 'COALESCE(ctd.filled_count, 0)',
        ],
        'calc_title.missing_entry_count'            => [
            'label'   => 'Entries Missing',
            'type'    => 'integer',
            'derived' => 'title_entries+title_filled',
            'sql'     => 'MAX(COALESCE(cte.entry_count, 0) - COALESCE(ctd.filled_count, 0), 0)',
        ],
        'calc_title.completion_percent'             => [
            'label'   => 'Completion %',
            'type'    => 'decimal',
            'derived' => 'title_entries+title_filled',
            'sql'     => 'CASE WHEN COALESCE(cte.entry_count, 0) > 0
                               THEN (COALESCE(ctd.filled_count, 0) * 100.0) / cte.entry_count
                               ELSE NULL END',
        ],
        'calc_title.total_file_size'                => [
            'label'   => 'Title Total Size',
            'type'    => 'bytes',
            'derived' => 'title_files',
            'sql'     => 'COALESCE(ctf.total_file_size, 0)',
        ],
        'calc_title.avg_file_size'                  => [
            'label'   => 'Title Avg Size',
            'type'    => 'bytes',
            'derived' => 'title_files',
            'sql'     => 'ctf.avg_file_size',
        ],
        'calc_title.total_duration'                 => [
            'label'   => 'Title Total Duration',
            'help'    => 'Adds the running time of each episode or track once. Where an episode has two copies of different lengths, it counts the longer one, and a file of several episodes counts as an equal share for each of them.',
            'type'    => 'seconds',
            'derived' => 'title_runtime',
            'sql'     => 'ctr.total_duration',
        ],
        'calc_title.avg_duration'                   => [
            'label'   => 'Title Avg Duration',
            'type'    => 'seconds',
            'derived' => 'title_media',
            'sql'     => 'ctm.avg_duration',
        ],
        'calc_title.avg_bit_rate'                   => [
            'label'   => 'Title Avg Bit Rate',
            'type'    => 'bitrate',
            'derived' => 'title_media',
            'sql'     => 'ctm.avg_bit_rate',
        ],
        // The per-file outlier measures behind FindAbnormalEpisodeSize / …Time, expressed
        // against the whole title instead of one season. Signed: negative = below average.
        'calc_title.file_size_deviation_pct'        => [
            'label'   => 'Size Deviation from Title %',
            'type'    => 'decimal',
            'derived' => 'title_files',
            'sql'     => 'CASE WHEN COALESCE(ctf.avg_file_size, 0) > 0
                               THEN ((mf.file_size - ctf.avg_file_size) * 100.0) / ctf.avg_file_size
                               ELSE NULL END',
        ],
        'calc_title.distinct_extension_count'       => [
            'label'   => 'Distinct Extensions',
            'type'    => 'integer',
            'derived' => 'title_files',
            'sql'     => 'COALESCE(ctf.ext_count, 0)',
        ],
        'calc_title.distinct_directory_count'       => [
            'label'   => 'Distinct Folders',
            'type'    => 'integer',
            'derived' => 'title_files',
            'sql'     => 'COALESCE(ctf.dir_count, 0)',
        ],
        'calc_title.people_count'                   => [
            'label'   => 'Credited People',
            'type'    => 'integer',
            'derived' => 'title_people',
            'sql'     => 'COALESCE(ctp.person_count, 0)',
        ],
        'calc_title.genre_count'                    => [
            'label' => 'Genre Count',
            'type'  => 'integer',
            'needs' => 'title_details',
            // Counted as elements, because a genre's own name may hold a comma.
            'sql'   => "(CASE WHEN json_valid(mtd.genres_json) THEN json_array_length(mtd.genres_json) ELSE 0 END)",
        ],

        // People
        // Unified across both credit grains, mirroring the People filter group: album/title
        // credits plus per-track credits, deduplicated by person.
        'calc_people.credit_count'                  => [
            'label' => 'People Count',
            'type'  => 'integer',
            'needs' => 'titles',
            'sql'   => '(SELECT COUNT(*) FROM (
                            SELECT _cpt.person_id FROM media_title_people _cpt
                            WHERE _cpt.media_title_id = mt.id AND (_cpt.provider_connection_id IS NULL OR _cpt.provider_connection_id <= 0 OR +_cpt.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')
                            UNION
                            SELECT _cpe.person_id FROM media_entry_items _cpi
                            JOIN media_entry_people _cpe ON _cpe.media_entry_id = _cpi.media_entry_id
                            WHERE _cpi.media_item_id = mf.media_item_id))',
        ],
        'calc_people.role_count'                    => [
            'label' => 'Distinct Role Count',
            'type'  => 'integer',
            'needs' => 'titles',
            'sql'   => '(SELECT COUNT(*) FROM (
                            SELECT _crt.role_kind FROM media_title_people _crt
                            WHERE _crt.media_title_id = mt.id AND (_crt.provider_connection_id IS NULL OR _crt.provider_connection_id <= 0 OR +_crt.provider_connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')
                            UNION
                            SELECT _cre.role_kind FROM media_entry_items _cri
                            JOIN media_entry_people _cre ON _cre.media_entry_id = _cri.media_entry_id
                            WHERE _cri.media_item_id = mf.media_item_id))',
        ],

        // Season / Disc
        // A film has no season, so its counts are empty, as its averages are. A season with an entry
        // has a row in `volume_entries`, which tells a spread of none from no season.
        'calc_volume.file_count'                    => [
            'label'   => 'Files in Season / Disc',
            'type'    => 'integer',
            'derived' => 'volume_files',
            'sql'     => 'cvf.file_count',
        ],
        'calc_volume.entry_count'                   => [
            'label'   => 'Entries Defined',
            'type'    => 'integer',
            'derived' => 'volume_entries',
            'sql'     => 'cve.entry_count',
        ],
        'calc_volume.missing_entry_count'           => [
            'label'   => 'Entries Missing',
            'type'    => 'integer',
            'derived' => 'volume_entries+volume_filled',
            'sql'     => 'CASE WHEN cve.entry_count IS NOT NULL THEN MAX(cve.entry_count - COALESCE(cvd.filled_count, 0), 0) END',
        ],
        'calc_volume.completion_percent'            => [
            'label'   => 'Completion %',
            'type'    => 'decimal',
            'derived' => 'volume_entries+volume_filled',
            'sql'     => 'CASE WHEN COALESCE(cve.entry_count, 0) > 0
                               THEN (COALESCE(cvd.filled_count, 0) * 100.0) / cve.entry_count
                               ELSE NULL END',
        ],
        'calc_volume.total_file_size'               => [
            'label'   => 'Season / Disc Total Size',
            'type'    => 'bytes',
            'derived' => 'volume_files',
            'sql'     => 'cvf.total_file_size',
        ],
        // The three season averages FindAbnormalEpisodeSize computes in beforeBatch().
        'calc_volume.avg_file_size'                 => [
            'label'   => 'Season / Disc Avg Size',
            'type'    => 'bytes',
            'derived' => 'volume_files',
            'sql'     => 'cvf.avg_file_size',
        ],
        'calc_volume.avg_duration'                  => [
            'label'   => 'Season / Disc Avg Duration',
            'type'    => 'seconds',
            'derived' => 'volume_media',
            'sql'     => 'cvm.avg_duration',
        ],
        'calc_volume.avg_bit_rate'                  => [
            'label'   => 'Season / Disc Avg Bit Rate',
            'type'    => 'bitrate',
            'derived' => 'volume_media',
            'sql'     => 'cvm.avg_bit_rate',
        ],
        // …and the per-file deviations it flags on. `> 100` finds an episode at more than
        // double its season average; `< -50` finds one at less than half.
        'calc_volume.file_size_deviation_pct'       => [
            'label'   => 'Size Deviation from Season / Disc %',
            'type'    => 'decimal',
            'derived' => 'volume_files',
            'sql'     => 'CASE WHEN COALESCE(cvf.avg_file_size, 0) > 0
                               THEN ((mf.file_size - cvf.avg_file_size) * 100.0) / cvf.avg_file_size
                               ELSE NULL END',
        ],
        'calc_volume.distinct_audio_language_count' => [
            'label'   => 'Distinct Audio Languages',
            'type'    => 'integer',
            'derived' => 'volume_audio_spread+volume_entries',
            'sql'     => 'CASE WHEN cve.entry_count IS NOT NULL THEN COALESCE(cva.audio_lang_count, 0) END',
        ],
        'calc_volume.distinct_resolution_count'     => [
            'label'   => 'Distinct Video Heights',
            'type'    => 'integer',
            'derived' => 'volume_video_spread+volume_entries',
            'sql'     => 'CASE WHEN cve.entry_count IS NOT NULL THEN COALESCE(cvv.height_count, 0) END',
        ],

        // Episode / Track
        'calc_entry.file_count'                     => [
            'label'   => 'Files on This Episode / Track',
            'help'    => 'Counts the files of one episode or track, its subtitles and NFO files included. For a file that holds several episodes, it counts the files of all of them.',
            'type'    => 'integer',
            'derived' => 'entry_files',
            'sql'     => 'COALESCE(cef.file_count, 0)',
        ],
        'calc_entry.media_file_count'               => [
            'label'   => 'Media Files on This Episode / Track',
            'help'    => 'Counts the video or audio files of one episode or track, so 2 means two copies or two parts. For a file that holds several episodes, it counts the files of all of them. To find such a file, use ' . NameMark::OPEN . 'Episodes in File' . NameMark::CLOSE . '.',
            'type'    => 'integer',
            'derived' => 'entry_files',
            'sql'     => 'COALESCE(cef.media_file_count, 0)',
        ],
        'calc_entry.item_count'                     => [
            'label'   => 'Items on This Episode / Track',
            'help'    => 'Counts the different sets of episodes or tracks that hold this one, so 2 means that one file holds it alone and another holds it together with other episodes. For a file that holds several episodes, it counts the sets that hold any of them.',
            'type'    => 'integer',
            'derived' => 'entry_items',
            'sql'     => 'COALESCE(cei.item_count, 0)',
        ],

        // General
        'calc_general.track_count_total'            => [
            'label' => 'Total Track Count',
            'type'  => 'integer',
            'needs' => 'general',
            'sql'   => 'CASE WHEN COALESCE(mg.video_count, mg.audio_count, mg.text_count, mg.image_count, mg.menu_count, mg.other_count) IS NOT NULL
                         THEN COALESCE(mg.video_count, 0) + COALESCE(mg.audio_count, 0)
                         + COALESCE(mg.text_count, 0) + COALESCE(mg.image_count, 0)
                         + COALESCE(mg.menu_count, 0) + COALESCE(mg.other_count, 0) END',
        ],
        // Container bytes no track accounts for, so a bloated remux shows up here. It is
        // guarded, because it means something only when at least one track reports a
        // stream size. Without the guard, an unscanned file, or one whose container omits
        // per-stream sizes, which is 4,400 files on the reference library, reports its whole
        // file size as overhead and turns a > filter into a list of false positives. NULL
        // means not measurable, as it does for the other mediainfo-derived averages.
        'calc_general.container_overhead_bytes'     => [
            'label' => 'Container Overhead',
            'type'  => 'bytes',
            'sql'   => '(CASE WHEN EXISTS (SELECT 1 FROM mediainfo_video_tracks _cox WHERE _cox.media_file_id = mf.id AND _cox.stream_size IS NOT NULL)
                               OR EXISTS (SELECT 1 FROM mediainfo_audio_tracks _coy WHERE _coy.media_file_id = mf.id AND _coy.stream_size IS NOT NULL)
                               OR EXISTS (SELECT 1 FROM mediainfo_text_tracks _coz WHERE _coz.media_file_id = mf.id AND _coz.stream_size IS NOT NULL)
                         THEN mf.file_size
                              - COALESCE((SELECT SUM(_cov.stream_size) FROM mediainfo_video_tracks _cov WHERE _cov.media_file_id = mf.id), 0)
                              - COALESCE((SELECT SUM(_coa.stream_size) FROM mediainfo_audio_tracks _coa WHERE _coa.media_file_id = mf.id), 0)
                              - COALESCE((SELECT SUM(_cot.stream_size) FROM mediainfo_text_tracks _cot WHERE _cot.media_file_id = mf.id), 0)
                         ELSE NULL END)',
        ],
        'calc_general.language_count_all'           => [
            'label' => 'Languages (Audio + Text)',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM (
                            SELECT _cla.language_normalized AS lang FROM mediainfo_audio_tracks _cla
                            WHERE _cla.media_file_id = mf.id AND _cla.language_normalized IS NOT NULL
                            UNION
                            SELECT _clt.language_normalized FROM mediainfo_text_tracks _clt
                            WHERE _clt.media_file_id = mf.id AND _clt.language_normalized IS NOT NULL)), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],

        // Video
        'calc_video.track_count'                    => [
            'label' => 'Video Track Count',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_video_tracks _cvt WHERE _cvt.media_file_id = mf.id), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_video.hdr_track_count'                => [
            'label' => 'HDR Track Count',
            'type'  => 'integer',
            'sql'   => "COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_video_tracks _cvh
                         WHERE _cvh.media_file_id = mf.id AND _cvh.hdr_format IS NOT NULL AND _cvh.hdr_format != ''), 0), " . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_video.max_height'                     => [
            'label' => 'Max Video Height',
            'type'  => 'integer',
            'sql'   => '(SELECT MAX(_cvm.height) FROM mediainfo_video_tracks _cvm WHERE _cvm.media_file_id = mf.id AND {{MAX_HEIGHT_TRACK_IS_VIDEO}})',
        ],
        'calc_video.total_stream_size'              => [
            'label' => 'Video Stream Size',
            'type'  => 'bytes',
            'sql'   => '(SELECT SUM(_cvs.stream_size) FROM mediainfo_video_tracks _cvs WHERE _cvs.media_file_id = mf.id)',
        ],

        // Audio
        // `und` is stored as NULL (see the MediaInfo section of docs/APP_COMPONENTS.md), so an
        // unknown-language track does not inflate the distinct count, which is the same
        // exclusion LibraryStatisticsCalculator applies to its library-wide language totals.
        'calc_audio.language_count'                 => [
            'label' => 'Audio Language Count',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(DISTINCT _cal.language_normalized) FROM mediainfo_audio_tracks _cal
                         WHERE _cal.media_file_id = mf.id AND _cal.language_normalized IS NOT NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.undefined_language_count'       => [
            'label' => 'Undefined Language Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks _cau
                         WHERE _cau.media_file_id = mf.id AND _cau.language_normalized IS NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.format_count'                   => [
            'label' => 'Audio Format Count',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(DISTINCT _caf.format) FROM mediainfo_audio_tracks _caf
                         WHERE _caf.media_file_id = mf.id AND _caf.format IS NOT NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.max_channels'                   => [
            'label' => 'Max Audio Channels',
            'type'  => 'integer',
            'sql'   => '(SELECT MAX(_cac.channels) FROM mediainfo_audio_tracks _cac WHERE _cac.media_file_id = mf.id)',
        ],
        'calc_audio.min_channels'                   => [
            'label' => 'Min Audio Channels',
            'type'  => 'integer',
            'sql'   => '(SELECT MIN(_cam.channels) FROM mediainfo_audio_tracks _cam WHERE _cam.media_file_id = mf.id)',
        ],
        'calc_audio.default_count'                  => [
            'label' => 'Default Audio Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks _cad
                         WHERE _cad.media_file_id = mf.id AND _cad."default" = 1), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.forced_count'                   => [
            'label' => 'Forced Audio Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks _caq
                         WHERE _caq.media_file_id = mf.id AND _caq."forced" = 1), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.commentary_count'               => [
            'label' => 'Commentary Tracks',
            'type'  => 'integer',
            'sql'   => "COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks _cak
                         WHERE _cak.media_file_id = mf.id AND LOWER(COALESCE(_cak.title, '')) LIKE '%commentary%'), 0), " . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_audio.total_stream_size'              => [
            'label' => 'Audio Stream Size',
            'type'  => 'bytes',
            'sql'   => '(SELECT SUM(_cas.stream_size) FROM mediainfo_audio_tracks _cas WHERE _cas.media_file_id = mf.id)',
        ],
        'calc_audio.max_bit_rate'                   => [
            'label' => 'Max Audio Bit Rate',
            'type'  => 'bitrate',
            'sql'   => '(SELECT MAX(_cab.bit_rate) FROM mediainfo_audio_tracks _cab WHERE _cab.media_file_id = mf.id)',
        ],

        // Text
        'calc_text.language_count'                  => [
            'label' => 'Subtitle Language Count',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(DISTINCT _ctl.language_normalized) FROM mediainfo_text_tracks _ctl
                         WHERE _ctl.media_file_id = mf.id AND _ctl.language_normalized IS NOT NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.undefined_language_count'        => [
            'label' => 'Undetermined Subtitle Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks _ctu
                         WHERE _ctu.media_file_id = mf.id AND _ctu.language_normalized IS NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.format_count'                    => [
            'label' => 'Subtitle Format Count',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(DISTINCT _ctf.format) FROM mediainfo_text_tracks _ctf
                         WHERE _ctf.media_file_id = mf.id AND _ctf.format IS NOT NULL), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.forced_count'                    => [
            'label' => 'Forced Subtitle Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks _ctq
                         WHERE _ctq.media_file_id = mf.id AND _ctq."forced" = 1), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.default_count'                   => [
            'label' => 'Default Subtitle Tracks',
            'type'  => 'integer',
            'sql'   => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks _ctd
                         WHERE _ctd.media_file_id = mf.id AND _ctd."default" = 1), 0), ' . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.sdh_count'                       => [
            'label' => 'SDH Subtitle Tracks',
            'type'  => 'integer',
            'sql'   => "COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks _cts
                         WHERE _cts.media_file_id = mf.id
                           AND (LOWER(COALESCE(_cts.title, '')) LIKE '%sdh%'
                                OR LOWER(COALESCE(_cts.title, '')) LIKE '%hearing%')), 0), " . self::ZERO_WHEN_ANALYZED . ')',
        ],
        'calc_text.total_stream_size'               => [
            'label' => 'Subtitle Stream Size',
            'type'  => 'bytes',
            'sql'   => '(SELECT SUM(_ctz.stream_size) FROM mediainfo_text_tracks _ctz WHERE _ctz.media_file_id = mf.id)',
        ],
        // The provider and the score a subtitle manager such as Bazarr recorded for the download
        // of a subtitle file, which Tabularr keeps by the subtitle's content hash once New
        // Subtitles listed the file. Any other file, and a subtitle the history does not list,
        // has neither, and neither does one a subtitle manager recorded whose connection is off
        // or deleted, as every column of a connection that is off reads.
        'calc_text.download_provider'               => [
            'label'      => 'Subtitle Provider',
            'type'       => 'text',
            'value_type' => 'free',
            'operators'  => ['eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_null', 'is_not_null'],
            'sql'        => "(SELECT NULLIF(_ctp.provider, '') FROM media_new_subtitles _ctpn
                              JOIN media_subtitle_downloads _ctp ON _ctp.subtitle_hash = _ctpn.subtitle_hash AND _ctp.outcome = 'found'
                             WHERE _ctpn.media_file_id = mf.id AND ifnull(_ctpn.track_number, -1) = -1
                               AND +_ctp.connection_id IN " . ConnectionInUseSql::IN_USE_IDS . ')',
        ],
        'calc_text.download_score'                  => [
            'label' => 'Subtitle Score',
            'type'  => 'decimal',
            'sql'   => "(SELECT _ctr.score FROM media_new_subtitles _ctrn
                         JOIN media_subtitle_downloads _ctr ON _ctr.subtitle_hash = _ctrn.subtitle_hash AND _ctr.outcome = 'found'
                        WHERE _ctrn.media_file_id = mf.id AND ifnull(_ctrn.track_number, -1) = -1
                          AND +_ctr.connection_id IN " . ConnectionInUseSql::IN_USE_IDS . ')',
        ],
    ];

    /** True when `$source` is one of the calculated groups. */
    public static function isCalculatedSource(string $source): bool
    {
        return isset(self::SUBGROUPS[$source]);
    }

    /**
     * Calculated subgroups as `source => label`, in main-menu order.
     *
     * @return array<string, string>
     */
    public static function subgroups(): array
    {
        return self::SUBGROUPS;
    }

    /**
     * The fields of one subgroup as `field => meta`, preserving declaration order.
     *
     * @return array<string, array{label: string, help?: string, type: string, sql: string, derived?: string,
     *     needs?: string, value_type?: string, operators?: list<string>,
     *     static_values?: list<string>}>
     */
    public static function fieldsForSource(string $source): array
    {
        $out = [];
        $prefix = $source . '.';
        foreach (self::FIELDS as $key => $meta) {
            if (str_starts_with($key, $prefix)) {
                $out[substr($key, strlen($prefix))] = $meta;
            }
        }

        return $out;
    }

    /**
     * The SQL scalar expression for `<source>.<field>`, or null when unknown.
     *
     * The returned string is a code-defined constant, so it is safe to embed directly, and the
     * only way a calculated field ever reaches SQL. Callers must still bind rule values.
     */
    public static function expression(string $source, string $field): ?string
    {
        $meta = self::FIELDS[$source . '.' . $field] ?? null;

        return $meta === null ? null : self::collapse($meta['sql']);
    }

    /**
     * The rows a per-file count counts, or null for any other field. {@see PER_FILE_ROWS} says what
     * they are.
     *
     * @return array{from: string, where: string, count: string}|null
     */
    public static function perFileRows(string $source, string $field): ?array
    {
        return self::PER_FILE_ROWS[$source . '.' . $field] ?? null;
    }

    /** The column a people count counts distinct values of, by field. */
    private const array PEOPLE_COUNT_COLUMNS = ['calc_people.credit_count' => 'person_id', 'calc_people.role_count' => 'role_kind'];

    /**
     * The items whose people count is not 0 and passes `$comparison`, such as `IN (:v1)`, or null
     * for any other field. An item counts its title's credits and the entries' credits the title
     * does not hold. An item whose entries credit nobody else takes its title's count, so only the
     * items with such entries are summed one by one.
     */
    public static function peopleItemsSql(string $source, string $field, string $comparison): ?string
    {
        $column = self::PEOPLE_COUNT_COLUMNS[$source . '.' . $field] ?? null;
        if ($column === null) {
            return null;
        }

        return 'WITH _pt AS MATERIALIZED (SELECT mtp.media_title_id AS title_id, COUNT(DISTINCT mtp.' . $column . ') AS n
                     FROM media_title_people mtp WHERE ' . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . ' GROUP BY mtp.media_title_id),
                 _px AS MATERIALIZED (SELECT mei.media_item_id AS item_id, COUNT(DISTINCT ep.' . $column . ') AS n
                     FROM media_entry_items mei
                     JOIN media_entry_people ep ON ep.media_entry_id = mei.media_entry_id
                     JOIN media_items emi ON emi.id = mei.media_item_id
                    WHERE NOT EXISTS (SELECT 1 FROM media_title_people tp WHERE tp.media_title_id = emi.media_title_id AND tp.' . $column . ' = ep.' . $column . ' AND ' . ConnectionInUseSql::creditCounts('tp') . ')
                    GROUP BY mei.media_item_id)
            SELECT _px.item_id FROM _px JOIN media_items _pxi ON _pxi.id = _px.item_id LEFT JOIN _pt ON _pt.title_id = _pxi.media_title_id
             WHERE CAST(COALESCE(_pt.n, 0) + _px.n AS REAL) ' . $comparison . '
            UNION ALL
            SELECT _pti.id FROM _pt JOIN media_items _pti ON _pti.media_title_id = _pt.title_id
             WHERE CAST(_pt.n AS REAL) ' . $comparison . ' AND _pti.id NOT IN (SELECT item_id FROM _px)';
    }

    /** Every file's value of the field in one grouped pass, or null for a field without one. {@see VALUE_ROWS} says what. */
    public static function valueRows(string $source, string $field): ?string
    {
        return self::VALUE_ROWS[$source . '.' . $field] ?? null;
    }

    /**
     * Whether a field always has a value: a rollup's count or total that reads a number where the
     * rollup holds no row. Its `is_null` matches nothing and its `is_not_null` every file, so
     * neither needs the rollup.
     */
    public static function neverEmpty(string $source, string $field): bool
    {
        $meta = self::FIELDS[$source . '.' . $field] ?? null;

        return $meta !== null && preg_match('/^COALESCE\([a-z_]+\.[a-z_]+, -?\d+\)$/D', $meta['sql']) === 1;
    }

    /** The test that MediaInfo analyzed the file `mf`, whose per-file counts read 0 then rather than empty. */
    public static function analyzedSql(): string
    {
        return 'EXISTS ' . self::ZERO_WHEN_ANALYZED;
    }

    /** Field metadata for `<source>.<field>`, or null when unknown.
     *
     * @return array{label: string, type: string, sql: string, derived?: string, needs?: string}|null
     */
    public static function field(string $source, string $field): ?array
    {
        return self::FIELDS[$source . '.' . $field] ?? null;
    }

    /**
     * Resolves a set of `<source>.<field>` keys into everything the query builder must
     * arrange for them: the outer joins their expressions reference, and the derived
     * tables to LEFT JOIN. Unknown keys are ignored, so callers can pass raw column keys.
     *
     * `needs` values are the query builder's own dependency vocabulary: `titles` (mt),
     * `title_details` (mt, mtd), `general` (mg), `media_items` (mi/mei_primary), `entries` (me).
     *
     * @param iterable<string> $keys
     * @return array{needs: list<string>, derived: list<string>}
     */
    public static function resolveRequirements(iterable $keys): array
    {
        $needs = [];
        $derived = [];

        foreach ($keys as $key) {
            $meta = self::FIELDS[$key] ?? null;
            if ($meta === null) {
                continue;
            }

            if (isset($meta['needs'])) {
                $needs[$meta['needs']] = true;
            }

            if (!isset($meta['derived'])) {
                continue;
            }

            foreach (explode('+', $meta['derived']) as $derivedKey) {
                $table = self::DERIVED_TABLES[$derivedKey] ?? null;
                if ($table === null) {
                    continue;
                }
                $derived[$derivedKey] = true;
                // A derived table's ON clause correlates against an outer alias, so the
                // join it needs is requested too, because otherwise the emitted SQL
                // references `mi`/`me` that were never joined.
                if ($table['needs'] !== '') {
                    $needs[$table['needs']] = true;
                }
            }
        }

        return [
            'needs'   => array_keys($needs),
            'derived' => array_keys($derived),
        ];
    }

    /**
     * The LEFT JOIN clauses for the given derived-table keys, in declaration order so the
     * emitted SQL is deterministic regardless of the order fields were referenced.
     *
     * With `$materialized`, each join references the per-connection TEMP table that
     * {@see self::materializationStatements()} creates rather than inlining the GROUP BY,
     * the caller guarantees those tables exist for the current request (see
     * CalculatedRollupMaterializer). The alias and ON clause are identical either way,
     * so field expressions never care which form served them.
     *
     * @param list<string> $derivedKeys
     * @return list<string>
     */
    public static function derivedJoins(array $derivedKeys, bool $materialized = false): array
    {
        $joins = [];
        foreach (self::DERIVED_TABLES as $key => $table) {
            if (!in_array($key, $derivedKeys, true)) {
                continue;
            }
            $source = $materialized
                ? self::materializedTableName($key)
                : self::collapse($table['sql']);
            $joins[] = 'LEFT JOIN ' . $source . ' ' . $table['alias'] . ' ON ' . $table['on'];
        }

        return $joins;
    }

    /**
     * {@see derivedJoins()} for a query over one page of files. Each rollup groups only what
     * the page's rows reach, once for the page. A title's rollup read per row costs its whole
     * file list again for every file of it, 400 ms to 4.3 s on a 200-row page of one show.
     *
     * The rollups are materialized common table expressions, because SQLite otherwise moves a
     * rule into a joined rollup and evaluates its aggregate twice. The page's ids are one more,
     * {@see PAGE_IDS}, so a query whose page is a subquery selects it once. A filter that reads a rollup keeps
     * the library's, because it decides which files the page holds.
     *
     * @param list<string> $derivedKeys
     * @param string $pageIdsSql a SELECT of the page's file ids, in a column named `id`
     * @return array{with: list<string>, joins: list<string>}
     */
    public static function pageJoins(array $derivedKeys, string $pageIdsSql): array
    {
        $with = [];
        $joins = [];
        foreach (self::DERIVED_TABLES as $key => $table) {
            if (!in_array($key, $derivedKeys, true)) {
                continue;
            }
            $pageRows = 'FROM media_files mf' . match ($table['needs']) {
                'entries' => self::ITEM_JOIN . self::ENTRY_JOIN,
                'media_items' => self::ITEM_JOIN,
                default => '',
            } . ' WHERE mf.id IN (SELECT id FROM ' . self::PAGE_IDS . ')';
            $scopes = array_map(static function (string $conjunct) use ($pageRows): string {
                [$column, $outerColumn] = explode(' = ', $conjunct, 2);

                return $column . ' IN (SELECT ' . $outerColumn . ' ' . $pageRows . ')';
            }, explode(' AND ', $table['scope']));
            $with[] = 'calc_page_' . $key . ' AS MATERIALIZED ('
                . self::scopedDerivedSelect(['scope' => implode(' AND ', $scopes)] + $table) . ')';
            $joins[] = 'LEFT JOIN calc_page_' . $key . ' ' . $table['alias'] . ' ON ' . $table['on'];
        }
        if ($with !== []) {
            array_unshift($with, self::PAGE_IDS . ' AS MATERIALIZED (' . $pageIdsSql . ')');
        }

        return ['with' => $with, 'joins' => $joins];
    }

    /**
     * The widest identity chain `$derivedKeys` reach through: `''` when every one of them
     * correlates on `media_files` alone, `media_items` when one needs `mi`/`mei_primary`,
     * `entries` when one needs `me` as well.
     *
     * A query that joins these rollups outside the media-table builder has to emit the
     * same aliases the ON clauses name, and this says which. The key set
     * {@see \App\Web\Query\FilterSetMaterializer} reads for a calculated filter is such a query.
     *
     * @param list<string> $derivedKeys
     */
    public static function identityJoinsFor(array $derivedKeys): string
    {
        $widest = '';
        foreach ($derivedKeys as $key) {
            $needs = self::DERIVED_TABLES[$key]['needs'] ?? '';
            if ($needs === 'entries') {
                return 'entries';
            }
            if ($needs !== '') {
                $widest = 'media_items';
            }
        }

        return $widest;
    }

    /**
     * The one `media_files` index that walks `$derivedKeys` in their join-key order, or
     * null when they declare none or disagree. See DERIVED_TABLES' `scan_index`.
     *
     * @param list<string> $derivedKeys
     */
    public static function scanIndexFor(array $derivedKeys): ?string
    {
        $indexes = [];
        foreach ($derivedKeys as $key) {
            $index = self::DERIVED_TABLES[$key]['scan_index'] ?? null;
            if ($index === null) {
                return null;
            }
            $indexes[$index] = true;
        }

        return count($indexes) === 1 ? (string) array_key_first($indexes) : null;
    }

    /** The per-connection TEMP table name a materialized rollup lives in. */
    public static function materializedTableName(string $derivedKey): string
    {
        return 'calc_rollup_' . $derivedKey;
    }

    /**
     * The DDL to materialize one derived rollup into a per-connection TEMP table, or
     * null for an unknown key. Three statements, to run in order: drop any stale copy,
     * create the table from the rollup's own SELECT, and index its join key so the
     * outer query probes it per row instead of scanning (the rollups run 10K–70K rows).
     *
     * The join-key columns are read off the declared ON clause (`<alias>.<col> = …`, one
     * conjunct per column, so the declaration stays the one authority. A rollup
     * keyed on a compound signature indexes every column of it, not just the first.
     *
     * `select` is the rollup's own SELECT, which the create statement runs, for a caller that
     * learns which tables and columns the rollup reads.
     *
     * @return array{drop: string, create: string, index: string, select: string}|null
     */
    public static function materializationStatements(string $derivedKey): ?array
    {
        $table = self::DERIVED_TABLES[$derivedKey] ?? null;
        if ($table === null) {
            return null;
        }

        $name = self::materializedTableName($derivedKey);

        return [
            'drop'   => "DROP TABLE IF EXISTS temp.\"{$name}\"",
            'create' => "CREATE TEMP TABLE \"{$name}\" AS SELECT * FROM " . self::collapse($table['sql']),
            'index'  => "CREATE INDEX \"idx_{$name}\" ON \"{$name}\"(" . self::rollupKeyColumns($derivedKey) . ")",
            'select' => 'SELECT * FROM ' . self::collapse($table['sql']),
        ];
    }

    /**
     * The columns a materialized rollup is joined on, quoted and joined by commas, which its index
     * holds, or an empty text for an unknown key. They are read off the declared ON clause, one
     * conjunct per column, so the declaration stays the one authority: `cfe.edge_hash =
     * mf.edge_hash AND cfe.file_size = mf.file_size` gives `"edge_hash", "file_size"`.
     */
    public static function rollupKeyColumns(string $derivedKey): string
    {
        $table = self::DERIVED_TABLES[$derivedKey] ?? null;
        if ($table === null) {
            return '';
        }
        $keyColumns = [];
        foreach (explode(' AND ', $table['on']) as $conjunct) {
            $left = trim(explode('=', $conjunct, 2)[0]);
            $keyColumns[] = '"' . substr($left, strlen($table['alias']) + 1) . '"';
        }

        return implode(', ', $keyColumns);
    }

    /**
     * The derived-table keys a field needs, or `[]` when it is correlated. A field may
     * declare several, joined by `+` (e.g. missing_entry_count spans the defined-entry
     * and filled-entry rollups).
     *
     * @return list<string>
     */
    public static function derivedTablesFor(string $source, string $field): array
    {
        $meta = self::FIELDS[$source . '.' . $field] ?? null;
        if ($meta === null || !isset($meta['derived'])) {
            return [];
        }

        return explode('+', $meta['derived']);
    }

    /**
     * A SELECT of one title's row of a rollup over titles, for a reader of one title outside the table.
     *
     * @param 'title_runtime'|'title_files'|'title_items' $derivedKey
     * @param string $titleId the SQL of the title's ID, such as a placeholder
     */
    public static function ofTitleSql(string $derivedKey, string $titleId): string
    {
        $table = self::DERIVED_TABLES[$derivedKey];

        return self::scopedDerivedSelect(['scope' => str_replace('mi.media_title_id', $titleId, $table['scope'])] + $table);
    }

    /**
     * Constrain one derived aggregate before its GROUP BY so SQLite seeks the keys its
     * `scope` names instead of building every group.
     *
     * @param array{alias: string, sql: string, page?: string, on: string, needs: string, scope: string, scan_index?: string} $table
     */
    private static function scopedDerivedSelect(array $table): string
    {
        $declared = $table['page'] ?? $table['sql'];
        $sql = self::collapse(str_replace(self::SCOPE, $table['scope'], $declared));
        if (str_starts_with($sql, '(') && str_ends_with($sql, ')')) {
            $sql = substr($sql, 1, -1);
        }
        if (str_contains($declared, self::SCOPE)) {
            return $sql;
        }

        $groupByPosition = strrpos($sql, ' GROUP BY ');
        if ($groupByPosition === false) {
            return $sql;
        }

        $beforeGroupBy = substr($sql, 0, $groupByPosition);
        $conjunction = self::hasOuterWhere($beforeGroupBy) ? ' AND ' : ' WHERE ';

        return $beforeGroupBy
            . $conjunction . $table['scope']
            . substr($sql, $groupByPosition);
    }

    /**
     * Whether the statement `$sql` has a WHERE of its own, outside its parentheses and quotes,
     * because a subquery in its column list or its joins may have one when the statement has none.
     */
    private static function hasOuterWhere(string $sql): bool
    {
        $depth = 0;
        $quoted = false;
        $length = strlen($sql);
        for ($at = 0; $at < $length; $at++) {
            $char = $sql[$at];
            if ($char === "'") {
                $quoted = !$quoted;
            } elseif (!$quoted && $char === '(') {
                $depth++;
            } elseif (!$quoted && $char === ')') {
                $depth--;
            } elseif (!$quoted && $depth === 0 && $char === ' ' && substr($sql, $at, 7) === ' WHERE ') {
                return true;
            }
        }

        return false;
    }

    /**
     * Squash the declaration's indentation so the emitted SQL stays one readable line-ish, and
     * resolve the placeholders a declaration may carry.
     *
     * Every expression this class emits passes through here, so the substitution has one site.
     * Each replacement is built from code-defined values and holds no user value, which is the
     * same guarantee the declarations themselves give.
     */
    private static function collapse(string $sql): string
    {
        $collapsed = trim((string) preg_replace('/\s+/', ' ', $sql));
        if (!str_contains($collapsed, '{{')) {
            return $collapsed;
        }

        return strtr($collapsed, [
            ' AND ' . self::SCOPE => '',
            self::CARRIES_NO_MEDIA => self::carriesNoMediaSql(),
            self::COUNTED_FILE_CARRIES_MEDIA => self::carriesMediaSql('mf_c'),
            self::MOVIE_TITLE_KIND => "'" . MediaKind::Movie->titleKind() . "'",
            self::MUSIC_TITLE_KIND => "'" . MediaKind::Music->titleKind() . "'",
            self::EXTRA_ITEM_KIND => "'" . MediaItemKind::EXTRA . "'",
            self::MEDIA_ITEM_KIND => "'" . MediaItemKind::MEDIA . "'",
            self::HOLDS_ITS_ENTRIES => MediaItemKind::holdsItsEntriesSql('hi_c'),
            self::ITEM_HOLDS_ITS_ENTRIES => MediaItemKind::holdsItsEntriesSql('mi_c'),
            self::IN_DISC_FOLDER => self::inDiscFolderSql(),
            self::IS_FIRST_PART => self::IS_FIRST_PART_SQL,
            self::FIRST_PARTS => self::FIRST_PARTS_SQL,
            self::IDENTITY_ITEMS => SameIdentitySql::itemIds('mi_c')->sql,
            self::IDENTITY_KEY => SameIdentitySql::key('mi_c')->sql,
            self::KEYED_ITEMS => SameIdentitySql::keyedItems()->sql,
            self::HELD_KEY => SameIdentitySql::heldKey('mi_c', 'mei_c')->sql,
            self::DURATION_SHARE => SameIdentitySql::shareOfEach('mg_c.duration', 'mi_c', 'mei_c')->sql,
            self::LINES_OF_SEVERAL => 'lines_of_several AS MATERIALIZED (SELECT mi_c.id AS item_id, ' . SameIdentitySql::key('mi_c')->sql . ' AS set_key'
                . ' FROM media_items mi_c WHERE mi_c.id IN (SELECT media_item_id FROM media_entry_items WHERE position > 1))',
            self::SETS_OF_SEVERAL => '(SELECT set_key, MIN(item_id) AS first_item_id FROM lines_of_several GROUP BY set_key)',
            self::LINES_OF_ONE => 'CROSS JOIN media_entry_items mep_c ON mep_c.media_entry_id = ec_c.entry_id AND mep_c.position = 1'
                . ' WHERE mep_c.media_item_id NOT IN (SELECT item_id FROM lines_of_several)',
            self::ITEM_HAS_A_FILE => 'EXISTS (SELECT 1 FROM media_files mf_c WHERE mf_c.media_item_id = mei_c.media_item_id AND mf_c.deleted_at IS NULL)',
            self::COMPANION_ITEM_KIND => "'" . MediaItemKind::COMPANION . "'",
            self::FIRST_LINK_IN_VOLUME => '(mei_c.position = 1 OR NOT EXISTS (SELECT 1 FROM media_entry_items meb_c JOIN media_entries mbe_c ON mbe_c.id = meb_c.media_entry_id'
                . ' WHERE meb_c.media_item_id = mei_c.media_item_id AND meb_c.position < mei_c.position AND mbe_c.media_volume_id = me_c.media_volume_id))',
            self::MAX_HEIGHT_TRACK_IS_VIDEO => MainVideoStream::sqlCondition('_cvm'),
            self::COUNTED_TRACK_IS_VIDEO => MainVideoStream::sqlCondition('mv_c'),
        ]);
    }

    /**
     * Whether a folder below the title path is a disc folder, as {@see FilmFileRoleParser} reads
     * it. The cut keeps the slash before the first folder, so each name is matched whole.
     */
    private static function inDiscFolderSql(): string
    {
        $tests = array_map(
            static fn(string $folder): string => "instr(lower(substr(mf.file_path, length(mt.title_path) + 1)), '/" . $folder . "/') > 0",
            FilmFileRoleParser::DISC_FOLDERS,
        );

        return '(' . implode(' OR ', $tests) . ')';
    }

    /**
     * The test for a file that accompanies media rather than carrying it.
     *
     * An absent or empty extension counts as carrying media, which is
     * {@see \App\Library\Identity\MediaItemIdentityResolver}'s own reading of an
     * unknown file, so this and identity agree on what a companion is.
     */
    private static function carriesNoMediaSql(): string
    {
        return "mf.file_extension IS NOT NULL AND mf.file_extension <> ''"
            . ' AND lower(mf.file_extension) NOT IN (' . self::primaryMediaExtensionList() . ')';
    }

    /**
     * The test for a file under `$alias` that carries media, the opposite of
     * {@see carriesNoMediaSql()}. An absent or empty extension carries media here too.
     */
    public static function carriesMediaSql(string $alias): string
    {
        return "({$alias}.file_extension IS NULL OR {$alias}.file_extension = ''"
            . " OR lower({$alias}.file_extension) IN (" . self::primaryMediaExtensionList() . '))';
    }

    /** {@see FileTypeService::primaryMediaExtensions()} as a quoted SQL list of literals. */
    private static function primaryMediaExtensionList(): string
    {
        return "'" . implode("', '", FileTypeService::primaryMediaExtensions()) . "'";
    }
}
