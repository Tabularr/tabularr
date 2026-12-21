<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\FileTypeService;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\TitleMakingFileRule;
use App\Library\Rename\UnfinishedTradeFiles;

/**
 * Determines what happened to a file since the last scan, from its path.
 *
 * It returns a FileClassification carrying the outcome type and the data the caller needs: the
 * ScannedFile, the matched live row and the restored id. It mutates no ScanState, which stays
 * with the caller. An unchanged file whose row has no edge hash has it filled on the way, which
 * changes nothing the caller acts on.
 */
final class FileChangeClassifier
{
    /**
     * Windows' MAX_PATH, including the terminating NUL, so a path of exactly this many
     * characters is one too many. It is the platform's own constant rather than a heuristic or
     * a setting, and a share path from this length on opens only in the device spelling.
     */
    public const int WINDOWS_MAX_PATH = 260;

    /**
     * Linux's `PATH_MAX` in bytes, including the terminating NUL, so a path of this many bytes or
     * more is one Linux refuses to open with `ENAMETOOLONG`.
     */
    public const int LINUX_PATH_MAX = 4096;

    public function __construct(
        private readonly LoggerInterface     $logger,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly EdgeHashProcessor   $edgeHashProcessor,
        private readonly ScanTitlePathCache  $scanTitlePathCache,
        private readonly ResultHandler       $resultHandler,
        private readonly DirectoryNameIndex  $directoryNames,
        private readonly TitleMakingFileRule $titleMakingFileRule,
        private readonly ?UnfinishedTradeFiles $unfinishedTrades = null,
        private readonly ?RunHeldFolders     $runHeldFolders = null,
    ) {}

