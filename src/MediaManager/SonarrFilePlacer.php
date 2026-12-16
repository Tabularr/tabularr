<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\RenumberedItems;
use App\Library\Scanner\CompanionItemReclaimer;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MetadataProvider\EpisodeMap\RenumberedFileAnswers;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoJoin;

/**
 * Puts each file of a series on the episode Sonarr has it on, whatever the file's name says, so the
 * media table, the renames, the NFO files, and the Episode Matching card agree on it.
 *
 * The Sonarr sync calls it once it has written a series' episodes and files, with the files it just
 * found at the paths Sonarr listed, so it asks Sonarr nothing, and a record of an earlier read never
 * moves a file. {@see SonarrFilePlacement} says which episode that is, for this and for every reader. A
 * file that is on its episode already is left alone, so a second sync writes nothing.
 *
 * What belongs to the file goes along, as it does with a renamed file: the episode a person chose for it,
 * its subtitles and other side files, what its NFO file says, and what the media servers show of it. No file on disk changes, so
 * the folder watcher sees nothing. See docs/METADATA_PROVIDERS.md "A file Sonarr manages".
 */
class SonarrFilePlacer
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $transaction,
        private readonly RenumberedItems $items,
        private readonly MediaIdentityRepository $identity,
        private readonly MediaItemIdentityResolver $resolver,
        private readonly MediaFileRepository $files,
        private readonly MediaFileLifecycleRepository $fileRows,
        private readonly CompanionItemReclaimer $companions,
        private readonly RenumberedFileAnswers $answers,
        private readonly MediaServerEntryRepository $serverEntries,
        private readonly NfoFileRepository $nfoFiles,
        private readonly NfoJoin $nfoJoin,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The files among these that the record Sonarr has at their path is not about, because a rename
     * outside Sonarr put another file of the series at the path since Sonarr read it. The size in the
     * record is then that of a file that was at the path before, and a file that came there after it had
     * been at another path, see {@see MediaIdentityRepository::anotherFileCameSince()}. Such a file goes
     * by its own name until Sonarr has read the folder again, also when a task has rewritten it since.
     *
     * A file a task or a person only rewrote at its own path has another size than the record too, and
     * the record stays about it.
     *
     * @param array<int, int> $sizes The size in Sonarr's record of each file, by file.
     * @return Result<list<int>>
     */
    public function withAnotherFilesRecord(array $sizes): Result
    {
        $rows = $sizes === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path, record.value AS size, mi.media_title_id
               FROM json_each(:sizes) record
              CROSS JOIN media_files mf ON mf.id = CAST(record.key AS INTEGER)
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE record.value > 0 AND mf.file_size <> record.value
                AND EXISTS (SELECT 1 FROM media_files earlier WHERE earlier.file_path = mf.file_path AND earlier.deleted_at IS NOT NULL AND earlier.file_size = record.value)',
            [':sizes' => [(string) Json::encodeValue($sizes, JSON_FORCE_OBJECT), SQLITE3_TEXT]],
            'files of another size than Sonarr lists',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $others = [];
        foreach ($rows->getValue() as $row) {
            $moved = $this->identity->anotherFileCameSince(
                RowCast::int($row['media_title_id'] ?? null),
                RowCast::string($row['file_path'] ?? null),
                RowCast::int($row['size'] ?? null),
            );
            if ($moved->isFailure()) {
                return $moved;
            }
            if ($moved->getValue()) {
                $others[] = RowCast::int($row['id'] ?? null);
            }
        }

        return Result::successWithArray($others, 'Files Sonarr has not read since they were renamed found.', LogLevel::Debug);
    }

    /**
     * Puts the files of one series on the episodes Sonarr has them on, all of them or none.
     *
     * @param list<int> $fileIds The files the sync just found at the paths Sonarr listed.
     * @return Result<array{files: list<int>, entries: list<int>}> The files that moved, and the episodes they left and are on now.
     */
    public function place(int $titleId, string $titlePath, array $fileIds): Result
    {
        $misplaced = $fileIds === [] ? [] : $this->misplaced($titleId, $fileIds);
        if ($misplaced instanceof Result) {
            return $misplaced;
        }
        if ($misplaced === []) {
            return self::placed([], []);
        }
        $placed = $this->transaction->run(function () use ($titleId, $titlePath, $fileIds): Result {
            $misplaced = $this->misplaced($titleId, $fileIds);

            return $misplaced instanceof Result ? $misplaced : $this->placeAll($titleId, $titlePath, $misplaced);
        });

        return $placed instanceof Result ? $placed : Result::databaseFailure('The files were not put on the episodes Sonarr has them on.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $fileIds
     * @return array<int, non-empty-list<SonarrEpisode>>|Result<never> The episodes of each file that is on others, or the failure.
     */
    private function misplaced(int $titleId, array $fileIds): array|Result
    {
        $placement = SonarrFilePlacement::ofTitles($this->runner, [$titleId]);

        return $placement->isFailure() ? $placement : $placement->getValue()->misplaced($fileIds);
    }

    /**
     * @param array<int, non-empty-list<SonarrEpisode>> $misplaced
     * @return Result<array{files: list<int>, entries: list<int>}>
     */
    private function placeAll(int $titleId, string $titlePath, array $misplaced): Result
    {
        $now = DbClock::now();
        $moves = [];
        $left = [];
        foreach ($misplaced as $fileId => $episodes) {
            $entryIds = array_map(static fn(SonarrEpisode $episode): int => $episode->entryId, $episodes);
            $put = $this->items->putOn($fileId, $entryIds, $now);
            if ($put->isFailure()) {
                return $put;
            }
            $moves[$fileId] = ['before' => $put->getValue()['before'], 'after' => $entryIds];
            $left[$put->getValue()['from']] = true;
        }
        foreach ($moves as $fileId => $move) {
            $pairs = [];
            foreach ($move['before'] as $index => $entryId) {
                $pairs[$entryId] = $move['after'][$index] ?? $move['after'][0];
            }
            $followed = $this->serverEntries->followFile($fileId, $pairs, $now);
            if ($followed->isFailure()) {
                return $followed;
            }
        }
        foreach ([$this->bringCompanions($titleId, $titlePath, array_keys($left)), $this->companions->reclaim([$titlePath]), $this->joinNfoFiles($titlePath, array_keys($moves)), $this->answers->carryPlaced($titleId, $moves)] as $step) {
            if ($step->isFailure()) {
                return $step;
            }
        }
        $this->logger->info(sprintf(
            'Put %d file(s) of %s on the episode Sonarr has each on.',
            count($moves),
            LogText::name(basename($titlePath)),
        ), LogCategory::forClass(self::class));

        return self::placed(array_keys($moves), array_values(array_unique(array_merge(...array_map(static fn(array $move): array => [...$move['before'], ...$move['after']], array_values($moves))))));
    }

    /**
     * Moves the side files on the items the videos left to the item of the video each belongs to.
     *
     * @param list<int> $itemIds
     * @return Result<null>
     */
    private function bringCompanions(int $titleId, string $titlePath, array $itemIds): Result
    {
        foreach ($itemIds as $itemId) {
            foreach ($this->files->findLiveFilesByMediaItemId($itemId) as $file) {
                if (FileTypeService::isPrimaryMediaExtension(pathinfo($file['file_path'], PATHINFO_EXTENSION))) {
                    continue;
                }
                $belongsTo = $this->resolver->findItemForCompanion($titleId, $file['file_path'], $titlePath);
                if ($belongsTo === null || $belongsTo === $itemId) {
                    continue;
                }
                $moved = $this->fileRows->relinkMediaFileItem($file['id'], $belongsTo);
                if ($moved->isFailure()) {
                    return Result::databaseFailure($moved->getMessage())->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::success('The side files are beside their videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives what the NFO file beside each video says to the episodes the video is on now. It opens no file.
     *
     * @param list<int> $fileIds
     * @return Result<null>
     */
    private function joinNfoFiles(string $titlePath, array $fileIds): Result
    {
        $videos = $this->files->findLiveFilePathsByIds($fileIds);
        if ($videos->isFailure()) {
            return Result::databaseFailure($videos->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $paths = array_values(array_map(NfoRole::pathNamedAfter(...), $videos->getValue()));
        $rows = $paths === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->nfoFiles->rowsInScope([], $paths);
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($rows->getValue() as $row) {
            // A file that owes a read is joined when it is read.
            if ($row->deleted || $row->owed || $row->role === null) {
                continue;
            }
            $joined = $this->nfoJoin->join($row->id, $row->path, $row->role, $titlePath);
            if ($joined->isFailure()) {
                return $joined;
            }
        }

        return Result::success('The NFO files speak of the episodes of their videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $files
     * @param list<int> $entries
     * @return Result<array{files: list<int>, entries: list<int>}>
     */
    private static function placed(array $files, array $entries): Result
    {
        return Result::successWithArray(['files' => $files, 'entries' => $entries], 'The files are on the episodes Sonarr has them on.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
