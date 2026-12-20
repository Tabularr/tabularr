<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Library\Statistics\LibraryAddedDates;
use App\MediaManager\MediaManagerUnlistedFileReason;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Web\Presenters\MediaTrackLabels;

/**
 * Reads what the detail panel's title panel shows: the title's facts and the totals and
 * format counts across its live files.
 *
 * The panel loads this on its first hover rather than with the detail panel, so a row click
 * never pays for it. On the 1,417-file title of the library copy the six reads take 10 ms in
 * Python's SQLite on 2026-10-03.
 */
class TitleDetailsRepository
{
    private const string CATEGORY = self::class;

    /** The live files of one title, the scope every total and count below reads. */
    private const string LIVE_FILES = 'FROM media_items mi
        INNER JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<TitleDetailsSummary> */
    public function fetchSummary(int $titleId): Result
    {
        if ($titleId < 1) {
            return Result::invalidArgumentFailure('title_id must be > 0.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $bind = [':title_id' => [$titleId, SQLITE3_INTEGER]];

        /* sql-identifier: the winning subquery uses a static title correlation, and the added date is a LibraryAddedDates constant */
        $titleResult = $this->runner->fetchOne(
            "SELECT mt.id, mt.kind, " . ShownTitleIdentity::titleYearSql() . " AS release_year, mt.created_at,
                    " . LibraryAddedDates::TITLE_SQL . " AS added_at,
                    mtd.status, " . ShownTitleIdentity::titleDateSql() . " AS release_date, mtd.original_language, mtd.certification,
                    mtd.duration AS runtime,
                    NULLIF(mtd.original_title, mt.title) AS original_title, mtd.countries_json, mtd.collection, mtd.tagline,
                    COALESCE(NULLIF(mtd.studio, ''), mmt.studio, '') AS studio
               FROM media_titles mt
               LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
               LEFT JOIN mediamanager_titles mmt ON mmt.id = " . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . "
              WHERE mt.id = :title_id",
            $bind,
            'fetchSummary.title',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($titleResult->isFailure()) {
            return $titleResult;
        }
        $title = $titleResult->getValue();
        if ($title === null) {
            return Result::fileNotFoundFailure('No media title with id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // The running time is the number of the table's Title Total Duration, so two copies count once.
        /* sql-identifier: ofTitleSql() is literal SQL over a placeholder */
        $totalsResult = $this->runner->fetchOne(
            'SELECT COUNT(*) AS file_count,
                    COALESCE(SUM(mf.file_size), 0) AS total_size,
                    COALESCE((SELECT total_duration FROM (' . CalculatedFieldCatalog::ofTitleSql('title_runtime', ':title_id') . ')), 0) AS total_duration
             ' . self::LIVE_FILES . '
              WHERE mi.media_title_id = :title_id',
            $bind,
            'fetchSummary.totals',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($totalsResult->isFailure()) {
            return $totalsResult;
        }

        // A season or disc counts once one of its entries has a live file, the rule the
        // header's own counts use.
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $groupsResult = $this->runner->fetchOne(
            'SELECT COUNT(DISTINCT me.media_volume_id) AS group_count, COUNT(DISTINCT me.id) AS member_count
               FROM media_entries me
              WHERE me.media_title_id = :title_id
                AND EXISTS (
                    SELECT 1 FROM media_entry_items mei
                    JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                    INNER JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                    WHERE mei.media_entry_id = me.id
                )',
            $bind,
            'fetchSummary.groups',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($groupsResult->isFailure()) {
            return $groupsResult;
        }

        $musicLabel = '';
        if (MediaKind::fromTitleKind(RowCast::string($title['kind'] ?? null)) === MediaKind::Music) {
            $labelResult = $this->runner->fetchOne(
                "SELECT mm.label AS music_label, COUNT(*) AS files
                 " . self::LIVE_FILES . "
                   INNER JOIN mediainfo_music_tags mm ON mm.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id AND mm.label IS NOT NULL AND mm.label <> ''
                  GROUP BY mm.label
                  ORDER BY files DESC, mm.label",
                $bind,
                'fetchSummary.musicLabel',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($labelResult->isFailure()) {
                return $labelResult;
            }
            $musicLabel = RowCast::string($labelResult->getValue()['music_label'] ?? null);
        }

        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $heldResult = $this->runner->fetchOne(
            "SELECT h.title_path AS held_at, COALESCE(c.name, '') AS held_by
               FROM mediamanager_title_absences p
               INNER JOIN media_titles h ON h.id = p.held_by_media_title_id
               LEFT JOIN mediamanager_titles s ON s.media_title_id = h.id AND " . ConnectionInUseSql::predicate('s.connection_id') . "
               LEFT JOIN connections c ON c.id = s.connection_id
              WHERE p.media_title_id = :title_id
              ORDER BY s.connection_id",
            $bind,
            'fetchSummary.heldAt',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($heldResult->isFailure()) {
            return $heldResult;
        }

        $unlisted = $this->unlistedFiles($titleId);
        if ($unlisted->isFailure()) {
            return $unlisted;
        }
        // A title still owed a read may yet have its files listed, and one no longer owed will not.
        $owed = $unlisted->getValue() === [] ? Result::successWithInt(0) : $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_titles t
                              INNER JOIN scan_owed_work_items o ON o.reason = \'media-manager-read\' AND o.subject_path = t.title_path
                             WHERE t.id = :title_id)',
            $bind,
            'fetchSummary.owedRead',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($owed->isFailure()) {
            return $owed;
        }

        $breakdowns = [];
        foreach ($this->breakdownQueries() as $name => [$sql, $labeler]) {
            /* sql-identifier: each SQL is a literal in breakdownQueries() with LIVE_FILES spliced in */
            $rowsResult = $this->runner->fetchAll($sql, $bind, 'fetchSummary.' . $name, LogCategory::forClass(self::CATEGORY));
            if ($rowsResult->isFailure()) {
                return $rowsResult;
            }
            $breakdowns[$name] = self::tally($rowsResult->getValue(), $labeler);
        }

        return Result::successWithObject(
            TitleDetailsSummary::fromRow(
                [...$title, ...($totalsResult->getValue() ?? []), ...($groupsResult->getValue() ?? []), ...($heldResult->getValue() ?? []), 'music_label' => $musicLabel],
                $breakdowns,
                $unlisted->getValue(),
                $owed->getValue() === 1,
            ),
            'Title details loaded for id=' . $titleId . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The live media files each media manager holding the title by an id lists no row for, by
     * media manager name and then by {@see MediaManagerUnlistedFileReason}, '' for none.
     *
     * @return Result<array<string, array<string, int>>>
     */
    private function unlistedFiles(int $titleId): Result
    {
        $extensions = FileTypeService::primaryMediaExtensions();
        if ($extensions === []) {
            return Result::successWithArray([]);
        }
        $types = SqlFragment::placeholders($extensions, new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $reason = MediaManagerUnlistedFileReason::sql();
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            "SELECT c.name AS manager, " . $reason->sql . " AS reason, COUNT(*) AS files
               FROM mediamanager_titles s
               INNER JOIN connections c ON c.id = s.connection_id
               INNER JOIN media_items mi ON mi.media_title_id = s.media_title_id
               INNER JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE s.media_title_id = :title_id AND COALESCE(s.remote_id, '') <> '' AND " . ConnectionInUseSql::predicate('s.connection_id') . "
                AND lower(mf.file_extension) IN (" . $types->sql . ")
                AND NOT EXISTS (SELECT 1 FROM mediamanager_files f WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id AND " . ConnectionInUseSql::predicate('f.connection_id') . ")
              GROUP BY c.name, reason
              ORDER BY c.name, reason",
            [':title_id' => [$titleId, SQLITE3_INTEGER], ...$types->bindings, ...$reason->bindings],
            'fetchSummary.unlisted',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $unlisted = [];
        foreach ($rows->getValue() as $row) {
            $unlisted[RowCast::string($row['manager'] ?? null)][RowCast::string($row['reason'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($unlisted);
    }

    /**
     * One grouped read per breakdown, and how a row becomes its label.
     *
     * Each groups by the raw columns its label is made from and counts distinct files, so the
     * row count is the number of distinct formats in one title rather than its track count.
     *
     * @return array<string, array{0: string, 1: callable(array<string, mixed>): string}>
     */
    private function breakdownQueries(): array
    {
        $files = self::LIVE_FILES;

        return [
            'videoFormats' => [
                "SELECT v.format, v.width, v.height, v.frame_rate, COUNT(DISTINCT mf.id) AS files
                 {$files}
                   INNER JOIN mediainfo_video_tracks v ON v.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id
                  GROUP BY v.format, v.width, v.height, v.frame_rate",
                static fn(array $row): string => MediaTrackLabels::video(
                    RowCast::nullableString($row['format'] ?? null),
                    RowCast::nullableInt($row['width'] ?? null),
                    RowCast::nullableInt($row['height'] ?? null),
                    RowCast::nullableFloat($row['frame_rate'] ?? null),
                ),
            ],
            'audioFormats' => [
                "SELECT a.format, a.format_profile, a.codec_id, a.format_additional_features,
                        a.format_commercial_if_any, COUNT(DISTINCT mf.id) AS files
                 {$files}
                   INNER JOIN mediainfo_audio_tracks a ON a.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id
                  GROUP BY a.format, a.format_profile, a.codec_id, a.format_additional_features, a.format_commercial_if_any",
                static fn(array $row): string => MediaTrackLabels::audio(
                    RowCast::nullableString($row['format'] ?? null),
                    RowCast::nullableString($row['format_profile'] ?? null),
                    RowCast::nullableString($row['codec_id'] ?? null),
                    RowCast::nullableString($row['format_additional_features'] ?? null),
                    RowCast::nullableString($row['format_commercial_if_any'] ?? null),
                ),
            ],
            'subtitleFormats' => [
                "SELECT s.format, s.codec_id, COUNT(DISTINCT mf.id) AS files
                 {$files}
                   INNER JOIN mediainfo_text_tracks s ON s.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id
                  GROUP BY s.format, s.codec_id",
                static fn(array $row): string => MediaTrackLabels::subtitle(
                    RowCast::nullableString($row['format'] ?? null),
                    RowCast::nullableString($row['codec_id'] ?? null),
                ),
            ],
            'audioLanguages' => [
                "SELECT a.language_normalized AS language, COUNT(DISTINCT mf.id) AS files
                 {$files}
                   INNER JOIN mediainfo_audio_tracks a ON a.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id
                  GROUP BY a.language_normalized",
                static fn(array $row): string => RowCast::string($row['language'] ?? null),
            ],
            'subtitleLanguages' => [
                "SELECT s.language_normalized AS language, COUNT(DISTINCT mf.id) AS files
                 {$files}
                   INNER JOIN mediainfo_text_tracks s ON s.media_file_id = mf.id
                  WHERE mi.media_title_id = :title_id
                  GROUP BY s.language_normalized",
                static fn(array $row): string => RowCast::string($row['language'] ?? null),
            ],
        ];
    }

    /**
     * Sums the file counts of rows that share a label, largest first, then by label.
     *
     * Two raw rows can share a label, such as two E-AC-3 variants that are both `EAC3`, so a
     * file carrying both counts twice. That is rare, and the share the panel shows is capped.
     *
     * @param list<array<string, mixed>> $rows
     * @param callable(array<string, mixed>): string $labeler
     * @return array<string, int>
     */
    private static function tally(array $rows, callable $labeler): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $label = $labeler($row);
            if ($label === '') {
                continue;
            }
            $counts[$label] = ($counts[$label] ?? 0) + RowCast::int($row['files'] ?? null);
        }
        uksort($counts, static fn(string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        $tally = [];
        foreach ($counts as $label => $count) {
            $tally[(string) $label] = $count;
        }

        return $tally;
    }
}