    /**
     * Classifies a single file discovered on disk.
     *
     * When a bulk scan supplies a {@see LiveFileSnapshot}, the fast-path check is answered from
     * memory with no per-file database round trip. When it is null, as it is for single-file
     * processing outside a full scan, the check falls back to the indexed query, so the
     * classifier stays correct on its own.
     *
     * `$fills` is the walk's, which fills an unchanged file's empty edge hash. Null fills none.
     *
     * `$eventNamed` says a watcher's event named the file. Such a file that kept its row's size
     * and modification time has its edge hash read, because a file replaced by one of the same
     * size within the same second keeps both.
     */
    public function classify(
        string            $filePath,
        ?LiveFileSnapshot $snapshot = null,
        ?EdgeHashFillPass $fills = null,
        bool              $eventNamed = false,
    ): FileClassification {
        $scanned = $this->readScannedFile($filePath);
        if ($scanned === null && $this->unfinishedTrades?->holds($filePath) === true) {
            return FileClassification::inTrade();
        }
        if ($scanned === null) {
            return $this->heldByARun($filePath) ?? FileClassification::unreadable(self::statFailureReason($filePath));
        }
        // A side file whose loose film the database did not answer about keeps its row as it is.
        if ($scanned instanceof Result) {
            return FileClassification::unanswered($scanned->getMessage());
        }

        if ($this->isFastPathHit($scanned, $snapshot)) {
            $replaced = $eventNamed ? $this->replacedInPlace($scanned) : null;
            if ($replaced !== null) {
                return $replaced;
            }

            if ($this->changedWhileFilled($scanned, $this->fastPathIdWithoutEdgeHash($scanned, $snapshot, $fills), $fills)) {
                return $this->classify($filePath, $snapshot);
            }

            return FileClassification::fastPath();
        }

        // This is asked once the disk was read, because a run writes a folder down before it touches it.
        $held = $this->heldByARun($filePath);
        if ($held !== null) {
            return $held;
        }
        // The same holds for a trade that a stopped run left, before any row is, because restoring a row writes it.
        if ($this->unfinishedTrades?->holds($filePath) === true) {
            return FileClassification::inTrade();
        }

        // The live row at this path is asked first. A file that changed at its own path is that
        // row's file, and a deleted row there is never restored over a live one. A read the
        // database did not answer is not taken for a path no row lists, because the file would
        // then be registered again beside its own row.
        $liveRead = $this->mediaFileRepository->findLiveFileByPath($scanned->filePath)->log($this->resultHandler, __METHOD__);
        if ($liveRead->isFailure()) {
            return FileClassification::unanswered($liveRead->getMessage());
        }
        $liveAtPath = $liveRead->getValue();
        if ($liveAtPath !== null) {
            if (!self::hasTheRowsStats($scanned, $liveAtPath)) {
                return $this->classifyAtItsOwnPath($this->withEdgeHash($scanned), $liveAtPath);
            }
            // A relinked file keeps its row, so its hash is read only when the row has none.
            return $this->changedWhileFilled($scanned, $this->idWithoutEdgeHash($liveAtPath, $fills), $fills)
                ? $this->classify($filePath, $snapshot)
                : $this->classifyAtItsOwnPath($scanned, $liveAtPath);
        }

        $scanned = $this->withEdgeHash($scanned);

        // A file that came back or moved keeps its row only when the scan can read that row, so
        // a read the database did not answer leaves the file for the next scan, as the read at
        // its own path does, rather than register it as new beside the row that holds its history.
        $sourceRead = $this->detectMoveOrRename($scanned)->log($this->resultHandler, __METHOD__);
        if ($sourceRead->isFailure()) {
            return FileClassification::unanswered($sourceRead->getMessage());
        }
        $matchedLive = $sourceRead->getValue();

        // A live row whose file is gone from its path is asked before a removed row at this one, because
        // a file renamed away and back is the same file, whose newest row says where it was last.
        if ($matchedLive === null || isset($matchedLive['replaced'])) {
            $restoredRead = $this->tryRestoreDeleted($scanned, $matchedLive['media_file_id'] ?? 0)->log($this->resultHandler, __METHOD__);
            if ($restoredRead->isFailure()) {
                return FileClassification::unanswered($restoredRead->getMessage());
            }
            $restoredId = $restoredRead->getValue();
            if ($restoredId !== null) {
                return FileClassification::restored($scanned, $restoredId);
            }
        }

        if ($matchedLive !== null) {
            $reason = $this->getDeleteReason($matchedLive['file_path'], $scanned->filePath);
            if ($reason === 'processed') {
                return $this->classifyAtItsOwnPath($scanned, $matchedLive);
            }

            // A file is classified as moved or renamed only when the row hash and the file
            // hash match.
            $matchedEdgeHash = $matchedLive['edge_hash'] ?? null;
            if (!is_string($scanned->edgeHash) || !is_string($matchedEdgeHash) || !hash_equals($matchedEdgeHash, $scanned->edgeHash)) {
                $this->logger->warning(sprintf(
                    'Skipping %s detection due to edge-hash mismatch old="%s" new="%s"',
                    $reason,
                    LogText::path($matchedLive['file_path']),
                    LogText::path($scanned->filePath),
                ), LogChannel::LIBRARY_SCAN);
                $this->logger->verbose('Treating file as new after rename/move safety checks: ' . LogText::path($scanned->filePath), LogChannel::LIBRARY_SCAN);
                return FileClassification::newFile($scanned);
            }

            return $reason === 'renamed'
                ? FileClassification::renamed($scanned, $matchedLive)
                : FileClassification::moved($scanned, $matchedLive);
        }

        return FileClassification::newFile($scanned);
    }

    // The private helpers.

    /**
     * The answer for a file in a folder a running run holds, or null for any other file. A file whose
     * folder the database did not answer about keeps its row as it is.
     */
    private function heldByARun(string $filePath): ?FileClassification
    {
        $left = $this->runHeldFolders?->leave($filePath);
        if ($left?->isFailure() === true) {
            return FileClassification::unanswered($left->getMessage());
        }
        $folder = $left?->getValue();

        return $folder === null ? null : FileClassification::held($folder);
    }

