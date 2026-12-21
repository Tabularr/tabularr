<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Database\WriteLockTurns;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaWriteTransaction;
use App\MediaInfo\History\MediaInfoHistory;

/**
 * Marks the files a library scan found gone as deleted and purges their regenerable data, a piece of
 * folders at a time, and lets other writers take the write lock between two transactions, so a scan
 * that finds thousands of folders gone keeps no page, task, or background run from writing.
 *
 * The scan's purge scope, the folders it walked and the folders of its gone files, is cut into
 * pieces of {@see SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES} folders, as
 * {@see \App\Core\Database\PathScopeCondition::chunks()} cuts it for one statement, and each gone
 * file goes with the piece that holds its deepest folder, so the files of one folder share a piece.
 * A piece marks its files deleted, keeps the MediaInfo of a file another one replaced, and purges
 * the MediaInfo, Sonarr and Radarr rows, media server rows, and unedited release facts of the
 * deleted files under its folders, in the transaction that commits it, and a failure rolls that
 * transaction back whole, so a folder is marked and purged whole or not at all. A transaction takes pieces until it has held the lock for
 * {@see WriteLockTurns::HOLD_SECONDS}, and {@see WriteLockTurns::letOthersIn()} leaves the lock free
 * between two transactions, as the title merges of the same scan do.
 *
 * A scan that ends between two transactions leaves the files of the pieces before marked and purged
 * and the rest live with their data, so the next scan, which finds them gone again, marks and purges
 * them. The purge takes only the per-file data a scan is allowed to take, never a title, volume,
 * entry, or item.
 */
class MissingFilesMarkedInTurns
{
    /**
     * @param int $foldersPerPiece The folders of one piece, which a test makes small.
     */
    public function __construct(
        private readonly MediaWriteTransaction      $transaction,
        private readonly LiveFileSnapshotRepository $liveFiles,
        private readonly MediaInfoHistory           $mediaInfoHistory,
        private readonly RegenerableFileDataCleaner $cleaner,
        private readonly WriteLockTurns             $turns,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
        private readonly int                        $foldersPerPiece = SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES,
    ) {}

    /**
     * Marks `$missingPaths` deleted and purges the deleted files under `$directories` and at `$files`.
     *
     * `$begin` runs first in the first transaction and answers the `deleted_at` the files are marked
     * with, or an empty text when the scan must judge its files again before it marks any, which then
     * commits nothing of its own. A failure of `$begin` or of the first transaction marks nothing. A failure
     * of a later transaction leaves the pieces before it marked and purged, and the answer names
     * their files, because they are deleted whether the rest follows or not.
     *
     * @param list<string> $missingPaths
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @param \Closure(): Result<string> $begin
     * @return Result<MissingFilesMarked|null> Null when `$begin` answered an empty text.
     */
    public function markAndPurge(array $missingPaths, array $directories, array $files, \Closure $begin): Result
    {
        $pieces = $this->pieces($missingPaths, $directories, $files);
        $markedAt = null;
        $marked = 0;
        /** @var list<string> $paths */
        $paths = [];
        $next = 0;
        do {
            if ($next > 0) {
                $this->turns->letOthersIn();
            }
            $first = $next;
            $at = $markedAt;
            $done = 0;
            $count = 0;
            $committed = $this->transaction->run(function () use ($pieces, $begin, $first, $markedAt, &$at, &$done, &$count): Result {
                // A transaction that is tried again starts again from its first piece.
                $at = $markedAt;
                $done = $first;
                $count = 0;
                if ($at === null) {
                    $began = $begin();
                    if ($began->isFailure()) {
                        return $began;
                    }
                    if ($began->getValue() === '') {
                        return Result::successWithInt(0);
                    }
                    $at = $began->getValue();
                }
                $since = $this->turns->begin();
                while ($done < count($pieces)) {
                    $piece = $this->markAndPurgePiece($pieces[$done], $at);
                    if ($piece->isFailure()) {
                        return $piece;
                    }
                    $count += $piece->getValue();
                    $done++;
                    if ($this->turns->held($since)) {
                        break;
                    }
                }

                return Result::successWithInt($count);
            });
            if (!$committed instanceof Result || $committed->isFailure()) {
                $failure = $committed instanceof Result
                    ? $committed
                    : Result::databaseFailure('The files a library scan found gone were not marked deleted.')->withCategory(LogCategory::forClass(self::class));
                if ($first === 0) {
                    return $failure;
                }
                $failure->log($this->resultHandler, __METHOD__);
                $this->logger->warning(sprintf(
                    'The library scan marked %s of %s gone files deleted, and the next library scan marks the rest.',
                    CountFormatter::format(count($paths)),
                    CountFormatter::format(count($missingPaths)),
                ), LogCategory::forClass(self::class));

                return Result::successWithObject(new MissingFilesMarked($marked, $paths), 'Marked a part of the gone files.', LogLevel::Debug);
            }
            if ($at === null) {
                return Result::successWithNullableObject(null, MissingFilesMarked::class, 'The scan judges its gone files again.', LogLevel::Debug);
            }
            $markedAt = $at;
            $marked += $count;
            for ($index = $first; $index < $done; $index++) {
                array_push($paths, ...$pieces[$index]['missing']);
            }
            $next = $done;
        } while ($next < count($pieces));

        return Result::successWithObject(new MissingFilesMarked($marked, $paths), 'Marked the gone files.', LogLevel::Debug);
    }

