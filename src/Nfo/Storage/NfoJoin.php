<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\Library\Identity\MediaItemKind;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Scanner\AbsoluteEpisodeName;
use App\Nfo\Scan\NfoRole;

/**
 * Says which title and which episodes an NFO file's values belong to.
 *
 * A file never changes identity. `movie.nfo`, `tvshow.nfo`, `season.nfo`, and `album.nfo` belong to the
 * title of their folder, `artist.nfo` to no title, and any other file to the title and the episodes of the video it is named after. A
 * block whose season and episode are not among the video's own joins none, and is marked. A file
 * Tabularr wrote speaks for nothing. Writes run inside the caller's transaction, and owe a merge of
 * each title whose values may have changed.
 */
class NfoJoin
{
    /** A file whose bytes are not the ones Tabularr wrote, as `f`. */
    private const string NOT_WRITTEN = '(f.written_hash IS NULL OR f.written_hash IS NOT f.content_hash)';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Joins one file's values again.
     *
     * @param list<int>|null $entriesBefore the episodes the file spoke for before its values were replaced, or null when they are the ones joined before
     * @param NfoValueChange $change what the replacement changed
     * @return Result<null>
     */
    public function join(int $fileId, string $path, NfoRole $role, string $titlePath, ?array $entriesBefore = null, NfoValueChange $change = NfoValueChange::Same): Result
    {
        // {@see NfoArtistJoin} says whom an artist's file speaks of.
        if ($role === NfoRole::Artist) {
            return Result::success('', LogLevel::Debug);
        }
        $video = [];
        if (NfoRole::isFolderName($path)) {
            $title = $this->titleAt($titlePath);
        } else {
            $found = $this->videoBeside($path);
            if ($found->isFailure()) {
                return $found;
            }
            $video = $found->getValue();
            // An extra's file says nothing of its movie.
            $isMovie = $role === NfoRole::Movie && ($video['kind'] ?? null) === MediaItemKind::TITLE;
            $title = Result::successWithNullableInt($isMovie || $role === NfoRole::Episode ? $video['title'] ?? null : null, '', LogLevel::Debug);
        }
        if ($title->isFailure()) {
            return $title;
        }

        $before = $this->titleOf($fileId);
        if ($before->isFailure()) {
            return $before;
        }
        $moved = $this->setTitle($fileId, $before->getValue(), $title->getValue());
        if ($moved->isFailure()) {
            return $moved;
        }
        $replaced = $entriesBefore !== null;
        $changed = $change !== NfoValueChange::Same || $before->getValue() !== $title->getValue();
        // A file that only says more takes nothing from its title.
        $takes = !$replaced || $change === NfoValueChange::Went || $before->getValue() !== $title->getValue();
        $entriesBefore ??= [];
        if ($role === NfoRole::Episode) {
            $entries = $this->joinEntries($fileId, $video['item'] ?? null, $video['path'] ?? '');
            if ($entries->isFailure()) {
                return $entries;
            }
            $chosen = $this->chooseEntryWinners(array_values(array_unique([...$entriesBefore, ...$entries->getValue()['touched']])));
            if ($chosen->isFailure()) {
                return $chosen;
            }
            $moved = $entries->getValue()['moved'];
            if ($replaced) {
                // Every block is new, so the episodes it speaks for tell what moved.
                $speaks = $this->entriesWonBy($fileId);
                if ($speaks->isFailure()) {
                    return $speaks;
                }
                $left = array_diff($entriesBefore, $speaks->getValue());
                $moved = $left !== [] || array_diff($speaks->getValue(), $entriesBefore) !== [];
                $takes = $takes || $left !== [];
            }

            return $this->oweMerge($changed || $moved, $takes, $fileId, $role, $before->getValue(), $title->getValue());
        }
        foreach (array_unique([$before->getValue(), $title->getValue()]) as $titleId) {
            $chosen = $titleId === null ? Result::success('', LogLevel::Debug) : $this->chooseTitleWinners($titleId);
            if ($chosen->isFailure()) {
                return $chosen;
            }
        }
        $chosen = $this->chooseEntryWinners($entriesBefore);
        if ($chosen->isSuccess() && $changed && $role === NfoRole::Album) {
            $chosen = $this->oweReleaseSharers($fileId);
        }

        return $chosen->isFailure() ? $chosen : $this->oweMerge($changed, $takes, $fileId, $role, $before->getValue(), $title->getValue());
    }

