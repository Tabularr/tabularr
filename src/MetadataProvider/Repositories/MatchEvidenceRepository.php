<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Library\Merge\MetadataSourceCounts;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Support\UsualEpisodeLength;

/**
 * Reads what a title's files say for the matcher: the episodes per season, the runtime and the
 * audio languages. Only files that are not deleted count, because the matcher works from files.
 */
class MatchEvidenceRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The evidence of each given title, keyed by title id. A title with no file answers empty
     * evidence.
     *
     * @param array<int, MediaKind> $kinds The kind of each title, keyed by title id.
     * @return Result<array<int, MatchEvidence>>
     */
    public function evidence(array $kinds): Result
    {
        $titleIds = array_keys($kinds);
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $seasons = $this->seasons($titleIds);
        if ($seasons->isFailure()) {
            return $seasons;
        }
        $runtimes = $this->runtimes($titleIds);
        if ($runtimes->isFailure()) {
            return $runtimes;
        }
        $languages = $this->audioLanguages($titleIds);
        if ($languages->isFailure()) {
            return $languages;
        }

        $out = [];
        foreach ($kinds as $id => $kind) {
            $out[$id] = new MatchEvidence(
                $kind === MediaKind::Series ? ($seasons->getValue()[$id] ?? []) : [],
                self::runtimeOf($kind, $runtimes->getValue()[$id] ?? []),
                $languages->getValue()[$id] ?? [],
            );
        }

        return Result::successWithArray($out, 'Match evidence read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many of each title's details each source gave in its last merge, the most first, keyed
     * by title id, which the comparisons with a provider's record name in the heading of what
     * Tabularr knows. A title merged before the sources were counted answers none.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<string, int>>>
     */
    public function metadataSources(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No titles to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT media_title_id, metadata_sources_json FROM media_title_details WHERE ' . $in->sql . ' AND metadata_sources_json IS NOT NULL',
            $in->bindings,
            'metadata sources of titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)] = MetadataSourceCounts::decode($row['metadata_sources_json'] ?? null);
        }

        return Result::successWithArray($out, 'Metadata sources read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A movie's longest video file, its main feature, or the usual length of a series' episode files.
     *
     * @param list<float> $durations
     */
    private static function runtimeOf(MediaKind $kind, array $durations): ?float
    {
        if ($durations === []) {
            return null;
        }
        if ($kind === MediaKind::Movie) {
            return max($durations);
        }

        return UsualEpisodeLength::of($durations);
    }

    /**
     * The episodes with a file per season, specials left out, by title.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<int, int>>>
     */
    private function seasons(array $titleIds): Result
    {
        $in = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            'SELECT me.media_title_id AS title_id, mv.number AS season, COUNT(*) AS episodes
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE ' . $in->sql . ' AND mv.number > 0
                AND EXISTS (SELECT 1 FROM media_entry_items mei
                              JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                              JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                             WHERE mei.media_entry_id = me.id)
              GROUP BY me.media_title_id, mv.number',
            $in->bindings,
            'match evidence seasons on disk',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['title_id'] ?? null)][RowCast::int($row['season'] ?? null)] = RowCast::int($row['episodes'] ?? null);
        }

        return Result::successWithArray($out, 'Seasons read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The durations of each title's video files that are not deleted, in seconds, by title: a film's
     * video files, and the files that hold an episode. A file nothing identified yet has a line of
     * the same kind that links no episode, so it is left out, because it may be a loose trailer.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<float>>>
     */
    private function runtimes(array $titleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('mi.media_title_id', $titleIds, $allocator);
        $kind = SqlFragment::inList('mi.kind', [MediaItemKind::MEDIA], $allocator);
        $film = SqlFragment::inList('mt.kind', [MediaKind::Movie->titleKind()], $allocator);
        $rows = $this->runner->fetchAll(
            'SELECT mi.media_title_id AS title_id, g.duration
               FROM media_items mi
               JOIN media_titles mt ON mt.id = mi.media_title_id
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
              WHERE ' . $in->sql . ' AND ' . $kind->sql . '
                AND (' . $film->sql . ' OR EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id))
                AND g.video_count > 0 AND g.duration > 0',
            [...$in->bindings, ...$kind->bindings, ...$film->bindings],
            'match evidence file durations',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['title_id'] ?? null)][] = RowCast::float($row['duration'] ?? null);
        }

        return Result::successWithArray($out, 'Durations read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The languages of each title's audio tracks, most used first, as lowercase codes, by title.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<string>>>
     */
    private function audioLanguages(array $titleIds): Result
    {
        $in = SqlBoundList::in('mi.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT mi.media_title_id AS title_id, lower(a.language_normalized) AS language, COUNT(*) AS tracks
               FROM media_items mi
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN mediainfo_audio_tracks a ON a.media_file_id = mf.id
              WHERE ' . $in->sql . ' AND a.language_normalized IS NOT NULL AND a.language_normalized <> \'\'
              GROUP BY mi.media_title_id, lower(a.language_normalized)
              ORDER BY mi.media_title_id, tracks DESC, language',
            $in->bindings,
            'match evidence audio languages',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['title_id'] ?? null)][] = RowCast::string($row['language'] ?? null);
        }

        return Result::successWithArray($out, 'Audio languages read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
