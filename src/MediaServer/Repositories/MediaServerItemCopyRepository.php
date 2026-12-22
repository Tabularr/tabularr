<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;

/**
 * Finds the live files that hold the movie, episode, or track another file holds, so a media
 * server that keeps them as one item can be asked about them together.
 *
 * Two files hold one item when a media server lists them as one. They also do when their episodes
 * have one number and their titles share a provider id, or a name and a year where the title asked
 * about has no id.
 */
class MediaServerItemCopyRepository
{
    /** The titles beside `:id` that are the same work by an id, or by name and year when it has none. */
    private const string SAME_WORK = <<<'SQL'
        SELECT o.id FROM media_titles t JOIN media_titles o ON o.tvdb_id = t.tvdb_id AND o.kind IS t.kind WHERE t.id = :id
        UNION SELECT o.id FROM media_titles t JOIN media_titles o ON o.tmdb_id = t.tmdb_id AND o.kind IS t.kind WHERE t.id = :id
        UNION SELECT o.id FROM media_titles t JOIN media_titles o ON o.imdb_id = t.imdb_id AND o.kind IS t.kind WHERE t.id = :id
        UNION SELECT o.id FROM media_titles t JOIN media_titles o
                  ON o.musicbrainz_release_group_id = t.musicbrainz_release_group_id COLLATE NOCASE
               WHERE t.id = :id
        UNION SELECT o.id FROM media_titles t JOIN media_titles o
                  ON o.title_normalized = t.title_normalized AND o.release_year = t.release_year AND o.kind IS t.kind
                 AND o.artist IS t.artist
               WHERE t.id = :id AND t.tvdb_id IS NULL AND t.tmdb_id IS NULL AND t.imdb_id IS NULL
                 AND t.musicbrainz_release_group_id IS NULL
        SQL;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The other live files of each file's item, by the path given. A path with none, and one
     * that is no video or audio, is absent. A path's own row may be live or deleted already.
     *
     * @param list<string> $paths
     * @return Result<array<string, list<string>>>
     */
    public function copiesOf(array $paths): Result
    {
        $playable = array_values(array_unique(array_filter($paths, self::isPlayable(...))));
        $copies = [];
        foreach (array_chunk($playable, 500) as $chunk) {
            $in = SqlBoundList::in('f.file_path', $chunk, new SqlPlaceholderAllocator());
            $fetch = $this->sqliteStatementRunner->fetchAll(
                'SELECT f.id, f.file_path, i.media_title_id
                   FROM media_files f
                   JOIN media_items i ON i.id = f.media_item_id
                  WHERE ' . $in->sql . '
                  ORDER BY f.id',
                $in->bindings,
                'copiesOf',
                LogCategory::forClass(self::class),
            );
            if ($fetch->isFailure()) {
                return $fetch;
            }
            // The newest row of a path names the item the file held when it went.
            $files = [];
            foreach ($fetch->getValue() as $row) {
                $files[RowCast::string($row['file_path'] ?? null)] = [RowCast::int($row['id'] ?? null), RowCast::int($row['media_title_id'] ?? null)];
            }
            $paths = [];
            $byTitle = [];
            foreach ($files as $path => [$fileId, $titleId]) {
                $paths[$fileId] = (string) $path;
                $byTitle[$titleId][] = $fileId;
            }

            $found = $this->serverCopies(array_keys($paths));
            foreach ($byTitle as $titleId => $fileIds) {
                if ($found->isFailure()) {
                    return $found;
                }
                $found = $this->identityCopies($titleId, $fileIds, $found->getValue());
            }
            if ($found->isFailure()) {
                return $found;
            }
            foreach ($found->getValue() as $fileId => $others) {
                $others = array_values(array_filter(array_map(strval(...), array_keys($others)), self::isPlayable(...)));
                if ($others !== []) {
                    $copies[$paths[$fileId]] = $others;
                }
            }
        }

        return Result::successWithArray($copies);
    }

    /**
     * The files a media server lists as one item with each file.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, array<string, true>>>
     */
    private function serverCopies(array $fileIds): Result
    {
        $in = SqlFragment::inList('s.media_file_id', $fileIds, new SqlPlaceholderAllocator());

        return $this->collect(
            'SELECT s.media_file_id AS file_id, g.file_path
               FROM mediaserver_files s
               JOIN mediaserver_files os ON os.connection_id = s.connection_id AND os.remote_id = s.remote_id
               JOIN media_files g ON g.id = os.media_file_id AND g.deleted_at IS NULL
              WHERE g.id <> s.media_file_id AND ' . $in->sql,
            $in->bindings,
            'serverCopies',
            [],
        );
    }