    /**
     * A file at the path of its own live row. The same size and modification time mean only
     * the resolved title_path changed, as a title_depth fix does, and the row is relinked. A
     * different size or modification time is new content at the same path, and the file gets a
     * new row, because `media_files` records each version of a file's bytes once.
     *
     * @param array<string, mixed> $liveRow
     */
    private function classifyAtItsOwnPath(ScannedFile $scanned, array $liveRow): FileClassification
    {
        $matched = [
            'media_file_id' => Cast::toInt($liveRow['media_file_id'] ?? null),
            'file_path'     => Cast::toString($liveRow['file_path'] ?? null),
        ];
        if (self::hasTheRowsStats($scanned, $liveRow)) {
            return FileClassification::relinked($scanned, $matched);
        }

        return $this->changedFrom($scanned, $matched);
    }

    /**
     * A file whose bytes are not those of the live row at its path: the next version of that row's file,
     * or a file that was at another path and took this one, as two files that swapped their names do.
     *
     * @param array{media_file_id: int, file_path: string} $matched
     */
    private function changedFrom(ScannedFile $scanned, array $matched): FileClassification
    {
        $sourceRead = $this->detectMoveOrRename($scanned)->log($this->resultHandler, __METHOD__);
        if ($sourceRead->isFailure()) {
            return FileClassification::unanswered($sourceRead->getMessage());
        }
        $source = $sourceRead->getValue();

        return FileClassification::changed($scanned, $matched, $source === null || $source['file_path'] === $scanned->filePath ? null : $source);
    }

    /**
     * Whether the file carries the row's size and modification time.
     *
     * @param array<string, mixed> $liveRow
     */
    private static function hasTheRowsStats(ScannedFile $scanned, array $liveRow): bool
    {
        return Cast::toInt($liveRow['file_size'] ?? null) === $scanned->fileSize
            && Cast::toInt($liveRow['file_mtime'] ?? null) === $scanned->fileMtime;
    }

    /**
     * A fast path hit whose file no longer carries its row's edge hash, classified as changed, or
     * null when it does. A row with no edge hash is left to the fill, which cannot tell. A row the
     * database did not answer about is logged and kept as it is, so the next scan asks again.
     */
    private function replacedInPlace(ScannedFile $scanned): ?FileClassification
    {
        $liveRead = $this->mediaFileRepository->findLiveFileByPath($scanned->filePath)->log($this->resultHandler, __METHOD__);
        $liveRow = $liveRead->isFailure() ? null : $liveRead->getValue();
        $read = $liveRow === null ? null : $this->mediaFileRepository->findFileById(Cast::toInt($liveRow['media_file_id'] ?? null))->log($this->resultHandler, __METHOD__);
        $row = $read === null || $read->isFailure() ? null : $read->getValue();
        if ($row === null || $row->edgeHash === null || $row->edgeHash === '') {
            return null;
        }
        $hashed = $this->withEdgeHash($scanned);
        if ($hashed->edgeHash === null || hash_equals($row->edgeHash, $hashed->edgeHash)) {
            return null;
        }
        $this->logger->info(sprintf(
            '%s was replaced by a file of the same size and modification time, so it is read as a new version.',
            LogText::path($scanned->filePath),
        ), LogChannel::LIBRARY_SCAN);

        return $this->changedFrom($hashed, [
            'media_file_id' => $row->id,
            'file_path'     => Cast::toString($liveRow['file_path'] ?? null),
        ]);
    }

    /**
     * The row of a fast path hit when it has no edge hash and the walk fills one. A row the
     * database did not answer about is logged and not filled, so the next scan fills it.
     */
    private function fastPathIdWithoutEdgeHash(ScannedFile $scanned, ?LiveFileSnapshot $snapshot, ?EdgeHashFillPass $fills): ?int
    {
        if ($fills === null) {
            return null;
        }
        if ($snapshot !== null) {
            return $snapshot->idWithoutEdgeHash($scanned->filePath);
        }

        $liveRead = $this->mediaFileRepository->findLiveFileByPath($scanned->filePath)->log($this->resultHandler, __METHOD__);
        if ($liveRead->isFailure()) {
            return null;
        }

        return $this->idWithoutEdgeHash($liveRead->getValue() ?? [], $fills);
    }

