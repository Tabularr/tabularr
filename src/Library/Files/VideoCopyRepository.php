<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;

/**
 * Reads the other live videos that hold what a video holds: the other files of its episodes, or the
 * other files of its film. Find Duplicate Episode Files and Find Duplicate Movie Files read the
 * library through it, by {@see \App\Tasks\Facts\VideoCopies}.
 *
 * A copy holds the same part as the file, because the parts of one film or episode, as `cd1` and
 * `cd2`, are pieces of it and not copies of each other, and an extra is never a copy. The files of
 * one item are copies too, as the versions of one episode that Sonarr placed on one item are. A
 * file's edition is the one its name or Radarr gave, which the release facts keep, or else the one a
 * media server shows, as Plex does for `{edition-Director's Cut}`.
 *
 * One rule names the copies for a file's own read and for a run's search, {@see copyJoin()}, so the
 * search keeps every file the read gives a copy.
 */
class VideoCopyRepository
{
    /** Copies by the episodes the file holds. */
    private const string BY_EPISODE = 'episode';

    /** Copies by the film the file is. */
    private const string BY_FILM = 'film';

    private readonly SqliteConnection $db;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The file's edition and the other live videos with an extension of `$extensions` on any of its
     * episodes, at its part number. The file is not placed when it has no live row or its item names
     * no episode.
     *
     * @param list<string> $extensions Lowercase, without a dot.
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    public function episodeCopies(string $path, array $extensions): Result
    {
        return $this->copies($path, $extensions, self::BY_EPISODE);
    }

    /**
     * The file's edition and the other live videos with an extension of `$extensions` on its film's
     * own item at its part number. A file on an extra's item is not placed, because an extra is never
     * the film.
     *
     * @param list<string> $extensions Lowercase, without a dot.
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    public function movieCopies(string $path, array $extensions): Result
    {
        return $this->copies($path, $extensions, self::BY_FILM);
    }

    /**
     * The search condition on `mf` that the file has another video on one of its episodes.
     *
     * @param list<string> $extensions Lowercase, without a dot.
     */
    public static function episodeCopyCondition(array $extensions, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return self::copyCondition(self::BY_EPISODE, $extensions, $allocator);
    }

    /**
     * The search condition on `mf` that the file has another video of its film.
     *
     * @param list<string> $extensions Lowercase, without a dot.
     */
    public static function movieCopyCondition(array $extensions, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return self::copyCondition(self::BY_FILM, $extensions, $allocator);
    }

    /**
     * @param list<string> $extensions
     * @param self::BY_* $by
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    private function copies(string $path, array $extensions, string $by): Result
    {
        /* sql-identifier: placedSql() and editionSql() return only literal SQL this class writes */
        $own = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id, (' . self::placedSql($by) . ') AS placed, ' . self::editionSql('mf') . ' AS edition
               FROM media_files mf
               JOIN media_items me ON me.id = mf.media_item_id
              WHERE mf.deleted_at IS NULL AND mf.file_path = :path',
            [':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]],
            'copies.own',
            LogCategory::forClass(self::class),
        );
        if ($own->isFailure()) {
            return Result::databaseFailure('Could not read the library row of ' . LogText::path($path))->withCause($own);
        }
        $row = $own->getValue();
        if ($row === null || RowCast::int($row['placed'] ?? 0) !== 1) {
            return Result::successWithArray(['placed' => false, 'edition' => null, 'copies' => []], '', LogLevel::Debug);
        }
        $edition = self::edition($row);
        if ($extensions === []) {
            return Result::successWithArray(['placed' => true, 'edition' => $edition, 'copies' => []], '', LogLevel::Debug);
        }