    /**
     * Owes the merge of the titles a file spoke for, where something of it changed. A file that had no
     * title, or that takes nothing from the one it had, takes no value away while it stands beside no
     * other of its kind.
     *
     * @return Result<null>
     */
    private function oweMerge(bool $changed, bool $takes, int $fileId, NfoRole $role, ?int $before, ?int $after): Result
    {
        if (!$changed) {
            return Result::success('', LogLevel::Debug);
        }
        $displaced = $before !== null && $takes ? Result::successWithBool(true, '', LogLevel::Debug) : $this->standsBesideAnother($fileId, $role);

        return $displaced->isFailure() ? $displaced : $this->owedMerges->owe(array_values(array_filter([$before, $after], is_int(...))), $displaced->getValue());
    }

    /**
     * Owes a merge of each other album whose file names the release this file does, because a release
     * two albums' files name is neither's.
     *
     * @return Result<null>
     */
    public function oweReleaseSharers(int $fileId): Result
    {
        $sharing = $this->runner->fetchColumnList(
            'SELECT DISTINCT b.media_title_id FROM nfo_titles a
               JOIN nfo_titles b ON b.musicbrainz_release_id = a.musicbrainz_release_id AND b.is_winner = 1 AND b.media_title_id IS NOT a.media_title_id
              WHERE a.nfo_file_id = :file AND a.musicbrainz_release_id IS NOT NULL AND b.media_title_id IS NOT NULL',
            [':file' => [$fileId, SQLITE3_INTEGER]],
            'albumsOfTheSameRelease',
            LogCategory::forClass(self::class),
        );

        return $sharing->isFailure() ? $sharing : $this->owedMerges->owe(array_values(array_map(RowCast::int(...), $sharing->getValue())), false);
    }

    /**
     * Whether another file holds values of what this one speaks for.
     *
     * @return Result<bool>
     */
    private function standsBesideAnother(int $fileId, NfoRole $role): Result
    {
        $same = static fn(string $table, string ...$columns): string => 'SELECT 1 FROM ' . $table . ' a JOIN ' . $table . ' b ON b.nfo_file_id <> a.nfo_file_id AND '
            . implode(' AND ', array_map(static fn(string $column): string => 'b.' . $column . ' = a.' . $column, $columns)) . ' WHERE a.nfo_file_id = :file';
        $sql = match ($role) {
            NfoRole::Episode => $same('nfo_entries', 'media_entry_id'),
            NfoRole::Season  => $same('nfo_volumes', 'media_title_id', 'volume_number'),
            NfoRole::Movie, NfoRole::Album => $same('nfo_titles', 'media_title_id'),
            NfoRole::Artist  => 'SELECT 1 WHERE :file IS NULL',
            NfoRole::Series  => $same('nfo_titles', 'media_title_id') . ' UNION ALL ' . $same('nfo_volumes', 'media_title_id', 'volume_number'),
        };

        /* sql-identifier: literals of this class */
        return $this->runner->exists($sql, [':file' => [$fileId, SQLITE3_INTEGER]], 'nfoBesideAnother', LogCategory::forClass(self::class));
    }

    /**
     * Lets another file speak for each title, season, and episode that lost the file which did.
     *
     * @return Result<null>
     */
    public function chooseWinnersAfter(NfoLostValues $lost): Result
    {
        foreach ($lost->titleIds as $titleId) {
            $chosen = $this->chooseTitleWinners($titleId);
            if ($chosen->isFailure()) {
                return $chosen;
            }
        }

        $entries = $this->chooseEntryWinners($lost->entryIds);
        if ($entries->isFailure()) {
            return $entries;
        }
        $sharing = $this->owedMerges->owe($lost->sharingTitleIds, false);

        return $sharing->isFailure() ? $sharing : $this->owedMerges->owe($lost->titleIds);
    }