    /**
     * The row to fill, or null. A row the database did not answer about is logged and not
     * filled, so the next scan fills it.
     *
     * @param array<string, mixed> $liveRow
     */
    private function idWithoutEdgeHash(array $liveRow, ?EdgeHashFillPass $fills): ?int
    {
        $read = $fills === null ? null : $this->mediaFileRepository->findFileById(Cast::toInt($liveRow['media_file_id'] ?? null))->log($this->resultHandler, __METHOD__);
        $row = $read === null || $read->isFailure() ? null : $read->getValue();

        return $row !== null && $row->edgeHash === null ? $row->id : null;
    }

    /**
     * Fills the empty edge hash of row $mediaFileId, and returns whether the file stopped
     * matching the row meanwhile, which classifies it again as the changed file it now is.
     */
    private function changedWhileFilled(ScannedFile $scanned, ?int $mediaFileId, ?EdgeHashFillPass $fills): bool
    {
        return $mediaFileId !== null
            && $fills?->fill($mediaFileId, $scanned->filePath, $scanned->fileSize, $scanned->fileMtime) === EdgeHashFill::Changed;
    }

    /**
     * The file as the walk found it, null when it could not be stat'd, or the failure of the read
     * of its loose film when it is a side file and the database did not answer which film it joins.
     *
     * @return ScannedFile|Result<string>|null
     */
    private function readScannedFile(string $filePath): ScannedFile|Result|null
    {
        $phpPath = WindowsLongPath::forPhp($filePath);
        $fileSize = @filesize($phpPath);
        $fileMtime = @filemtime($phpPath);
        // The caller logs the failure, because whether it is news depends on earlier scans.
        // Windows stats a symbolic link whose target is gone as size 0 and mode 0, so a path
        // that is no regular file fails here too. is_file() reads the stat cache filesize() filled.
        if ($fileSize === false || $fileMtime === false || !is_file($phpPath)) {
            return null;
        }

        $filename = basename($filePath);
        $fileExtension = $this->extractFileExtension($filename);
        $titlePath = $this->scanTitlePathCache->resolve($filePath);
        $unanswered = $this->scanTitlePathCache->unansweredReason($filePath);
        if ($unanswered !== null) {
            return Result::databaseFailure($unanswered);
        }

        return new ScannedFile(
            $filePath,
            (int) $fileSize,
            (int) $fileMtime,
            $filename,
            $fileExtension,
            $titlePath,
        );
    }

    /**
     * Why a file the walk enumerated cannot be stat'd.
     *
     * A share path of MAX_PATH or more is the one length PHP may fail to open, because PHP opens
     * a long drive-letter path itself and a long share path only in the spelling
     * {@see WindowsLongPath::forPhp()} gives it. `LongPathsEnabled` changes neither, measured on
     * Windows 11 at 0 and at 1. The length is the file's own path against a platform constant.
     * A symbolic link names its target, which is what a person fixes a dangling link by. Every
     * other reason stays vague rather than guessing between permissions, a mount that dropped
     * and a file deleted mid-walk.
     */
    public static function statFailureReason(string $filePath): string
    {
        if (self::isLinuxPathTooLong($filePath)) {
            return sprintf('its path is %s bytes, and Linux opens paths shorter than %s bytes', CountFormatter::format(strlen($filePath)), CountFormatter::format(self::LINUX_PATH_MAX));
        }
        if (self::isLongSharePath($filePath)) {
            return sprintf(
                'its path on a share is %s characters, and PHP could not open it at that length',
                CountFormatter::format(self::windowsPathUnits($filePath)),
            );
        }

        $phpPath = WindowsLongPath::forPhp($filePath);
        if (is_link($phpPath)) {
            $target = @readlink($phpPath);

            return $target === false
                ? 'it is a symbolic link whose target cannot be opened'
                : 'it is a symbolic link to ' . $target . ', which cannot be opened';
        }

        return 'it may have been removed mid-scan, or this account cannot read it';
    }