        $allocator = new SqlPlaceholderAllocator();
        $listed = SqlFragment::inList("LOWER(COALESCE(other.file_extension, ''))", $extensions, $allocator);
        /* sql-identifier: editionSql() and copyJoin() return only literal SQL this class writes */
        $read = $this->sqliteStatementRunner->fetchAll(
            'SELECT DISTINCT other.file_path, ' . self::editionSql('other') . ' AS edition
               FROM media_files mf
               JOIN media_items me ON me.id = mf.media_item_id
               ' . self::copyJoin($by) . '
              WHERE mf.id = :id AND ' . $listed->sql . '
              ORDER BY other.file_path',
            [':id' => [RowCast::int($row['id'] ?? 0), SQLITE3_INTEGER], ...$listed->bindings],
            'copies.others',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return Result::databaseFailure('Could not read the other files of ' . LogText::path($path))->withCause($read);
        }
        $copies = [];
        foreach ($read->getValue() as $copy) {
            $copies[] = ['path' => RowCast::string($copy['file_path'] ?? ''), 'edition' => self::edition($copy)];
        }

        return Result::successWithArray(['placed' => true, 'edition' => $edition, 'copies' => $copies], '', LogLevel::Debug);
    }

    /**
     * @param self::BY_* $by
     * @param list<string> $extensions
     */
    private static function copyCondition(string $by, array $extensions, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        if ($extensions === []) {
            return SqlFragment::raw('0');
        }
        $listed = SqlFragment::inList("LOWER(COALESCE(other.file_extension, ''))", $extensions, $allocator);

        return new SqlFragment(
            'EXISTS (SELECT 1 FROM media_items me ' . self::copyJoin($by)
            . ' WHERE me.id = mf.media_item_id AND (' . self::placedSql($by) . ') AND ' . $listed->sql . ')',
            $listed->bindings,
        );
    }

    /**
     * The joins from the file `mf` on its line `me` to its copies `other`: a live file of the same
     * part on another video's line of the file's episodes, or on another line of the film, never on
     * an extra's line or a side file's.
     *
     * @param self::BY_* $by
     */
    private static function copyJoin(string $by): string
    {
        $media = MediaItemKind::MEDIA;
        $toItems = $by === self::BY_EPISODE
            ? 'JOIN media_entry_items own_entry ON own_entry.media_item_id = me.id
               JOIN media_entry_items other_entry ON other_entry.media_entry_id = own_entry.media_entry_id
               JOIN media_items other_item ON other_item.id = other_entry.media_item_id'
            : 'JOIN media_items other_item ON other_item.media_title_id = me.media_title_id';

        return $toItems . "
               JOIN media_files other ON other.media_item_id = other_item.id AND other.deleted_at IS NULL AND other.id <> mf.id
                AND other_item.part_number = me.part_number AND other_item.kind = '{$media}'";
    }

    /**
     * Whether the file on line `me` is placed: on an episode, or on a line of its film. A video's
     * line that links no episode is a film's line only in a movie title, because an episode's line in
     * a series is a video's line too, and a series video that nothing identified yet is no film.
     *
     * @param self::BY_* $by
     */
    private static function placedSql(string $by): string
    {
        return $by === self::BY_EPISODE
            ? 'EXISTS (SELECT 1 FROM media_entry_items placed WHERE placed.media_item_id = me.id)'
            : "me.kind = '" . MediaItemKind::MEDIA . "'
               AND NOT EXISTS (SELECT 1 FROM media_entry_items placed WHERE placed.media_item_id = me.id)
               AND EXISTS (SELECT 1 FROM media_titles film WHERE film.id = me.media_title_id AND film.kind = '" . MediaKind::Movie->titleKind() . "')";
    }

    /**
     * The edition the release facts give the file under `$alias`, or else the first a media server
     * in use shows, so a server that is off names no edition.
     */
    private static function editionSql(string $alias): string
    {
        return "COALESCE(
            (SELECT NULLIF(TRIM(r.edition), '') FROM media_file_releases r WHERE r.media_file_id = {$alias}.id),
            (SELECT NULLIF(TRIM(s.edition_title), '') FROM mediaserver_files s WHERE s.media_file_id = {$alias}.id AND "
            . ConnectionInUseSql::predicate('s.connection_id') . " AND NULLIF(TRIM(s.edition_title), '') IS NOT NULL ORDER BY s.id LIMIT 1)
        )";
    }

    /** @param array<array-key, mixed> $row */
    private static function edition(array $row): ?string
    {
        $edition = trim(RowCast::string($row['edition'] ?? ''));

        return $edition === '' ? null : $edition;
    }
}