    /**
     * The episodes the file speaks for.
     *
     * @return Result<list<int>>
     */
    public function entriesWonBy(int $fileId): Result
    {
        $read = $this->runner->fetchColumnList(
            'SELECT media_entry_id FROM nfo_entries WHERE nfo_file_id = :file AND is_winner = 1 AND media_entry_id IS NOT NULL',
            [':file' => [$fileId, SQLITE3_INTEGER]],
            'entriesWonByNfo',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure()
            ? $read
            : Result::successWithArray(array_values(array_map(RowCast::int(...), $read->getValue())), '', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function chooseTitleWinners(int $titleId): Result
    {
        $chosen = $this->chooseWinner($titleId);

        return $chosen->isFailure() ? $chosen : $this->chooseVolumeWinners($titleId);
    }

    /**
     * Makes the first file by path the winner of each season, among the files of each role.
     *
     * @return Result<null>
     */
    private function chooseVolumeWinners(int $titleId): Result
    {
        $best = 'SELECT id FROM (
                SELECT v.id, ROW_NUMBER() OVER (PARTITION BY v.volume_number, v.role_kind ORDER BY f.file_path) AS place
                  FROM nfo_volumes v JOIN nfo_files f ON f.id = v.nfo_file_id
                 WHERE v.media_title_id = :id AND f.deleted_at IS NULL AND ' . self::NOT_WRITTEN . ') WHERE place = 1';

        $marked = $this->markWinners('nfo_volumes', 'media_title_id', $best, $titleId);

        return $marked->isFailure() ? $marked : $this->writeSeasons($titleId);
    }

    /**
     * Writes what the files of each season say together on the winner of `tvshow.nfo`, else on the one of
     * `season.nfo`. A name comes from `tvshow.nfo` first, and a plot from `season.nfo`.
     *
     * @return Result<null>
     */
    private function writeSeasons(int $titleId): Result
    {
        $speaker = 'SELECT id FROM (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY volume_number ORDER BY role_kind = \'season\') AS place
                  FROM nfo_volumes WHERE media_title_id = :id AND is_winner = 1) WHERE place = 1';
        $value = static fn(string $column, string $last): string => '(SELECT v.' . $column . ' FROM nfo_volumes v WHERE v.media_title_id = :id'
            . ' AND v.volume_number = nfo_volumes.volume_number AND v.is_winner = 1 AND v.' . $column . ' IS NOT NULL'
            . " ORDER BY v.role_kind = '" . $last . "' LIMIT 1)";
        $title = $value('title', 'season');
        $summary = $value('summary_id', 'series');
        foreach ([
            'UPDATE nfo_volumes SET speaks = 0, season_title = NULL, season_summary_id = NULL WHERE media_title_id = :id AND speaks = 1 AND id NOT IN (' . $speaker . ')',
            'UPDATE nfo_volumes SET speaks = 1, season_title = ' . $title . ', season_summary_id = ' . $summary . ' WHERE id IN (' . $speaker . ')'
                . ' AND (speaks = 0 OR season_title IS NOT ' . $title . ' OR season_summary_id IS NOT ' . $summary . ')',
        ] as $sql) {
            /* sql-identifier: literals of this method */
            $written = $this->runner->execute($sql, [':id' => [$titleId, SQLITE3_INTEGER]], 'writeNfoSeasons', LogCategory::forClass(self::class));
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Makes the first block by path the winner of each episode.
     *
     * @param list<int> $entryIds
     * @return Result<null>
     */
    private function chooseEntryWinners(array $entryIds): Result
    {
        $best = 'SELECT id FROM (
                SELECT e.id FROM nfo_entries e JOIN nfo_files f ON f.id = e.nfo_file_id
                 WHERE e.media_entry_id = :id AND f.deleted_at IS NULL AND ' . self::NOT_WRITTEN . ' ORDER BY f.file_path, e.position LIMIT 1)';
        foreach ($entryIds as $entryId) {
            $chosen = $this->markWinners('nfo_entries', 'media_entry_id', $best, $entryId);
            if ($chosen->isFailure()) {
                return $chosen;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Marks what `$best` selects. The others give the mark up first, because an index holds one
     * winner at a time.
     *
     * @return Result<null>
     */
    private function markWinners(string $table, string $owner, string $best, int $id): Result
    {
        foreach ([
            'UPDATE ' . $table . ' SET is_winner = 0 WHERE ' . $owner . ' = :id AND is_winner = 1 AND id NOT IN (' . $best . ')',
            'UPDATE ' . $table . ' SET is_winner = 1 WHERE ' . $owner . ' = :id AND is_winner = 0 AND id IN (' . $best . ')',
        ] as $sql) {
            /* sql-identifier: literals of this class */
            $written = $this->runner->execute($sql, [':id' => [$id, SQLITE3_INTEGER]], 'chooseNfoWinners', LogCategory::forClass(self::class));
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Makes the file that speaks for the title the winner: one named after the video before
     * `movie.nfo`, then the first by path.
     *
     * @return Result<null>
     */
    private function chooseWinner(int $titleId): Result
    {
        $best = $this->runner->fetchOne(
            'SELECT t.id, t.is_winner FROM nfo_titles t JOIN nfo_files f ON f.id = t.nfo_file_id
              WHERE t.media_title_id = :title AND f.deleted_at IS NULL AND ' . self::NOT_WRITTEN . "
              ORDER BY substr(f.file_path, -10) = '/movie.nfo', f.file_path",
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'bestNfoOfTitle',
            LogCategory::forClass(self::class),
        );
        if ($best->isFailure()) {
            return $best;
        }
        $row = $best->getValue();
        if ($row !== null && RowCast::int($row['is_winner'] ?? null) === 1) {
            return Result::success('', LogLevel::Debug);
        }
        $writes = [['UPDATE nfo_titles SET is_winner = 0 WHERE media_title_id = :id AND is_winner = 1', $titleId]];
        if ($row !== null) {
            $writes[] = ['UPDATE nfo_titles SET is_winner = 1 WHERE id = :id', RowCast::int($row['id'] ?? null)];
        }
        foreach ($writes as [$sql, $id]) {
            $written = $this->runner->execute($sql, [':id' => [$id, SQLITE3_INTEGER]], 'chooseNfoWinner', LogCategory::forClass(self::class));
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /** @return Result<int|null> */
    private function titleAt(string $titlePath): Result
    {
        return $this->nullableInt('SELECT id FROM media_titles WHERE title_path = :path', [':path' => [$titlePath, SQLITE3_TEXT]]);
    }

    /** @return Result<int|null> */
    private function titleOf(int $fileId): Result
    {
        return $this->nullableInt('SELECT media_title_id AS id FROM nfo_files WHERE id = :file', [':file' => [$fileId, SQLITE3_INTEGER]]);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int|null>
     */
    private function nullableInt(string $sql, array $bindings): Result
    {
        /* sql-identifier: a literal of this class */
        $read = $this->runner->fetchOne($sql, $bindings, 'readNfoTitle', LogCategory::forClass(self::class));
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithNullableInt(RowCast::nullableInt($read->getValue()['id'] ?? null), '', LogLevel::Debug);
    }

    /**
     * The live video the file is named after, by its item and title, if there is one.
     *
     * The range holds every file whose path starts with the name and a dot, and `/` follows `.`. The
     * lengths leave the files that add an extension alone, however many others share the start.
     *
     * @return Result<array{path?: string, item?: int, title?: int, kind?: string}> Empty without one.
     */
    public function videoBeside(string $path): Result
    {
        $stem = substr($path, 0, -strlen('.nfo'));
        $rows = $this->runner->fetchAll(
            'SELECT mf.file_path, mf.file_extension, mi.id AS item_id, mi.media_title_id, mi.kind
               FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.deleted_at IS NULL AND mf.file_path >= :lo AND mf.file_path < :hi
                AND length(CAST(mf.file_path AS BLOB)) = length(CAST(:lo AS BLOB)) + length(CAST(mf.file_extension AS BLOB))
              ORDER BY mf.file_path LIMIT 50',
            [':lo' => [$stem . '.', SQLITE3_TEXT], ':hi' => [$stem . '/', SQLITE3_TEXT]],
            'videoBesideNfo',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $extension = RowCast::string($row['file_extension'] ?? null);
            if (FileTypeService::getCategory($extension) === FileTypeService::CATEGORY_VIDEO) {
                return Result::successWithArray([
                    'path'  => RowCast::string($row['file_path'] ?? null),
                    'item'  => RowCast::int($row['item_id'] ?? null),
                    'title' => RowCast::int($row['media_title_id'] ?? null),
                    'kind'  => RowCast::string($row['kind'] ?? null),
                ], '', LogLevel::Debug);
            }
        }

        return Result::successWithArray([], '', LogLevel::Debug);
    }

    /** @return Result<null> */
    private function setTitle(int $fileId, ?int $before, ?int $titleId): Result
    {
        if ($before === $titleId) {
            // The values are new rows, so they take the title the file already has.
            return $titleId === null ? Result::success('', LogLevel::Debug) : $this->setValueTitles($fileId, $titleId);
        }
        $file = $this->runner->execute(
            'UPDATE nfo_files SET media_title_id = :title WHERE id = :file',
            [':file' => [$fileId, SQLITE3_INTEGER], ':title' => [$titleId, $titleId === null ? SQLITE3_NULL : SQLITE3_INTEGER]],
            'setNfoFileTitle',
            LogCategory::forClass(self::class),
        );

        return $file->isFailure() ? $file : $this->setValueTitles($fileId, $titleId);
    }

    /** @return Result<null> */
    private function setValueTitles(int $fileId, ?int $titleId): Result
    {
        $bindings = [':file' => [$fileId, SQLITE3_INTEGER], ':title' => [$titleId, $titleId === null ? SQLITE3_NULL : SQLITE3_INTEGER]];
        foreach ([
            // A title that changes loses its win, because another file may hold the new title's.
            'UPDATE nfo_titles SET is_winner = 0, media_title_id = :title WHERE nfo_file_id = :file AND media_title_id IS NOT :title',
            'UPDATE nfo_volumes SET is_winner = 0, speaks = 0, season_title = NULL, season_summary_id = NULL, media_title_id = :title WHERE nfo_file_id = :file AND media_title_id IS NOT :title',
            'UPDATE nfo_entries SET media_title_id = :title WHERE nfo_file_id = :file AND media_title_id IS NOT :title',
        ] as $sql) {
            /* sql-identifier: literals of this method */
            $written = $this->runner->execute($sql, $bindings, 'setNfoValueTitles', LogCategory::forClass(self::class));
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Joins each block to the video's episode of its season and episode number, as the video's name gives
     * them: a name in absolute numbers gives season 1 and the absolute number, see {@see AbsoluteEpisodeName::shownAs()}.
     *
     * @return Result<array{touched: list<int>, moved: bool}> The episodes its blocks speak of, now and before, and whether a block changed its episode.
     */
    private function joinEntries(int $fileId, ?int $itemId, string $videoPath): Result
    {
        $entries = $itemId === null ? Result::successWithArray([], '', LogLevel::Debug) : $this->runner->fetchAll(
            'SELECT me.id, mv.number AS volume_number, me.number AS entry_number, me.absolute_number
               FROM media_entry_items mei
               JOIN media_entries me ON me.id = mei.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mei.media_item_id = :item
              ORDER BY mei.position',
            [':item' => [$itemId, SQLITE3_INTEGER]],
            'entriesOfNfoVideo',
            LogCategory::forClass(self::class),
        );
        if ($entries->isFailure()) {
            return $entries;
        }
        $ids = [];
        $numbered = array_map(static fn(array $row): array => [
            'id'       => RowCast::int($row['id'] ?? null),
            'season'   => RowCast::int($row['volume_number'] ?? null),
            'episode'  => RowCast::int($row['entry_number'] ?? null),
            'absolute' => RowCast::nullableInt($row['absolute_number'] ?? null),
        ], $entries->getValue());
        foreach (AbsoluteEpisodeName::shownAs($videoPath, $numbered) as $entry) {
            $ids[$entry['season'] . 'x' . $entry['episode']] = $entry['id'];
        }

        $blocks = $this->runner->fetchAll(
            'SELECT id, volume_number, entry_number, media_entry_id, numbers_fit FROM nfo_entries WHERE nfo_file_id = :file',
            [':file' => [$fileId, SQLITE3_INTEGER]],
            'nfoBlocks',
            LogCategory::forClass(self::class),
        );
        if ($blocks->isFailure()) {
            return $blocks;
        }
        $touched = [];
        $moved = false;
        foreach ($blocks->getValue() as $row) {
            $volume = RowCast::nullableInt($row['volume_number'] ?? null);
            $entry = RowCast::nullableInt($row['entry_number'] ?? null);
            $entryId = $ids[$volume . 'x' . $entry] ?? null;
            // Nothing is said of a block with no numbers, or of a video with none.
            $fit = $ids === [] || $volume === null || $entry === null ? null : (int) ($entryId !== null);
            $entryBefore = RowCast::nullableInt($row['media_entry_id'] ?? null);
            $touched = [...$touched, ...array_filter([$entryId, $entryBefore], is_int(...))];
            if ($entryId === $entryBefore && $fit === RowCast::nullableInt($row['numbers_fit'] ?? null)) {
                continue;
            }
            $moved = $moved || $entryId !== $entryBefore;
            $written = $this->runner->execute(
                'UPDATE nfo_entries SET is_winner = CASE WHEN media_entry_id IS :entry THEN is_winner ELSE 0 END, media_entry_id = :entry, numbers_fit = :fit WHERE id = :id',
                [
                    ':id'    => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':entry' => [$entryId, $entryId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':fit'   => [$fit, $fit === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ],
                'joinNfoBlock',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
        }

        $differ = $this->runner->execute(
            'UPDATE nfo_files SET numbers_differ = EXISTS (SELECT 1 FROM nfo_entries WHERE nfo_file_id = :file AND numbers_fit = 0) WHERE id = :file',
            [':file' => [$fileId, SQLITE3_INTEGER]],
            'markNfoNumbers',
            LogCategory::forClass(self::class),
        );
        if ($differ->isFailure()) {
            return $differ;
        }

        return Result::successWithArray(['touched' => array_values(array_unique($touched)), 'moved' => $moved], '', LogLevel::Debug);
    }
}