    /** Whether this is a path on Linux of `LINUX_PATH_MAX` bytes or more, which Linux does not open. */
    public static function isLinuxPathTooLong(string $path, ?HostPlatform $platform = null): bool
    {
        return ($platform ?? HostPlatform::current()) === HostPlatform::Linux && strlen($path) >= self::LINUX_PATH_MAX;
    }

    /** Whether this is a Windows share path of MAX_PATH or more, the one length PHP may not open. */
    public static function isLongSharePath(string $filePath): bool
    {
        return HostPlatform::current()->isWindows()
            && preg_match('#^//(?![.?]/)[^/]#', PathNormalizer::toUnix($filePath)) === 1
            && self::windowsPathUnits($filePath) >= self::WINDOWS_MAX_PATH;
    }

    /**
     * The path's length in the unit Windows counts, UTF-16 code units.
     *
     * It is not bytes. PHP holds these paths as UTF-8, where a single Japanese character is
     * three bytes and one UTF-16 unit, so counting bytes overstates the length of the libraries
     * most likely to hit the limit: a 200-character anime path passes 260 bytes long before
     * Windows objects to it. A file that failed to open for another reason would then be
     * reported as too long and the user told to enable a setting that would not have helped.
     *
     * An astral character counts 2, which is right, because Windows counts the surrogate pair
     * where `mb_strlen()` would say 1.
     *
     * A path that will not convert falls back to its byte count, which can only over-estimate,
     * and is kept for the case where there is nothing better to say.
     */
    private static function windowsPathUnits(string $filePath): int
    {
        $utf16 = mb_convert_encoding($filePath, 'UTF-16LE', 'UTF-8');

        return is_string($utf16) ? intdiv(strlen($utf16), 2) : strlen($filePath);
    }

    /**
     * Whether the file is unchanged since its row was written. A row without a title is unchanged
     * while the file still makes no title and no title holds its title path, so a picture in an
     * artist folder costs no query on a plain scan.
     */
    private function isFastPathHit(ScannedFile $scanned, ?LiveFileSnapshot $snapshot): bool
    {
        if ($snapshot !== null) {
            if ($snapshot->isUnchanged($scanned->filePath, $scanned->fileSize, $scanned->fileMtime, $scanned->titlePath)) {
                return true;
            }

            return $snapshot->isUnchangedWithoutTitle($scanned->filePath, $scanned->fileSize, $scanned->fileMtime, $scanned->titlePath)
                && !$this->titleMakingFileRule->makesTitleAt($scanned->filePath, $scanned->titlePath);
        }

        if ($this->mediaFileRepository->hasLiveExactPathSizeMtime($scanned->filePath, $scanned->fileSize, $scanned->fileMtime, $scanned->titlePath)) {
            return true;
        }

        return !$this->titleMakingFileRule->makesTitleAt($scanned->filePath, $scanned->titlePath)
            && $this->mediaFileRepository->hasLiveExactPathSizeMtimeWithoutTitle($scanned->filePath, $scanned->fileSize, $scanned->fileMtime, $scanned->titlePath);
    }

