<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Libraries\LibraryPathAffinitySql;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;

/**
 * Collects the identity rows a user-confirmed purge reaches, and deletes the ones no file
 * references any more.
 *
 * Identity is durable. See `docs/MEDIA_IDENTITY.md`. Each `deleteOrphaned*()` method is a
 * ref-counted `NOT EXISTS` delete, and only {@see \App\Library\Cleanup\LibraryDataPurger}
 * may call one, which `IdentityDeleteMustUsePurgerRule` enforces. {@see MediaIdentityRepository}
 * creates and links the chain.
 */
class MediaIdentityPurgeRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, private readonly LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * Collects every media_title whose own directory sits under $path.
     *
     * It is the identity half of {@see MediaFileRemovalRepository::collectFileIdsUnderPath()}, scoped
     * the same way, as a plain subtree range over `title_path`, so a purge of a parent path
     * reaches the titles beneath it as it reaches the files beneath it.
     *
     * Without it a purge can reach identity only through the files it is deleting, which makes it
     * non-idempotent in the one state that matters: a scope whose files are gone and whose titles
     * are not, which is what an under-deleting purge leaves behind. Re-running the purge then
     * collected zero file ids, returned all-zero counts and cleaned nothing, so there was no way
     * to finish the job from the UI.
     *
     * @param list<string> $keptPaths Configured paths inside $path, from
     *        {@see MediaFileRemovalRepository::configuredPathsInside()}. A title under one of
     *        them is left out, because it is another library path's title.
     * @return Result<list<int>>
     */
    public function collectTitleIdsUnderPath(string $path, array $keptPaths = []): Result
    {
        $scopes = $this->titlesUnderPathScopes($path, $keptPaths, 'collectTitleIdsUnderPath');
        if ($scopes->isFailure()) {
            return $scopes;
        }

        $titleIds = [];
        foreach ($scopes->getValue() as $scope) {
            /* sql-identifier: the index hint is a class constant and the scope is PathScopeCondition fragments */
            $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT id FROM media_titles' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT . ' WHERE ' . $scope->sql,
                $scope->bindings,
                'collectTitleIdsUnderPath',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return $fetchResult;
            }
            foreach ($fetchResult->getValue() as $id) {
                $titleIds[] = $id;
            }
        }

        return Result::successWithArray(array_values(array_unique($titleIds)));
    }

    /**
     * Adds every media_title whose own directory sits under $path to the purge's titles, as
     * {@see collectTitleIdsUnderPath()} reads them, without a row reaching PHP.
     *
     * @param list<string> $keptPaths Configured paths inside $path, whose titles are left out.
     * @return Result<int> the titles added
     */
    public function stageTitlesUnderPath(string $path, array $keptPaths = []): Result
    {
        $scopes = $this->titlesUnderPathScopes($path, $keptPaths, 'stageTitlesUnderPath');
        if ($scopes->isFailure()) {
            return $scopes;
        }

        $added = 0;
        foreach ($scopes->getValue() as $scope) {
            /* sql-identifier: the TEMP table and the index hint are class constants and the scope is PathScopeCondition fragments */
            $staged = $this->sqliteStatementRunner->execute(
                'INSERT OR IGNORE INTO temp.' . PurgeWorkTables::TITLES . ' (id) SELECT id FROM media_titles'
                . PathScopeCondition::TITLE_SCOPE_INDEX_HINT . ' WHERE ' . $scope->sql,
                $scope->bindings,
                'stageTitlesUnderPath',
                LogCategory::forClass(self::class),
            );
            if ($staged->isFailure()) {
                return $staged;
            }
            $added += $staged->getValue();
        }

        return Result::successWithInt($added);
    }

    /**
     * The conditions on `media_titles` that name every title under `$path` and none under a
     * kept path, one per chunk of the path scope, refused for an empty path.
     *
     * @param list<string> $keptPaths
     * @return Result<list<SqlFragment>>
     */
    private function titlesUnderPathScopes(string $path, array $keptPaths, string $context): Result
    {
        $refusal = Result::invalidArgumentFailure($context . ' requires a non-empty path.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        if (PathNormalizer::isBlank($path)) {
            return $refusal;
        }

        $chunks = PathScopeCondition::chunks([PathNormalizer::toUnix($path)], [], PathScopeColumn::TitlePath);
        if ($chunks === []) {
            return $refusal;
        }

        // The kept paths take a prefix of their own, because a chunk's allocator starts at `:v1`.
        $keptSql = '';
        $keptBindings = [];
        $keptAllocator = new SqlPlaceholderAllocator('kept');
        foreach ($keptPaths as $keptPath) {
            $kept = PathScopeCondition::directoryFragment($keptPath, $keptAllocator, PathScopeColumn::TitlePath);
            if ($kept !== null) {
                $keptSql .= ' AND NOT ' . $kept->sql;
                $keptBindings += $kept->bindings;
            }
        }

        return Result::successWithArray(array_map(
            static fn(SqlFragment $scope): SqlFragment => new SqlFragment('(' . $scope->sql . ')' . $keptSql, $scope->bindings + $keptBindings),
            array_values($chunks),
        ), '', LogLevel::Debug);
    }

    /**
     * Collects every media_title whose directory resolves to $libraryId.
     *
     * It is the identity half of {@see MediaFileRemovalRepository::collectFileIdsForLibrary()}, resolved
     * by the same longest-match rule in {@see LibraryPathAffinitySql} rather than by a prefix
     * test. That distinction is load-bearing, because configured paths nest: `/Series` can be a
     * configured path of one library while `/Series/ANIME-DUB` is a configured path of another,
     * so a plain prefix would have a purge of the parent library sweep the child library's
     * titles. Longest-match gives each title to exactly one library, the one its files answer
     * to.
     *
     * @return Result<list<int>>
     */
    public function collectTitleIdsForLibrary(int $libraryId): Result
    {
        if ($libraryId <= 0) {
            return $this->noLibrary('collectTitleIdsForLibrary');
        }

        $resolvedLibraryId = LibraryPathAffinitySql::resolvedLibraryIdSubquery('mt.title_path');
        /* sql-identifier: the subquery is built by LibraryPathAffinitySql from the literal column above */
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT id FROM media_titles mt WHERE {$resolvedLibraryId} = :library_id",
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'collectTitleIdsForLibrary',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Adds every media_title whose directory resolves to $libraryId to the purge's titles, as
     * {@see collectTitleIdsForLibrary()} reads them, without a row reaching PHP.
     *
     * It reads only the titles under the paths the library's paths lie in and between the active
     * paths, through {@see LibraryPathAffinitySql::libraryRowIdsSql()}, rather than resolving
     * every title of the database.
     *
     * @return Result<int> the titles added
     */
    public function stageTitlesForLibrary(int $libraryId): Result
    {
        if ($libraryId <= 0) {
            return $this->noLibrary('stageTitlesForLibrary');
        }

        $libraryTitles = LibraryPathAffinitySql::libraryRowIdsSql('media_titles', 'title_path', 'idx_media_titles_title_path');
        /* sql-identifier: the TEMP table is a class constant and the read is built by LibraryPathAffinitySql from literal names */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO temp.' . PurgeWorkTables::TITLES . ' (id) ' . $libraryTitles,
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'stageTitlesForLibrary',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<never> */
    private function noLibrary(string $context): Result
    {
        return Result::invalidArgumentFailure($context . ' requires a library ID > 0.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The SQL that names a title whose every file left for somewhere else.
     *
     * Three conditions, and all three are needed. The title owns at least one file row, so a
     * title that never held a file, such as one a media server minted, is not a candidate. None
     * of those rows is live. And every one of them was soft-deleted as moved or renamed, which
     * is the scan saying it matched that file at another path, so the content is still in the
     * library under whichever title now owns that path.
     *
     * The third condition is what separates this from an empty title in general. A file marked
     * missing, trashed or library_deleted is gone rather than relocated, and a title holding
     * those is a title whose media a user may still be looking for. A tombstone is history, not
     * consent to purge, which is the rule {@see MediaFileRemovalRepository::collectOrphanedFileIds()}
     * states for its own set.
     *
     * A pure rename in place cannot produce a candidate, because the renamed file's new row is
     * live under the same title. So the set is exactly the titles a move emptied, as when
     * Sonarr tidies ten loose episodes into one folder and leaves ten titles holding nothing.
     */
    /**
     * The tables whose rows a purged entry takes with it, by `media_entry_id`.
     * `MediaIdentityPurgeListsTest` holds every table that points at an entry to this list.
     *
     * @var list<string>
     */
    public const array ENTRY_ROWS = ['media_entry_people', 'mediamanager_entries', 'mediaserver_entries', 'metadataprovider_entry_matches'];

    /**
     * The tables whose rows a purged volume takes with it, by `media_volume_id`.
     *
     * @var list<string>
     */
    public const array VOLUME_ROWS = ['mediamanager_volumes', 'mediaserver_volumes'];

    /**
     * The tables whose rows a purged title takes with it, by `media_title_id`, children first.
     *
     * @var list<string>
     */
    public const array TITLE_ROWS = ['tag_definition_titles', 'media_title_tags', 'title_tag_removals', 'tag_mapping_titles', 'tag_connection_items', 'runtime.title_tag_changes', 'media_title_people', 'media_title_names', 'mediamanager_titles', 'mediamanager_released_titles', 'mediamanager_title_absences', 'media_title_folder_choices', 'media_title_metadata_choices', 'media_title_id_conflicts', 'mediaserver_titles', 'metadataprovider_entries', 'metadataprovider_volumes', 'metadataprovider_episode_orders', 'metadataprovider_title_keywords', 'metadataprovider_title_companies', 'metadataprovider_title_ratings', 'metadataprovider_title_lists', 'metadataprovider_titles', 'metadataprovider_title_choices', 'nfo_entries', 'nfo_volumes', 'nfo_titles', 'nfo_files', 'media_title_split_choices', 'media_title_events', 'media_title_extras'];

    /**
     * The owed work a purged title takes with it from the owed work ledger: the merge it is owed and
     * the folders its media managers owe it, whose subject is the title, as the condition before
     * the list of titles.
     */
    public const string TITLE_OWED_WORK = "reason IN ('title-merge', 'media-manager-path') AND subject_id";

    /**
     * Deletes the extras among `:ids` that no line names any more. `idx_media_items_title_extra`
     * finds a line of each, so the delete reads no other line of `media_items`.
     */
    public const string DELETE_EXTRAS_WITHOUT_LINES_SQL = 'DELETE FROM media_title_extras WHERE id IN (SELECT value FROM json_each(:ids))
               AND NOT EXISTS (SELECT 1 FROM media_items mi WHERE mi.media_title_extra_id = media_title_extras.id)';

    private const string EMPTIED_BY_MOVES_SQL = "FROM media_titles mt
             WHERE mt.merged_into_id IS NULL
               AND EXISTS (SELECT 1 FROM media_files mf
                             JOIN media_items mi ON mi.id = mf.media_item_id
                            WHERE mi.media_title_id = mt.id)
               AND NOT EXISTS (SELECT 1 FROM media_files mf
                                 JOIN media_items mi ON mi.id = mf.media_item_id
                                WHERE mi.media_title_id = mt.id AND mf.deleted_at IS NULL)
               AND NOT EXISTS (SELECT 1 FROM media_files mf
                                 JOIN media_items mi ON mi.id = mf.media_item_id
                                WHERE mi.media_title_id = mt.id
                                  AND (mf.deleted_reason IS NULL
                                       OR mf.deleted_reason NOT IN (:moved, :renamed)))";

    /** The two reasons {@see EMPTIED_BY_MOVES_SQL} accepts, bound rather than written into it. */
    private const array EMPTIED_BY_MOVES_BINDINGS = [
        ':moved'   => [DeleteReason::MOVED, SQLITE3_TEXT],
        ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT],
    ];

    /**
     * How many titles the library holds, which is the total a removal's share is measured
     * against.
     *
     * @return Result<int>
     */
    public function countTitles(): Result
    {
        $countResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS c FROM media_titles',
            [],
            'countTitles',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($countResult->getValue()['c'] ?? 0));
    }

    /**
     * Every title a move left holding nothing, for the user-confirmed action that removes them.
     *
     * Nothing calls this from a scan. Identity is durable and only an explicit, confirmed purge
     * removes it, so this collects and the caller decides. See docs/MEDIA_IDENTITY.md.
     *
     * @return Result<list<int>>
     */
    public function collectTitleIdsEmptiedByMoves(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT /* bulk-read-allow: one int per title emptied by moves, at most one per title */ mt.id ' . self::EMPTIED_BY_MOVES_SQL,
            self::EMPTIED_BY_MOVES_BINDINGS,
            'collectTitleIdsEmptiedByMoves',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Every title with a folder that holds no file row at all, live or removed, for the
     * user-confirmed action that removes empty titles.
     *
     * A scan leaves such a title when it places the title's every file in another title, as a
     * side file of a film kept loose joins the film's title, or when a title folder exception
     * moves the files to the folder's new titles. The title with an empty `title_path` is left
     * out, because Purge Orphaned Files removes it. Nothing calls this from a scan. See
     * docs/MEDIA_IDENTITY.md.
     *
     * @return Result<list<int>>
     */
    public function collectTitleIdsWithoutFileRows(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT /* bulk-read-allow: one int per title that holds no file row, at most one per title */ mt.id FROM media_titles mt
              WHERE mt.title_path <> '' AND mt.merged_into_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM media_items mi
                                  JOIN media_files mf ON mf.media_item_id = mi.id
                                 WHERE mi.media_title_id = mt.id)",
            [],
            'collectTitleIdsWithoutFileRows',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * The titles among these that have a folder and hold no file row at all, which a scan counts among
     * the titles its files left, for its closing sentence.
     *
     * It is {@see collectTitleIdsWithoutFileRows()} narrowed to the titles a run touched, because
     * a standing count of the library would be said by every scan, and what is worth saying is
     * what this run did. Remove Empty Titles takes the same titles.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function collectTitleIdsWithoutFileRowsAmong(array $titleIds): Result
    {
        $bare = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: a run of named placeholders */
            $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT mt.id FROM media_titles mt
                  WHERE mt.id IN (' . $in->sql . ")
                    AND mt.title_path <> '' AND mt.merged_into_id IS NULL
                    AND NOT EXISTS (SELECT 1 FROM media_items mi
                                      JOIN media_files mf ON mf.media_item_id = mi.id
                                     WHERE mi.media_title_id = mt.id)",
                $in->bindings,
                'collectTitleIdsWithoutFileRowsAmong',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return $fetchResult;
            }
            foreach ($fetchResult->getValue() as $titleId) {
                $bare[] = RowCast::int($titleId);
            }
        }

        return Result::successWithArray($bare);
    }

    /**
     * Every album that holds a live file and never held audio or video, with the files it holds
     * now, in folder order.
     *
     * A music library makes no album of a file that is neither, so such an album was made before
     * that rule, by a cover or an `artist.nfo`. An album with a missing or removed track held
     * music once and is not listed. Nothing calls this from a scan, because identity is durable
     * and only a confirmed purge removes it. See docs/MEDIA_IDENTITY.md.
     *
     * @param list<string> $mediaExtensions The extensions of audio and video, lowercase and without the dot.
     * @param list<int> $titleIds Narrows the list to these albums, or an empty list for every album.
     * @return Result<list<array{id: int, title: string, artist: string, title_path: string, files: list<string>}>>
     */
    public function listAlbumsWithoutMedia(array $mediaExtensions, array $titleIds = []): Result
    {
        $mediaExtensions = array_values(array_unique($mediaExtensions));
        if ($mediaExtensions === []) {
            // With no extension of audio or video every album would read as one without.
            return Result::invalidArgumentFailure('listAlbumsWithoutMedia needs the extensions of audio and video.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $allocator = new SqlPlaceholderAllocator();
        $extensions = SqlFragment::placeholders($mediaExtensions, $allocator, SQLITE3_TEXT);
        $kind = $allocator->next();
        $bindings = [$kind => [MediaKind::Music->titleKind(), SQLITE3_TEXT], ...$extensions->bindings];
        $narrow = '';
        if ($titleIds !== []) {
            $ids = SqlBoundValues::of(array_values(array_unique($titleIds)), $allocator, SQLITE3_INTEGER);
            $bindings += $ids->bindings;
            $narrow = ' AND mt.id IN (' . $ids->sql . ')';
        }

        /* sql-identifier: named placeholders and constant SQL */
        $titles = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one row per album that never held audio or video */ mt.id, COALESCE(mt.title, \'\') AS title, COALESCE(mt.artist, \'\') AS artist, mt.title_path
             FROM media_titles mt
             WHERE mt.kind = ' . $kind . $narrow . '
               AND EXISTS (SELECT 1 FROM media_items mi
                   JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                   WHERE mi.media_title_id = mt.id)
               AND NOT EXISTS (SELECT 1 FROM media_items mi
                   JOIN media_files mf ON mf.media_item_id = mi.id
                   WHERE mi.media_title_id = mt.id AND LOWER(mf.file_extension) IN (' . $extensions->sql . '))
             ORDER BY mt.title_path, mt.id',
            $bindings,
            'listAlbumsWithoutMedia',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }

        $rows = $titles->getValue();
        if ($rows === []) {
            return Result::successWithArray([], 'No album without audio or video.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $held = SqlBoundValues::of(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders */
        $files = $this->sqliteStatementRunner->fetchAll(
            'SELECT mi.media_title_id AS title_id, mf.filename FROM media_files mf
             JOIN media_items mi ON mi.id = mf.media_item_id
             WHERE mi.media_title_id IN (' . $held->sql . ') AND mf.deleted_at IS NULL
             ORDER BY mf.file_path, mf.id',
            $held->bindings,
            'listAlbumsWithoutMedia.files',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        $filesByTitle = [];
        foreach ($files->getValue() as $row) {
            $filesByTitle[RowCast::int($row['title_id'] ?? null)][] = RowCast::string($row['filename'] ?? null);
        }
        $albums = [];
        foreach ($rows as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $albums[] = [
                'id'         => $id,
                'title'      => RowCast::string($row['title'] ?? null),
                'artist'     => RowCast::string($row['artist'] ?? null),
                'title_path' => RowCast::string($row['title_path'] ?? null),
                'files'      => $filesByTitle[$id] ?? [],
            ];
        }

        return Result::successWithArray($albums, 'Albums without audio or video listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a person made on a title, each as the key {@see findTitlesHoldingAPersonsWork()}
     * answers and the test that finds it. They are what a merge of two titles carries. A tag counts
     * when a person turned it on, or Tabularr on a person's behalf, as a fold and a handover carry
     * a person's tag to the title kept.
     */
    private const array PERSONS_WORK = [
        'tags'             => "EXISTS (SELECT 1 FROM media_title_tags w WHERE w.media_title_id = mt.id AND w.source_kind IN ('person', 'tabularr'))",
        'hidden_links'     => 'EXISTS (SELECT 1 FROM tag_mapping_exclusions w WHERE w.media_title_id = mt.id)',
        'rule_exclusions'  => "EXISTS (SELECT 1 FROM tag_definition_titles w WHERE w.media_title_id = mt.id AND w.kind = 'exclusion')",
        'folder_name'      => 'EXISTS (SELECT 1 FROM media_title_folder_choices w WHERE w.media_title_id = mt.id)',
        'metadata_choices' => 'EXISTS (SELECT 1 FROM media_title_metadata_choices w WHERE w.media_title_id = mt.id)',
        'provider_choices' => 'EXISTS (SELECT 1 FROM metadataprovider_title_choices w WHERE w.media_title_id = mt.id
                                  AND (w.provider_id IS NOT NULL OR w.confirmed_at IS NOT NULL OR w.episode_order IS NOT NULL
                                       OR w.not_on_provider_at IS NOT NULL OR w.hidden_at IS NOT NULL
                                       OR w.episode_orders_hidden_at IS NOT NULL OR w.next_episode_hidden_at IS NOT NULL))',
        'episode_matches'  => "EXISTS (SELECT 1 FROM media_entries e JOIN metadataprovider_entry_matches w ON w.media_entry_id = e.id
                                  WHERE e.media_title_id = mt.id AND (w.state = 'person' OR w.set_aside_answer_json IS NOT NULL))",
    ];

    /**
     * The titles among `$titleIds` that hold something a person made, with their name, their
     * folder, and the kinds they hold, keyed as {@see PERSONS_WORK} is. A title holding none is
     * left out.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{id: int, title: string, title_path: string, holds: list<string>}>>
     */
    public function findTitlesHoldingAPersonsWork(array $titleIds): Result
    {
        $held = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlBoundList::in('mt.id', $chunk, new SqlPlaceholderAllocator());
            $columns = [];
            foreach (self::PERSONS_WORK as $key => $test) {
                $columns[] = $test . ' AS ' . $key;
            }
            /* sql-identifier: the columns are the literal tests of PERSONS_WORK, the IN list a SqlFragment */
            $rows = $this->sqliteStatementRunner->fetchAll(
                'SELECT mt.id, COALESCE(mt.title, \'\') AS title, mt.title_path, ' . implode(', ', $columns)
                . ' FROM media_titles mt WHERE ' . $in->sql . ' ORDER BY mt.title COLLATE NOCASE, mt.id',
                $in->bindings,
                'findTitlesHoldingAPersonsWork',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $holds = array_values(array_filter(array_keys(self::PERSONS_WORK), static fn(string $key): bool => RowCast::int($row[$key] ?? null) === 1));
                if ($holds !== []) {
                    $held[] = [
                        'id'         => RowCast::int($row['id'] ?? null),
                        'title'      => RowCast::string($row['title'] ?? null),
                        'title_path' => RowCast::string($row['title_path'] ?? null),
                        'holds'      => $holds,
                    ];
                }
            }
        }

        return Result::successWithArray($held);
    }

    /**
     * Every title whose `title_path` is empty, for the orphan purge that removes them.
     *
     * Such a title names no folder. Files registered outside every library joined it before
     * the registrar refused an empty title path, and nothing resolves to it any more, so its
     * identity has no file to reconnect and the purge may remove it. See docs/MEDIA_IDENTITY.md.
     *
     * @return Result<list<int>>
     */
    public function collectMisfiledTitleIds(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT id FROM media_titles WHERE title_path = ''",
            [],
            'collectMisfiledTitleIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Adds every title whose `title_path` is empty to the purge's titles, as
     * {@see collectMisfiledTitleIds()} reads them.
     *
     * @return Result<int> the titles added
     */
    public function stageMisfiledTitles(): Result
    {
        /* sql-identifier: the TEMP table is a class constant */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO temp.' . PurgeWorkTables::TITLES . " (id) SELECT id FROM media_titles WHERE title_path = ''",
            [],
            'stageMisfiledTitles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many titles {@see collectTitleIdsEmptiedByMoves()} would collect.
     *
     * The same predicate counted rather than listed, so the number a person confirms is the
     * number the action removes, and so a scan can say how many it left behind without holding
     * the list.
     *
     * @param list<int> $titleIds Narrows the count to these titles, which is what a scan asks
     *        about the titles its own moves touched. An empty list counts the whole library.
     * @return Result<int>
     */
    public function countTitlesEmptiedByMoves(array $titleIds = []): Result
    {
        $sql = 'SELECT COUNT(*) AS c ' . self::EMPTIED_BY_MOVES_SQL;
        $bindings = self::EMPTIED_BY_MOVES_BINDINGS;

        if ($titleIds !== []) {
            $in = SqlFragment::placeholders(array_values(array_unique($titleIds)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings += $in->bindings;
            $sql .= ' AND mt.id IN (' . $in->sql . ')';
        }

        /* sql-identifier: the EMPTIED_BY_MOVES_SQL constant and a run of named placeholders */
        $countResult = $this->sqliteStatementRunner->fetchOne(
            $sql,
            $bindings,
            'countTitlesEmptiedByMoves',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(RowCast::int($countResult->getValue()['c'] ?? 0));
    }

    /**
     * Returns every media_item belonging to the given titles.
     *
     * It widens a purge's item candidates from the items the purged files pointed at to every
     * item these titles own. The two differ whenever an item was already file-less before the
     * purge started, as a stray left by an earlier hard delete is, which no later purge would
     * revisit because no surviving file names it. Such a stray keeps its title alive through the
     * media_items guard in {@see deleteOrphanedMediaTitles()}, so a purge that skips it cannot
     * finish cleaning its own scope.
     *
     * Widening is safe because {@see deleteOrphanedMediaItems()} still refuses to delete any item
     * a live media_files row references, so an item shared with a library that was not purged
     * survives on that guard.
     *
     * @param int[] $titleIds
     * @return Result<list<int>>
     */
    public function getAllItemIdsForTitles(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }

        $itemIds = [];
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT id FROM media_items WHERE media_title_id IN (' . $in->sql . ')',
                $in->bindings,
                'getAllItemIdsForTitles',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }
            foreach ($fetchResult->getValue() as $row) {
                $itemId = RowCast::int($row['id']);
                if ($itemId > 0) {
                    $itemIds[] = $itemId;
                }
            }
        }

        return Result::successWithArray(array_values(array_unique($itemIds)));
    }

    /**
     * Returns every media_entry and media_volume owned by those of the given titles that no
     * longer have a single media_item.
     *
     * This is what makes Purge Scanned Data empty its scope. A purge's entry candidates otherwise
     * reach only entries linked to a purged item through media_entry_items, which leaves behind
     * every entry the metadata sources know about and no file ever matched, such as an unaired or
     * un-owned Sonarr episode. Those file-less entries then hold their volume and title alive on
     * the ref-count guards, so a library purged down to zero files kept its whole title, volume
     * and entry skeleton and every `mediamanager_*` and `mediaserver_*` row hanging off it. A later
     * plain rescan does not repair that, because it re-links the surviving entries and Servarr's
     * `findTitlesNeedingSync()` skips a title whose leftover `mediamanager_titles` row still carries a
     * `remote_updated_at`, so the newly discovered files never get their `mediamanager_files` rows
     * back.
     *
     * A title that kept an item is excluded, and that is the safety property. An item survives
     * only while a live media_files row points at it, so a title still holding one is a title
     * another library, one that was not purged, is still using. Its skeleton is left alone,
     * because this widening reaches only titles the purge has just emptied.
     *
     * It is called after the media_files and orphaned-item deletes, because a title having no
     * items is only true once those have run.
     *
     * @param int[] $titleIds
     * @return Result<array{entry_ids: list<int>, volume_ids: list<int>}>
     */
    public function getEntryAndVolumeIdsForItemlessTitles(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([
                'entry_ids'  => [],
                'volume_ids' => [],
            ]);
        }

        $entryIds = [];
        $volumeIds = [];
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings = $in->bindings;
            $itemlessTitles = 'SELECT mt.id FROM media_titles mt
                                WHERE mt.id IN (' . $in->sql . ')
                                  AND NOT EXISTS (SELECT 1 FROM media_items mi WHERE mi.media_title_id = mt.id)';

            /* sql-identifier: $itemlessTitles is the subquery built above, whose ids are bound */
            $entryResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: the entries of at most 500 titles that hold no item */ id, media_volume_id FROM media_entries WHERE media_title_id IN (' . $itemlessTitles . ')',
                $bindings,
                'getEntryAndVolumeIdsForItemlessTitles entries',
                LogCategory::forClass(self::class),
            );
            if ($entryResult->isFailure()) {
                return Result::databaseFailure($entryResult->getMessage());
            }
            foreach ($entryResult->getValue() as $row) {
                $entryId = RowCast::int($row['id']);
                if ($entryId > 0) {
                    $entryIds[] = $entryId;
                }
                $volumeId = RowCast::nullableInt($row['media_volume_id'] ?? null);
                if ($volumeId !== null && $volumeId > 0) {
                    $volumeIds[] = $volumeId;
                }
            }

            // Volumes are collected independently of the entries above, because a season row
            // whose episodes were all purged earlier has no entry left to name it and would
            // otherwise survive and keep its title alive.
            /* sql-identifier: $itemlessTitles is the subquery built above, whose ids are bound */
            $volumeResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT id FROM media_volumes WHERE media_title_id IN (' . $itemlessTitles . ')',
                $bindings,
                'getEntryAndVolumeIdsForItemlessTitles volumes',
                LogCategory::forClass(self::class),
            );
            if ($volumeResult->isFailure()) {
                return Result::databaseFailure($volumeResult->getMessage());
            }
            foreach ($volumeResult->getValue() as $row) {
                $volumeId = RowCast::int($row['id']);
                if ($volumeId > 0) {
                    $volumeIds[] = $volumeId;
                }
            }
        }

        return Result::successWithArray([
            'entry_ids'  => array_values(array_unique($entryIds)),
            'volume_ids' => array_values(array_unique($volumeIds)),
        ]);
    }

    /**
     * Returns distinct media_entry_ids and media_title_ids for a list of
     * media_item_ids.
     *
     * @param int[] $mediaItemIds
     * @return Result<array{entry_ids: list<int>, title_ids: list<int>}>
     */
    public function getDistinctEntryAndTitleIdsForItems(array $mediaItemIds): Result
    {
        if ($mediaItemIds === []) {
            return Result::successWithArray([
                'entry_ids'  => [],
                'title_ids'  => [],
            ]);
        }

        $entryIds = [];
        $titleIds = [];
        foreach (array_chunk($mediaItemIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT mei.media_entry_id, mi.media_title_id FROM media_items mi LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id WHERE mi.id IN (' . $in->sql . ')',
                $in->bindings,
                'getDistinctEntryAndTitleIdsForItems',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }
            foreach ($fetchResult->getValue() as $row) {
                $entryId = RowCast::nullableInt($row['media_entry_id'] ?? null);
                $tId = RowCast::int($row['media_title_id']);
                if ($entryId !== null && $entryId > 0) {
                    $entryIds[] = $entryId;
                }
                if ($tId > 0) {
                    $titleIds[] = $tId;
                }
            }
        }

        return Result::successWithArray([
            'entry_ids'  => array_values(array_unique($entryIds)),
            'title_ids'  => array_values(array_unique($titleIds)),
        ]);
    }

    /**
     * Returns the distinct media_volume_ids the given entries belong to.
     *
     * @param int[] $entryIds
     * @return Result<list<int>>
     */
    public function getDistinctVolumeIdsForEntries(array $entryIds): Result
    {
        if ($entryIds === []) {
            return Result::successWithArray([]);
        }

        $volumeIds = [];
        foreach (array_chunk($entryIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT media_volume_id FROM media_entries WHERE id IN (' . $in->sql . ')',
                $in->bindings,
                'getDistinctVolumeIdsForEntries',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }
            foreach ($fetchResult->getValue() as $row) {
                $volumeId = RowCast::nullableInt($row['media_volume_id'] ?? null);
                if ($volumeId !== null && $volumeId > 0) {
                    $volumeIds[] = $volumeId;
                }
            }
        }

        return Result::successWithArray(array_values(array_unique($volumeIds)));
    }

    /**
     * Deletes media_items whose id is in the candidate list and which have zero remaining
     * media_files references, so the delete is ref-counted.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $candidateItemIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteOrphanedMediaItems(array $candidateItemIds): Result
    {
        if ($candidateItemIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($candidateItemIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            $sql = "DELETE FROM media_items
                     WHERE id IN ({$run->sql})
                       AND NOT EXISTS (SELECT 1 FROM media_files mf WHERE mf.media_item_id = media_items.id)";
            $extras = $this->extrasOfItems($chunk);
            if ($extras->isFailure()) {
                return $extras;
            }
            $unlink = $this->db->prepare("DELETE FROM media_entry_items WHERE media_item_id IN ({$run->sql}) AND NOT EXISTS (SELECT 1 FROM media_files mf WHERE mf.media_item_id = media_entry_items.media_item_id)");
            if ($unlink === false) {
                return Result::databaseFailure('deleteOrphanedMediaItems unlink prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $unlink->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($unlink->execute() === false) {
                return Result::databaseFailure('deleteOrphanedMediaItems unlink failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            /* sql-identifier: a run of positional placeholders, one per bound id */
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaItems prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaItems execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
            $released = $this->deleteExtrasWithoutLines($extras->getValue());
            if ($released->isFailure()) {
                return $released;
            }
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'orphaned media_items row', 'orphaned media_items rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * The film extras the lines `$itemIds` belong to.
     *
     * @param list<int> $itemIds
     * @return Result<list<int>>
     */
    private function extrasOfItems(array $itemIds): Result
    {
        $read = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT DISTINCT media_title_extra_id FROM media_items WHERE id IN (SELECT value FROM json_each(:ids)) AND media_title_extra_id IS NOT NULL',
            [':ids' => [Json::encodeValue(array_values($itemIds)) ?? '[]', SQLITE3_TEXT]],
            'extrasOfItems',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()));
    }

    /**
     * Deletes the film extras among `$extraIds` that no line names any more, because the purge
     * deleted their last line, so an extra goes with its files as an episode does.
     *
     * @param list<int> $extraIds
     * @return Result<int>
     */
    private function deleteExtrasWithoutLines(array $extraIds): Result
    {
        if ($extraIds === []) {
            return Result::successWithInt(0);
        }

        return $this->sqliteStatementRunner->execute(
            self::DELETE_EXTRAS_WITHOUT_LINES_SQL,
            [':ids' => [Json::encodeValue($extraIds) ?? '[]', SQLITE3_TEXT]],
            'deleteExtrasWithoutLines',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes media_entries whose id is in the candidate list and which have zero remaining
     * media_entry_items references, so the delete is ref-counted.
     *
     * The entry's own dependent rows, its cast and crew credits and the Servarr and media-server
     * satellites describing it, are deleted first, and only for the genuinely orphaned
     * candidates. As `NOT EXISTS` guards here instead, they had the entry survive its own purge
     * whenever a satellite row pointed at it, which on a real library is nearly every entry, so
     * the purge under-deleted with no symptom, and any entry that had credits and no satellite
     * rows aborted the transaction on the foreign key. A satellite is regenerable, because the
     * next scan rebuilds it, so an entry that no longer names any file takes its satellites with
     * it.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $candidateEntryIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteOrphanedMediaEntries(array $candidateEntryIds): Result
    {
        if ($candidateEntryIds === []) {
            return Result::successWithInt(0);
        }

        // An episode's match goes with the episode, which the Title History names Tabularr's,
        // because its trigger would otherwise say a person cleared the match.
        return TitleHistory::recordOn($this->sqliteStatementRunner, TitleChangeCause::tabularr(), fn(): Result => $this->deleteOrphanedEntryChunks($candidateEntryIds));
    }

    /**
     * @param int[] $candidateEntryIds
     * @return Result<int>
     */
    private function deleteOrphanedEntryChunks(array $candidateEntryIds): Result
    {

        $total = 0;
        foreach (array_chunk($candidateEntryIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));

            $orphanedEntrySql = "SELECT me.id
                                   FROM media_entries me
                                  WHERE me.id IN ({$run->sql})
                                    AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_entry_id = me.id)";
            $dependentFailure = $this->deleteDependentRows(
                self::ENTRY_ROWS,
                'media_entry_id',
                $orphanedEntrySql,
                $chunk,
                'deleteOrphanedMediaEntries',
            );
            if ($dependentFailure !== null) {
                return $dependentFailure;
            }

            $sql = "DELETE FROM media_entries
                     WHERE id IN ({$run->sql})
                       AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_entry_id = media_entries.id)";
            /* sql-identifier: a run of positional placeholders, one per bound id */
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaEntries prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaEntries execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'orphaned media_entries row', 'orphaned media_entries rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Deletes media_volumes whose id is in the candidate list and which have zero remaining
     * media_entries references, so the delete is ref-counted.
     *
     * The volume's Servarr and media-server satellite rows are deleted first, and only for the
     * genuinely orphaned candidates, for the reason {@see deleteOrphanedMediaEntries()} gives.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $candidateVolumeIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteOrphanedMediaVolumes(array $candidateVolumeIds): Result
    {
        if ($candidateVolumeIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($candidateVolumeIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));

            $orphanedVolumeSql = "SELECT mv.id
                                    FROM media_volumes mv
                                   WHERE mv.id IN ({$run->sql})
                                     AND NOT EXISTS (SELECT 1 FROM media_entries me WHERE me.media_volume_id = mv.id)";
            $dependentFailure = $this->deleteDependentRows(
                self::VOLUME_ROWS,
                'media_volume_id',
                $orphanedVolumeSql,
                $chunk,
                'deleteOrphanedMediaVolumes',
            );
            if ($dependentFailure !== null) {
                return $dependentFailure;
            }

            $sql = "DELETE FROM media_volumes
                     WHERE id IN ({$run->sql})
                       AND NOT EXISTS (SELECT 1 FROM media_entries me WHERE me.media_volume_id = media_volumes.id)";
            /* sql-identifier: a run of positional placeholders, one per bound id */
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaVolumes prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaVolumes execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'orphaned media_volumes row', 'orphaned media_volumes rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Deletes media_titles whose id is in the candidate list and which have zero remaining
     * media_items references, so the delete is ref-counted.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $candidateTitleIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteOrphanedMediaTitles(array $candidateTitleIds): Result
    {
        if ($candidateTitleIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($candidateTitleIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            // Tags, credits and the Servarr and media-server satellites are durable alongside
            // identity on every ordinary cleanup path, and an explicit Purge Scanned Data calls
            // this method to remove the title itself. Only the rows belonging to genuinely
            // orphaned candidates are deleted, immediately before their parent rows, so an
            // enforced foreign key cannot block the confirmed purge.
            $orphanedTitleSql = "SELECT mt.id
                          FROM media_titles mt
                         WHERE mt.id IN ({$run->sql})
                           AND NOT EXISTS (SELECT 1 FROM media_items mi WHERE mi.media_title_id = mt.id)
                           AND NOT EXISTS (SELECT 1 FROM media_volumes mv WHERE mv.media_title_id = mt.id)
                           AND NOT EXISTS (SELECT 1 FROM media_entries me WHERE me.media_title_id = mt.id)";
            // A title merged into one that goes is a plain title again, a pair kept apart with
            // it is forgotten, and a row of the Title History that names it names no title, all
            // before the title's own rows go, because the triggers write the split on both titles.
            // The split is Tabularr's change, so its Title History row names the purge's run.
            $released = TitleHistory::recordOn(
                $this->sqliteStatementRunner,
                TitleChangeCause::tabularr(),
                fn(): Result => $this->releaseMergedTitles($orphanedTitleSql, $chunk) ?? Result::success(),
            );
            $dependentFailure = $released->isFailure() ? $released : null;
            $dependentFailure ??= $this->deleteDependentRows(
                // mediamanager_title_absences rides along for more than hygiene. A leftover row
                // recording a probe that found no match would answer the re-created title's
                // owed read before any read of it, which is the gap that table exists to close.
                //
                // A title's tag states, link records, connection items, and tag history go with
                // it, the history from the attached runtime.db in the same transaction.
                self::TITLE_ROWS,
                'media_title_id',
                $orphanedTitleSql,
                $chunk,
                'deleteOrphanedMediaTitles',
            );
            $dependentFailure ??= $this->deleteDependentRows(['scan_owed_work_items'], self::TITLE_OWED_WORK, $orphanedTitleSql, $chunk, 'deleteOrphanedMediaTitles');
            $dependentFailure ??= $this->unlinkPlexmatchFiles($orphanedTitleSql, $chunk);
            if ($dependentFailure !== null) {
                return $dependentFailure;
            }

            $sql = "DELETE FROM media_titles
                     WHERE id IN ({$run->sql})
                       AND NOT EXISTS (SELECT 1 FROM media_items mi WHERE mi.media_title_id = media_titles.id)
                       AND NOT EXISTS (SELECT 1 FROM media_volumes mv WHERE mv.media_title_id = media_titles.id)
                       AND NOT EXISTS (SELECT 1 FROM media_entries me WHERE me.media_title_id = media_titles.id)";
            /* sql-identifier: a run of positional placeholders, one per bound id */
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaTitles prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    'deleteOrphanedMediaTitles execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Deleted ' . CountFormatter::withNoun($total, 'orphaned media_titles row', 'orphaned media_titles rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * Lets go of the titles that are about to be deleted where other titles name them: a title
     * merged into one of them is a plain title again, a pair kept apart with one is forgotten,
     * and a row of the Title History that names one names no title.
     *
     * @param int[] $chunk
     * @return Result<int>|null the failure
     */
    private function releaseMergedTitles(string $orphanedTitleSql, array $chunk): ?Result
    {
        foreach ([
            "UPDATE media_titles SET merged_into_id = NULL WHERE merged_into_id IN ({$orphanedTitleSql})",
            "DELETE FROM media_title_split_choices WHERE other_media_title_id IN ({$orphanedTitleSql})",
            "UPDATE media_title_events SET other_title_id = NULL WHERE other_title_id IN ({$orphanedTitleSql})",
        ] as $sql) {
            /* sql-identifier: the caller's literal over a bound placeholder run */
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return Result::databaseFailure('releaseMergedTitles prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure('releaseMergedTitles execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * Lets go of the titles that are about to be deleted, in the rows of the `.plexmatch` files the
     * app wrote for them. The files are still in their folders, so their rows stay.
     *
     * @param int[] $chunk
     * @return Result<int>|null the failure
     */
    private function unlinkPlexmatchFiles(string $orphanedTitleSql, array $chunk): ?Result
    {
        /* sql-identifier: the caller's literal over a bound placeholder run */
        $stmt = $this->db->prepare("UPDATE plexmatch_files SET media_title_id = NULL WHERE media_title_id IN ({$orphanedTitleSql})");
        if ($stmt === false) {
            return Result::databaseFailure('unlinkPlexmatchFiles prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach (array_values($chunk) as $i => $id) {
            $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
        }

        return $stmt->execute() === false
            ? Result::databaseFailure('unlinkPlexmatchFiles execute failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class))
            : null;
    }

    /**
     * Clears the rows that hang off an identity row, for the candidates in `$chunk` that
     * `$orphanedParentSql` proves are genuinely orphaned.
     *
     * Every one of these tables carries an enforced foreign key onto the identity row with no
     * `ON DELETE CASCADE`, so the purge has two ways to treat them: delete them with their
     * parent, or guard the parent's delete on their absence. Guarding leaves the parent standing
     * and the purge incomplete, so the purge deletes. These are all regenerable or title-scoped
     * rows describing a title, volume or entry that is about to stop existing. Anything left out
     * of these lists does more than leak rows, because it aborts the whole purge transaction on
     * the foreign key.
     *
     * `$orphanedParentSql` binds the same placeholders in the same order as the parent DELETE,
     * because it is the identical candidate chunk.
     *
     * @param list<string> $tables            Dependent tables, all keyed by `$foreignKeyColumn`.
     * @param string       $foreignKeyColumn  Column in `$tables` pointing at the identity row.
     * @param string       $orphanedParentSql SELECT returning the orphaned ids among the chunk.
     * @param list<int>    $chunk             Candidate identity ids, ≤500.
     * @return Result<int>|null  A failure Result, or null when every table was cleared.
     */
    private function deleteDependentRows(
        array  $tables,
        string $foreignKeyColumn,
        string $orphanedParentSql,
        array  $chunk,
        string $context,
    ): ?Result {
        foreach ($tables as $table) {
            /* sql-identifier: the table and column are the literal pairs each caller passes, over a bound placeholder run */
            $stmt = $this->db->prepare(
                "DELETE FROM {$table} WHERE {$foreignKeyColumn} IN ({$orphanedParentSql})",
            );
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    '%s %s prepare failed (%d): %s',
                    $context,
                    $table,
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    '%s %s execute failed (%d): %s',
                    $context,
                    $table,
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }
}