    /**
     * @param array{directories: list<string>, files: list<string>, missing: list<string>} $piece
     * @return Result<int>
     */
    private function markAndPurgePiece(array $piece, string $markedAt): Result
    {
        $marked = $this->liveFiles->markMissingLivePathsDeleted($piece['missing'], $markedAt);
        if ($marked->isFailure()) {
            return $marked;
        }
        if ($piece['missing'] !== []) {
            // The purge takes the MediaInfo of these files, and one that another file of its item
            // replaced keeps a copy, as a file that changed at its path does.
            $replaced = $this->liveFiles->missingButReplaced($markedAt, $piece['missing'])->log($this->resultHandler, __METHOD__);
            foreach ($replaced->isSuccess() ? $replaced->getValue() : [] as $replacedId) {
                $this->mediaInfoHistory->keepReplaced($replacedId)->log($this->resultHandler, __METHOD__);
            }
        }
        if ($piece['directories'] === [] && $piece['files'] === []) {
            return $marked;
        }
        $purged = $this->cleaner->purgeByScope($piece['directories'], $piece['files']);
        if ($purged->isFailure()) {
            return $purged;
        }

        return $marked;
    }

    /**
     * The pieces of the purge scope, each with the gone files whose deepest folder in the scope it
     * holds. A gone file that no folder or file of the scope covers gets a piece of its own paths at
     * the end, so its data is purged as well.
     *
     * @param list<string> $missingPaths
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @return list<array{directories: list<string>, files: list<string>, missing: list<string>}>
     */
    private function pieces(array $missingPaths, array $directories, array $files): array
    {
        $size = max(1, $this->foldersPerPiece);
        /** @var list<array{0: 'directories'|'files', 1: string}> $entries */
        $entries = [];
        $pieceOfDirectory = [];
        $pieceOfFile = [];
        foreach ($directories as $directory) {
            $normalized = PathNormalizer::normalize($directory);
            if ($normalized !== '' && !isset($pieceOfDirectory[$normalized])) {
                $pieceOfDirectory[$normalized] = intdiv(count($entries), $size);
                $entries[] = ['directories', $directory];
            }
        }
        foreach ($files as $file) {
            $normalized = PathNormalizer::normalize($file);
            if ($normalized !== '' && !isset($pieceOfFile[$normalized])) {
                $pieceOfFile[$normalized] = intdiv(count($entries), $size);
                $entries[] = ['files', $file];
            }
        }
        /** @var array<int, list<string>> $missingOf */
        $missingOf = [];
        $uncovered = [];
        foreach ($missingPaths as $path) {
            $index = self::deepestPiece(PathNormalizer::normalize($path), $pieceOfDirectory, $pieceOfFile);
            if ($index === null) {
                $uncovered[] = $path;
            } else {
                $missingOf[$index][] = $path;
            }
        }
        $pieces = [];
        foreach (array_chunk($entries, $size) as $index => $chunk) {
            $piece = ['directories' => [], 'files' => [], 'missing' => $missingOf[$index] ?? []];
            foreach ($chunk as [$kind, $path]) {
                $piece[$kind][] = $path;
            }
            $pieces[] = $piece;
        }
        foreach (array_chunk($uncovered, $size) as $chunk) {
            $pieces[] = ['directories' => [], 'files' => $chunk, 'missing' => $chunk];
        }

        return $pieces;
    }

    /**
     * The piece of the deepest folder of the scope that holds `$path`, or of `$path` itself when the
     * scope names it as a file, as {@see \App\Core\Database\PathScopeCondition} matches a scope: a
     * folder holds itself and every path below it.
     *
     * @param array<string, int> $pieceOfDirectory
     * @param array<string, int> $pieceOfFile
     */
    private static function deepestPiece(string $path, array $pieceOfDirectory, array $pieceOfFile): ?int
    {
        if ($path === '') {
            return null;
        }
        if (isset($pieceOfFile[$path])) {
            return $pieceOfFile[$path];
        }
        $folder = $path;
        while (true) {
            if (isset($pieceOfDirectory[$folder])) {
                return $pieceOfDirectory[$folder];
            }
            $slash = strrpos($folder, '/');
            if ($slash === false) {
                return null;
            }
            if ($slash === 0) {
                return $folder === '/' ? null : ($pieceOfDirectory['/'] ?? null);
            }
            $folder = substr($folder, 0, $slash);
        }
    }
}