    private function withEdgeHash(ScannedFile $scanned): ScannedFile
    {
        // A NULL edge hash is a supported degradation rather than a scan failure, because the
        // file registers as new and each later scan tries its hash again. It degrades with no
        // symptom, so the failure is logged here or an unreadable file leaves no trace and the
        // log cannot say why the file came back as new. It lands at notice, because a file
        // nobody can read takes MediaInfo's unreadable verdict, and that warning is its one
        // Events row.
        $hashResult = $this->edgeHashProcessor->calculate($scanned->filePath);
        if ($hashResult->isFailure()) {
            $hashResult = $hashResult->withLogLevel(LogLevel::Notice);
        }
        $this->resultHandler->log($hashResult, __METHOD__);
        if ($hashResult->isFailure()) {
            return $scanned->withEdgeHash(null);
        }

        return $scanned->withEdgeHash($hashResult->getValue());
    }

    /**
     * The restored media_file_id, or null when the file is not one whose row was deleted, or when
     * `$otherRowId`, the row of a replaced file of the same bytes or 0, says it was there later. A read
     * the database did not answer is a failure.
     *
     * @return Result<int|null>
     */
    private function tryRestoreDeleted(ScannedFile $scanned, int $otherRowId): Result
    {
        $edgeHash = $scanned->edgeHash;
        if ($edgeHash === null) {
            return Result::success();
        }

        return $this->mediaFileLifecycleRepository->tryRestoreDeletedFile(
            $scanned->filePath,
            $scanned->fileSize,
            $scanned->fileMtime,
            $edgeHash,
            $otherRowId,
        );
    }

    /**
     * The live row of the file that `$scanned` was before it was renamed or moved, found by the rule a
     * library scan finds it by, or null when no file the library lists is gone and has its size and
     * bytes. A task asks this before it takes a file no scan has met as new, see
     * {@see \App\Library\Services\LiveFileRegistrar::register()}. A row a scan closed because another
     * file took its path is left to the scan, which knows what was traded.
     *
     * @return Result<array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int}|null>
     */
    public function goneSourceOf(ScannedFile $scanned): Result
    {
        $read = $this->detectMoveOrRename($scanned);
        if ($read->isFailure()) {
            return $read;
        }
        /** @var array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, replaced?: bool}|null $source */
        $source = $read->getValue();

        return $source === null || isset($source['replaced']) || $source['file_path'] === $scanned->filePath ? Result::success() : Result::successWithArray($source);
    }

    /**
     * The live row this file moved from, or null when it moved from none. A read the database
     * did not answer is a failure.
     *
     * @return Result<array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null>
     */
    private function detectMoveOrRename(ScannedFile $scanned): Result
    {
        // An empty file has no signature to be identified by. Size 0 matches every other
        // empty file in the library, and so does the edge hash, because hashing nothing gives
        // every one of them the same digest, so the lookup below would return the whole set
        // and pick a source by row order. A library holding 21 empty `.txt` sidecars logged the
        // whole set as ambiguous for each new one, which was harmless only because all of them
        // were still on disk. Delete one and add another, which is routine when a release is
        // replaced, and the new file adopts the deleted one's row, its media_item and its
        // history, moving a file between titles. That is the direction
        // {@see selectVanishedSource()} calls the worse one, and here it is the guaranteed
        // outcome rather than a rare collision.
        //
        // Registering it as a new file costs nothing, because there is no mediainfo to
        // re-extract.
        //
        // A file that could not be read has no signature either, so it registers as new.
        if ($scanned->fileSize === 0 || $scanned->edgeHash === null) {
            return Result::success();
        }

        $candidateRead = $this->mediaFileRepository->findLiveFileCandidatesByEdgeHashAndSize(
            $scanned->edgeHash,
            $scanned->fileSize,
        );
        if ($candidateRead->isFailure()) {
            return $candidateRead;
        }
        /** @var list<array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}> $candidates */
        $candidates = $candidateRead->getValue();
        $source = $this->selectVanishedSource($candidates, $scanned);
        if ($source !== null || $candidates !== []) {
            return $source === null ? Result::success() : Result::successWithArray($source);
        }

        return $this->replacedSource($scanned);
    }