    /**
     * The condition that the line aliased `$line` is a film's own: a line of a movie title that links
     * no episode and is of no extra. A line of a series that links no episode is a file nothing
     * identified, which holds nothing another file could hold too.
     */
    private static function filmLine(string $line): string
    {
        return $line . '.media_title_extra_id IS NULL AND NOT EXISTS (SELECT 1 FROM media_entry_items fl WHERE fl.media_item_id = ' . $line . '.id)'
            . ' AND (SELECT ft.kind FROM media_titles ft WHERE ft.id = ' . $line . ".media_title_id) = '" . MediaKind::Movie->titleKind() . "'";
    }

    /**
     * Adds the files of the same work's other titles that hold the same season and episode, or
     * the whole title when the file does.
     *
     * @param list<int> $fileIds
     * @param array<int, array<string, true>> $copies
     * @return Result<array<int, array<string, true>>>
     */
    private function identityCopies(int $titleId, array $fileIds, array $copies): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT id FROM (' . self::SAME_WORK . ') WHERE id <> :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'sameWork',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $titles = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $fetch->getValue());
        if ($titles === []) {
            return Result::successWithArray($copies);
        }

        $placeholders = new SqlPlaceholderAllocator();
        $files = SqlFragment::inList('f.id', $fileIds, $placeholders);
        $others = SqlFragment::inList('oi.media_title_id', $titles, $placeholders);
        $numbered = $this->collect(
            'SELECT f.id AS file_id, g.file_path
               FROM media_files f
               JOIN media_entry_items l ON l.media_item_id = f.media_item_id
               JOIN media_entries e ON e.id = l.media_entry_id
               JOIN media_volumes v ON v.id = e.media_volume_id
               JOIN media_items oi ON ' . $others->sql . ' AND ' . MediaItemKind::holdsItsEntriesSql('oi') . '
               JOIN media_entry_items ol ON ol.media_item_id = oi.id
               JOIN media_entries oe ON oe.id = ol.media_entry_id AND oe.number = e.number
               JOIN media_volumes ov ON ov.id = oe.media_volume_id AND ov.number IS v.number AND ov.edition = v.edition
               JOIN media_files g ON g.media_item_id = oi.id AND g.deleted_at IS NULL
              WHERE ' . $files->sql,
            [...$files->bindings, ...$others->bindings],
            'numberedCopies',
            $copies,
        );
        if ($numbered->isFailure()) {
            return $numbered;
        }

        return $this->collect(
            'SELECT f.id AS file_id, g.file_path
               FROM media_files f
               JOIN media_items i ON i.id = f.media_item_id AND i.kind = \'' . MediaItemKind::MEDIA . '\' AND ' . self::filmLine('i') . '
               JOIN media_items oi ON oi.kind = \'' . MediaItemKind::MEDIA . '\' AND ' . $others->sql . ' AND ' . self::filmLine('oi') . '
               JOIN media_files g ON g.media_item_id = oi.id AND g.deleted_at IS NULL
              WHERE ' . $files->sql,
            [...$files->bindings, ...$others->bindings],
            'titleCopies',
            $numbered->getValue(),
        );
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @param array<int, array<string, true>> $copies
     * @return Result<array<int, array<string, true>>>
     */
    private function collect(string $sql, array $bindings, string $operation, array $copies): Result
    {
        /* sql-identifier: the three callers pass a literal with SqlFragment lists */
        $fetch = $this->sqliteStatementRunner->fetchAll($sql, $bindings, $operation, LogCategory::forClass(self::class));
        if ($fetch->isFailure()) {
            return $fetch;
        }
        foreach ($fetch->getValue() as $row) {
            $copies[RowCast::int($row['file_id'] ?? null)][RowCast::string($row['file_path'] ?? null)] = true;
        }

        return Result::successWithArray($copies);
    }

    private static function isPlayable(string $path): bool
    {
        return in_array(
            FileTypeService::getCategory(FileExtension::of($path)),
            [FileTypeService::CATEGORY_VIDEO, FileTypeService::CATEGORY_AUDIO],
            true,
        );
    }
}