    /**
     * The row of this file that a scan closed because another file was at its path, where no live file
     * has its bytes, or null. Two files that swapped their names, and a file renamed while another took
     * its name, are met at one of the two paths first, and the file that was there is found here once
     * the scan, or a later one, meets it at its new path.
     *
     * @return Result<array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null>
     */
    private function replacedSource(ScannedFile $scanned): Result
    {
        $read = $this->mediaFileRepository->findReplacedFileByEdgeHashAndSize((string) $scanned->edgeHash, $scanned->fileSize);
        if ($read->isFailure() || $read->getValue() === null) {
            return $read->isFailure() ? $read : Result::success();
        }
        /** @var array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string} $row */
        $row = $read->getValue();

        return $row['file_path'] === $scanned->filePath || !self::isToldByItsBytes($scanned, $row)
            ? Result::success()
            : Result::successWithArray([...$row, 'replaced' => true]);
    }

    /**
     * Whether the bytes of a file tell that it is the file of `$row` though another file is at the row's
     * path now. They do for a video or audio file. The same poster or text lies beside many titles, so a
     * side file is told by its bytes only inside the title it was in.
     *
     * @param array{file_path: string, title_path?: string} $row
     */
    private static function isToldByItsBytes(ScannedFile $scanned, array $row): bool
    {
        return FileTypeService::isPrimaryMediaExtension($scanned->fileExtension) || ($row['title_path'] ?? '') === $scanned->titlePath;
    }

    /**
     * Which same-signature live row is the source this file moved from, when one is.
     *
     * A signature identifies content rather than a file, so several live rows can carry it. The
     * one that moved is the one no longer on disk, because a candidate still sitting at its own
     * path is a second copy and adopting its identity would hand this file another title's
     * item.
     *
     * A path that still opens can hold another file, as after two files swapped their names or a new
     * file took the old name, and the candidate is gone from it then, see {@see holdsTheFileOf()}.
     *
     * The scan walks the candidates oldest first and takes the first vanished one. Taking only
     * the first candidate, which a single-row lookup gives, lets one surviving copy mask every
     * sibling behind it: a real move degrades to a new file, and because the masking row is
     * chosen by index order rather than by evidence, a genuinely new file can instead adopt the
     * identity of an unrelated copy that was deleted. Oldest first also pairs a folder of
     * identical files with its sources one to one, because each match soft-deletes the row it
     * claimed and removes it from the next file's candidates.
     *
     * Every candidate still present on disk gives null, so the file is a copy and is registered
     * as new. That is the conservative direction, because media identity is durable and a
     * missed move costs a mediainfo re-extraction where a wrong one moves a file between
     * titles.
     *
     * A candidate whose stored spelling is gone though its path still opens is the exception, and
     * {@see isGoneAsStored()} states it.
     *
     * @param  list<array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}> $candidates
     * @return array{media_file_id: int, file_path: string, title_path?: string, media_item_id?: int, edge_hash?: string, replaced?: bool}|null
     */
    private function selectVanishedSource(array $candidates, ScannedFile $scanned): ?array
    {
        $filePath = $scanned->filePath;
        // The same path is not a move. It is this file's own row, whose bytes a new modified time did
        // not change, or one findLiveFileByPath() could not see, and it is handed back untouched so
        // getDeleteReason() classifies it as processed.
        $own = array_find($candidates, static fn(array $candidate): bool => $candidate['file_path'] === $filePath);
        if ($own !== null) {
            return $own;
        }
        $stillPresent = [];

        foreach ($candidates as $candidate) {

            // A link still in place is still present, even when its target has gone. Its row is
            // the link's own, and a file that moved is never the link that pointed at it.
            if (!self::holdsAnEntry($candidate['file_path'])) {
                if ($stillPresent !== []) {
                    // The breadcrumb for the case this method exists for, where the row that
                    // answered first was a live copy and the real source was behind it.
                    $this->logger->debug(sprintf(
                        'Signature source found past %s live copy/copies: "%s"',
                        CountFormatter::format(count($stillPresent)),
                        LogText::path($candidate['file_path']),
                    ), LogChannel::LIBRARY_SCAN);
                }

                return $candidate;
            }

            if ($this->isGoneAsStored($candidate['file_path'], $filePath) || (self::isToldByItsBytes($scanned, $candidate) && !$this->holdsTheFileOf($candidate, $scanned))) {
                return $candidate;
            }

            $stillPresent[] = $candidate['file_path'];
        }

        // Info, because a copy registered as new is the conservative outcome working.
        if ($stillPresent !== []) {
            $this->logger->debug(sprintf(
                'Ambiguous signature match skipped: source still exists (%s, first="%s") new="%s"',
                CountFormatter::withNoun(count($stillPresent), 'candidate', 'candidates'),
                $stillPresent[0],
                LogText::path($filePath),
            ), LogChannel::LIBRARY_SCAN);
        }

        return null;
    }

    /**
     * Whether a path still names something on disk, a dangling link included.
     *
     * `file_exists()` follows a link, so it answers no for a link whose target is gone. A
     * tracked link then read as a vanished source, and a moved file with its target's
     * signature took the link's row while its own source was marked missing.
     */
    private static function holdsAnEntry(string $path): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);

        return file_exists($phpPath) || is_link($phpPath);
    }

    /**
     * Whether the file at a candidate's path is still the one its row describes, which has the size and
     * the edge hash of the scanned file. The bytes are read only where the size is the same and the
     * modified time is not, and a file that cannot be read counts as the same one.
     *
     * @param array<string, mixed> $candidate
     */
    private function holdsTheFileOf(array $candidate, ScannedFile $scanned): bool
    {
        $path = Cast::toString($candidate['file_path'] ?? null);
        $phpPath = WindowsLongPath::forPhp($path);
        $size = @filesize($phpPath);
        if ($size === false || !is_file($phpPath)) {
            return true;
        }
        if ($size !== $scanned->fileSize || @filemtime($phpPath) === Cast::toInt($candidate['file_mtime'] ?? null)) {
            return $size === $scanned->fileSize;
        }
        $hash = $this->edgeHashProcessor->calculate($path);

        return $hash->isFailure() || $scanned->edgeHash === null || hash_equals($scanned->edgeHash, $hash->getValue());
    }

    /**
     * Whether a candidate that still answers `file_exists()` is gone as the library spells it,
     * which makes it this file's source rather than a live copy.
     *
     * A case-only rename defeats the surviving-copy test. The old spelling still answers yes on a
     * filesystem that folds case, so the source reads as a live copy, and the new spelling
     * matches no stored path byte for byte, so the walk reports a new file. The app's rename
     * task, its version-tag bump and its sidecar renaming produce exactly this pair. A folder
     * renamed by case while two of its files swap names does too, though the two paths differ by
     * more than case: the old spelling of one opens the other file.
     *
     * A directory answers the question, not the operating system, so nothing here asks
     * `HostPlatform`. The listing is asked at the first component whose bytes differ. A folding
     * mount lists only the spelling that component now carries, so the old one is gone. A
     * case-sensitive mount lists both, including both names of a hardlinked pair, and a folder
     * that exists in its own right is listed, so those stay copies and the scanned file
     * registers as new.
     */
    private function isGoneAsStored(string $candidatePath, string $filePath): bool
    {
        return $this->directoryNames->omits($candidatePath, $filePath);
    }

    private function getDeleteReason(string $oldPath, string $newPath): string
    {
        if ($oldPath === $newPath) {
            return 'processed';
        }

        return PathNormalizer::sameFolder($oldPath, $newPath) ? 'renamed' : 'moved';
    }

    private function extractFileExtension(string $filename): string
    {
        $lastDotPosition = strrpos($filename, '.');
        if ($lastDotPosition === false || $lastDotPosition === 0 || $lastDotPosition === strlen($filename) - 1) {
            return '';
        }

        return strtolower(substr($filename, $lastDotPosition + 1));
    }
}
