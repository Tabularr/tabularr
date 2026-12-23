<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\UnicodeLower;

/**
 * The one place media-file bytes move.
 *
 * Every media move, copy, trash and install goes through here, so the ladder, the
 * verification and the retries are written once rather than once per task.
 * `FileTransferMustBeUsedRule` enforces it: `rename()` and `copy()` are not callable in
 * `App\` outside a named allowlist of non-media callers.
 *
 * The ladder:
 *
 * 1. Decide the device first, through {@see DeviceIdentity}. PHP's `rename()` hides
 *    `EXDEV` behind its own unverified copy, so by the time it answers the bytes have
 *    moved with nothing checking them.
 * 2. Same device renames. The hop is atomic, moves no bytes, and its own outcome is the
 *    verification. An undetermined device counts as a different one, because the copy
 *    path is correct everywhere and only slower.
 * 3. A different device streams a copy into the destination folder's
 *    {@see TempDirectoryNames::OUTPUT} directory, then flushes, fsyncs, closes, verifies,
 *    renames the staging file onto the real name, and unlinks the source last. The real
 *    name never exists as a partial file, so the watcher, Plex and the *arrs never index
 *    a half-written one.
 * 4. A failed copy retries from the beginning,
 *    {@see SettingsRegistry::TRANSFER_RETRY_ATTEMPTS} times with a rising backoff. No
 *    space and permission denied are not retried, because a retry cannot change them.
 *
 * Ahead of the ladder sits one question: may the app write here at all. {@see WritePolicy}
 * answers it for every path each hop touches, and a refusal returns before anything is
 * attempted, so the files are exactly as they were. It is the layer a caller cannot route
 * around, and the one that catches a destination no launch check could have seen
 * (docs/LIBRARY_ACCESS.md "The three layers"). A destination whose name is past 255 bytes is
 * refused at the same point, through {@see refuseOverlongName()}.
 *
 * Every PHP file call here takes its path through {@see WindowsLongPath::forPhp()}, which is
 * the spelling the scan opens a Windows share path past MAX_PATH in. The paths a caller
 * passes, the messages and the report keep the stored spelling. The staging file is longer
 * than its destination, so each call converts the path it opens rather than the caller's.
 *
 * What lands outside the data root takes the permissions its folder implies, through
 * {@see InheritedPermissions}: a folder made by {@see createDirectory()}, a file written by
 * {@see writeFile()}, a streamed copy, a file the app wrote and now places, and a file that
 * replaces another. A library file that is
 * only renamed keeps its own. A group or mode that cannot be set is named in the report and
 * never fails the hop.
 *
 * Windows refuses to take a file away while a program reads it, so right before each hop that
 * renames, replaces, or deletes a file or a folder the engine asks {@see OwnFileReaders} to end what
 * Tabularr itself reads it for, such as the conversion a player plays. It is asked here rather than
 * in each task because every move of the app passes through these few calls, and because a move that
 * was refused before them, or that a dry run only named, then ends nothing.
 *
 * The invariant: at no point are there two complete live copies under real names, and at
 * no point are there zero. A staging file is not a real name, and a source is the file of
 * record until its bytes are verified elsewhere. Every failure path below leaves the
 * source alone or removes what it created.
 *
 * The class is not final, for the same reason {@see DeviceIdentity} is not. A test whose
 * subject is one failed hop of a multi-hop sequence has no other way to say so, and
 * carving a seam into the callers instead is what this class exists to stop. Production
 * resolves the concrete class from the container, and nothing in `App\` extends it.
 */
class FileTransfer
{
    /** The ending of the temporary name a case-only rename passes through, see {@see caseRenameWaypointName()}. */
    private const string CASE_RENAME_ENDING = '.case-rename-in-progress';

    /** The verification digest. The bundled PHP has it, and it costs nothing next to the I/O. */
    private const string HASH_ALGORITHM = 'xxh128';

    /** How much of each file a comparison reads at a time. */
    private const int COMPARE_CHUNK_BYTES = 4 * 1024 * 1024;

    /** @var (callable(resource, string): (int|false))|null */
    private $chunkWriter;

    /** @var (callable(int): void)|null */
    private $sleeper;

    /**
     * Stands in for the client's answer about a path, so the cached entry a case-only
     * rename waits out can be reproduced on a filesystem that caches nothing.
     *
     * @var (callable(string): bool)|null
     */
    private $existenceProbe;

    /**
     * Stands in for the directory listing, so a share that reports a case-only rename as
     * done without performing it can be reproduced on a filesystem that performs it.
     *
     * @var (callable(string): bool)|null
     */
    private $listingProbe;

    /**
     * Stands in for the answer to "is this file really gone?", so a mount that has stopped
     * answering can be reproduced on a development host, where every path answers.
     *
     * @var (callable(string): bool)|null
     */
    private $absenceProbe;

    /** Names the share that holds a path, and whether it answers, for a failure on a share. */
    private readonly HoldingShare $holdingShare;
    private readonly NetworkShareLookup $shares;

    /** Whether a folder's disk has room for the bytes {@see writeFile()} and {@see rewriteInPlace()} write. */
    private readonly OutputRoom $outputRoom;

    /**
     * The closures are optional parameters, and `$config` is required.
     *
     * PHP-DI does not autowire an optional parameter, so production is always handed the
     * real `fwrite` and `sleep` below. The closures exist because a short write, a
     * mid-copy failure and a byte that flips between the source and the destination are
     * unreachable from a test holding two temp directories. A defaulted `$config` would
     * instead leave production reading the registry default while every test that passed
     * one explicitly still passed.
     *
     * @param (callable(resource, string): (int|false))|null $chunkWriter Writes one chunk; returns
     *                                                                   bytes written or false.
     * @param (callable(int): void)|null                     $sleeper     Waits out the retry backoff.
     * @param ?HoldingShare                                 $holdingShare The shares of this machine when null.
     * @param ?OutputRoom                                   $outputRoom  The disks' own free space when null.
     * @param ?OwnFileReaders                               $readers     Tabularr's own programs that read a file for a
     *                                                                   page, which the container always hands over.
     * @param ?MoveNotice                                   $moveNotice  Told of each move before the disk changes, which
     *                                                                   the container always hands over.
     */
    public function __construct(
        private readonly DeviceIdentity  $deviceIdentity,
        private readonly MonotonicClock  $clock,
        private readonly LoggerInterface $logger,
        private readonly Config          $config,
        private readonly TempFileRegistry $tempFiles,
        private readonly WritePolicy     $writePolicy,
        private readonly InheritedPermissions $inheritedPermissions,
        private readonly DirectoryMaker  $directoryMaker,
        ?callable                        $chunkWriter = null,
        ?callable                        $sleeper = null,
        ?callable                        $listingProbe = null,
        ?callable                        $existenceProbe = null,
        ?callable                        $absenceProbe = null,
        ?HoldingShare                    $holdingShare = null,
        ?NetworkShareLookup              $shares = null,
        ?OutputRoom                      $outputRoom = null,
        private readonly ?OwnFileReaders $readers = null,
        private readonly ?MoveNotice     $moveNotice = null,
    ) {
        $this->holdingShare = $holdingShare ?? new HoldingShare();
        $this->shares = $shares ?? new NetworkShareLookup();
        $this->outputRoom = $outputRoom ?? new OutputRoom();
        $this->chunkWriter = $chunkWriter;
        $this->sleeper = $sleeper;
        $this->listingProbe = $listingProbe;
        $this->existenceProbe = $existenceProbe;
        $this->absenceProbe = $absenceProbe;
    }

    /** Tells {@see MoveNotice} of a move that Sonarr or Radarr is about to make because a run asked for it. */
    public function announceMove(string $source, string $destination): void
    {
        $this->moveNotice?->beforeFileMove($source, $destination, byMediaManager: true);
    }

    /**
     * Tells {@see MoveNotice} of the files of a batch that a task is about to move, each from its path to the
     * one it gets, before the first of them moves. {@see move()} still tells it of each one as it moves.
     *
     * @param list<array{string, string}> $moves
     */
    public function announceMovesAhead(array $moves): void
    {
        if ($moves !== []) {
            $this->moveNotice?->beforeFileMovesAhead($moves);
        }
    }

    /**
     * Move one file: afterwards the source does not exist, the destination is complete,
     * or the `Result` says why neither happened.
     *
     * @return Result<TransferReport>
     */
    public function move(string $source, string $destination, TransferOptions $options): Result
    {
        // Both ends, because a move takes the source away as well as putting bytes down.
        $refusal = $this->refuseUnwritable($options, $source, $destination) ?? $this->refuseOverlongName($options, $destination)
            ?? $this->refuseNfoOverwrite($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->moveNotice?->beforeFileMove($source, $destination);

        return $this->transfer(
            $source,
            $destination,
            $options,
            unlinkSource: true,
            allowRename: true,
            replaced: $this->replacedState($destination, $options),
        );
    }

    /**
     * Copy one file: afterwards the source is untouched and the destination is complete,
     * or the `Result` says why.
     *
     * @return Result<TransferReport>
     */
    public function copy(string $source, string $destination, TransferOptions $options): Result
    {
        // The destination alone. A copy reads the source and leaves it exactly as it was,
        // and reading a read-only library is the whole point of the setting.
        $refusal = $this->refuseUnwritable($options, $destination) ?? $this->refuseOverlongName($options, $destination)
            ?? $this->refuseNfoOverwrite($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->moveNotice?->beforeFileMove(null, $destination);

        return $this->transfer(
            $source,
            $destination,
            $options,
            unlinkSource: false,
            allowRename: false,
            replaced: $this->replacedState($destination, $options),
        );
    }

    /**
     * Copy one file ahead of its move, when the move would be a copy. A move to the same disk is
     * a rename, which takes a moment, so nothing is copied and the value is false.
     *
     * {@see finishMove()} then removes the source, so this asks the write policy about both ends.
     * The copy keeps the source's time, and the caller deletes a copy it does not finish.
     *
     * @return Result<bool>
     */
    public function copyAhead(string $source, string $destination, TransferOptions $options): Result
    {
        $refusal = $this->refuseUnwritable($options, $source, $destination) ?? $this->refuseNfoOverwrite($options, $destination);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if (is_link(WindowsLongPath::forPhp($source)) || $this->deviceIdentity->sameDevice($source, dirname($destination)) === true) {
            return Result::successWithBool(false, 'The move is a rename.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $readOnly = $this->refuseReadOnlyAttribute($options, $source);
        if ($readOnly !== null) {
            return $readOnly;
        }
        $this->moveNotice?->beforeFileMove($source, $destination);
        $copied = $this->copy($source, $destination, $options->preservingMtime());

        return $copied->isFailure() ? $copied : Result::successWithBool(true, 'Copied ahead of the move.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Remove the source of a copy {@see copyAhead()} made, and date the copy to now, as a file an
     * install trashes is. A source that is not the one copied, by {@see FileStamp}, stays, and so
     * does one whose copy will not sync. One that is already gone has nothing left to remove.
     *
     * @return Result<null>
     */
    public function finishMove(string $source, string $destination, FileStamp $copied, TransferOptions $options): Result
    {
        $refusal = $this->refuseUnwritable($options, $source, $destination);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $this->moveNotice?->beforeFileMove($source, $destination);
        $phpSource = WindowsLongPath::forPhp($source);
        if (FileStamp::ofWithoutEdges($destination)?->size !== $copied->size) {
            return Result::fileSystemFailure(sprintf('%s: the copy at %s is not complete.', LogText::name($options->label), $destination))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $now = FileStamp::of($source);
        if ($now !== null) {
            $change = $copied->changeIn($now);
            if ($change !== '') {
                return Result::fileSystemFailure(sprintf('%s: %s changed after it was copied to %s: %s.', LogText::name($options->label), $source, $destination, $change))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $unsynced = $this->syncPlaced($destination);
            if ($unsynced !== null) {
                return Result::fileSystemFailure(sprintf('%s: the copy at %s could not be synced to disk (%s), so %s stays.', LogText::name($options->label), $destination, $unsynced, $source))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $this->readers?->letGoOf($source);
            error_clear_last();
            if (!@unlink($phpSource) && FileStamp::ofWithoutEdges($source) !== null) {
                return Result::fileSystemFailure(sprintf('%s: copied %s to %s but could not remove the source (%s).', LogText::name($options->label), $source, $destination, $this->lastErrorMessage()))
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $this->setModifiedTime($destination, time());

        return Result::success('Move finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a move of `$source` to `$destination` stopped after its copy took the name, as a
     * process that ended between the copy and the delete of the source leaves it. The
     * destination is then a regular file with the source's size and modified time and the same
     * bytes, so only a move that keeps the time is found. A link at either end is no such move.
     *
     * The two paths must be two files, because {@see finishStoppedMove()} deletes the source. A
     * move leaves a copy only between two devices, so two names on one device are never its two
     * ends, and they can be one file under two spellings: a share mounted from Linux numbers a
     * file afresh under each letter case of its folder. A filesystem that numbers no files cannot
     * say two files either, so there nothing is found and the name counts as taken.
     */
    public function isStoppedMove(string $source, string $destination): bool
    {
        if (is_link(WindowsLongPath::forPhp($source)) || is_link(WindowsLongPath::forPhp($destination))) {
            return false;
        }
        if ($this->deviceIdentity->sameDevice($source, dirname($destination)) === true) {
            return false;
        }
        $from = FileStamp::of($source);
        $to = FileStamp::of($destination);
        if ($from === null || $to === null || $from->size !== $to->size || $from->mtime !== $to->mtime
            || $from->identity === null || $to->identity === null || $from->identity === $to->identity) {
            return false;
        }

        return $this->holdSameBytes($source, $destination);
    }

    /**
     * Finishes a move {@see isStoppedMove()} found: the copy at the destination is synced, and
     * the source is removed while it is still the file that was compared. Anything else leaves
     * both files as they are.
     *
     * @return Result<null>
     */
    public function finishStoppedMove(string $source, string $destination, TransferOptions $options): Result
    {
        $refusal = $this->refuseUnwritable($options, $source, $destination);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $this->moveNotice?->beforeFileMove($source, $destination);
        // A run that ended while this method gave the source another name can leave the share showing the
        // old one too, so the source takes its name back before anything is compared.
        if (!$this->isThere($source)) {
            $putBack = $this->putBackSetAsideSource($source, $options);
            if ($putBack->isFailure()) {
                return Result::fileSystemFailure($putBack->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }
        $compared = FileStamp::of($source);
        if ($compared === null || !$this->isStoppedMove($source, $destination)) {
            return Result::fileSystemFailure(sprintf('%s: %s does not hold the bytes of %s, so both stay.', LogText::name($options->label), $destination, $source))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $unsynced = $this->syncPlaced($destination);
        if ($unsynced !== null) {
            return Result::fileSystemFailure(sprintf('%s: the copy at %s could not be synced to disk (%s), so %s stays.', LogText::name($options->label), $destination, $unsynced, $source))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!$compared->matches(FileStamp::of($source))) {
            return Result::fileSystemFailure(sprintf('%s: %s changed while it was compared, so both stay.', LogText::name($options->label), $source))
                ->withCategory(LogCategory::forClass(self::class));
        }
        // No file number rules out one file under two names on every share, so the source gives
        // up its name first. A copy that still opens afterwards is another file, and a copy that
        // went with the name was the source itself, which then takes its name back.
        $aside = dirname($source) . '/' . TempDirectoryNames::moveFinishingName(basename($source));
        // Recorded before the rename and for the copy, so that a process that ends before the
        // delete leaves a row from which the sweep can ask whether that copy is whole.
        $this->rememberStaging($aside, $destination);
        $this->readers?->letGoOf($source);
        error_clear_last();
        if (!@rename(WindowsLongPath::forPhp($source), WindowsLongPath::forPhp($aside))) {
            $this->forgetStaging($aside);

            return Result::fileSystemFailure(sprintf('%s: could not remove %s, whose copy is at %s (%s).', LogText::name($options->label), $source, $destination, $this->lastErrorMessage()))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!$this->opensWithSize($destination, $compared->size)) {
            $back = @rename(WindowsLongPath::forPhp($aside), WindowsLongPath::forPhp($source));
            if ($back) {
                $this->forgetStaging($aside);
            }

            return Result::fileSystemFailure(sprintf(
                '%s: %s and %s are one file under two names, so nothing was removed.%s',
                LogText::name($options->label),
                $source,
                $destination,
                $back ? '' : ' The file is at ' . $aside . ' now, because it could not take its name back.',
            ))->withCategory(LogCategory::forClass(self::class));
        }
        error_clear_last();
        if (!$this->removeSource($aside) && !$this->isReallyGone($aside)) {
            $why = $this->lastErrorMessage();
            $back = @rename(WindowsLongPath::forPhp($aside), WindowsLongPath::forPhp($source));
            if ($back) {
                $this->forgetStaging($aside);
            }

            return Result::fileSystemFailure(sprintf('%s: could not remove %s, whose copy is at %s (%s).', LogText::name($options->label), $back ? $source : $aside, $destination, $why))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->forgetStaging($aside);
        // A process that ended right after its copy took the name left the staging name as a
        // second name of the copy, which goes now that the move is finished.
        $stagingDirectory = TempDirectoryNames::outputTempDirectoryFor(dirname($destination));
        $this->removeAbandonedStaging($source, $stagingDirectory);
        $this->pruneStagingDirectory($stagingDirectory);
        $this->logger->notice(sprintf('%s: finished the move of %s to %s, which an earlier run stopped after its copy.', LogText::name($options->label), $source, $destination), LogCategory::forClass(self::class));

        return Result::success('Stopped move finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives `$source` its name back when {@see finishStoppedMove()} set it aside and its process
     * ended before the delete, so that the file is whole under the name its row has and the caller
     * goes on as if that finish had never begun: a copy that is still at the destination is found by
     * {@see isStoppedMove()} and finished, and without one the file is moved from the start.
     *
     * Nothing is put back while `$source` is there, because the file under that name is then the
     * newer one. Two set-aside copies of one name both stay, because nothing says which of them a
     * person would keep, and the failure names both.
     *
     * @return Result<bool> Whether a name was put back.
     */
    public function putBackSetAsideSource(string $source, TransferOptions $options): Result
    {
        $phpSource = WindowsLongPath::forPhp($source);
        clearstatcache(true, $phpSource);
        if (file_exists($phpSource) || is_link($phpSource)) {
            return Result::successWithBool(false, 'The source has its name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $folder = dirname($source);
        $asides = [];
        foreach (@FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [] as $entry) {
            if (TempDirectoryNames::isMoveFinishingNameOf($entry, basename($source)) && is_file(WindowsLongPath::forPhp($folder . '/' . $entry))) {
                $asides[] = $folder . '/' . $entry;
            }
        }
        if ($asides === []) {
            return Result::successWithBool(false, 'No move of the source was left unfinished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (count($asides) > 1) {
            return Result::fileSystemFailure(sprintf(
                '%s: %s is gone, and its folder holds more than one copy that a stopped move set aside: %s. All of them stay, so compare them and give the one to keep the name %s.',
                LogText::name($options->label),
                $source,
                implode(', ', $asides),
                basename($source),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = $this->refuseUnwritable($options, $source, $asides[0]);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $putBack = $this->giveNameBack($asides[0], $source);
        if ($putBack !== null) {
            return Result::fileSystemFailure(sprintf('%s: %s, which a stopped move set aside, could not take the name %s back (%s).', LogText::name($options->label), $asides[0], basename($source), $putBack))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->notice(sprintf('%s: %s has its name back, which an earlier run set aside as %s and stopped before it removed it.', LogText::name($options->label), $source, basename($asides[0])), LogCategory::forClass(self::class));

        return Result::successWithBool(true, 'The source has its name back.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Settles a source that {@see finishStoppedMove()} set aside as `$aside` and never removed,
     * for the sweep of abandoned temp files, which knows `$copy` from the ledger and has no run
     * that will come back for the file.
     *
     * The file at `$aside` is a whole copy of a person's file, so it is removed only when `$copy`
     * opens under its own name with the same size and the same bytes, read to the end. Any other
     * copy, and none, gives the file its old name back when that name is free. A file whose old
     * name is taken, or whose name was cut to fit and no longer holds the old one, stays as it is
     * and the failure names it.
     *
     * @return Result<bool> True when the set-aside file was removed, false when it has its name back or was already gone.
     */
    public function settleSetAsideSource(string $aside, string $copy, TransferOptions $options): Result
    {
        $phpAside = WindowsLongPath::forPhp($aside);
        clearstatcache(true, $phpAside);
        if (!is_file($phpAside) || is_link($phpAside)) {
            return $this->isReallyGone($aside)
                ? Result::successWithBool(false, 'The set-aside source is gone.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
                : Result::fileSystemFailure(sprintf('%s: the folder of %s does not answer, so it stays.', LogText::name($options->label), $aside))->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = $this->refuseUnwritable($options, $aside);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $stamp = FileStamp::of($aside);
        $whole = $copy !== '' && $stamp !== null && $stamp->size > 0
            && !is_link(WindowsLongPath::forPhp($copy))
            && $this->opensWithSize($copy, $stamp->size)
            && $this->holdSameBytes($aside, $copy);
        if ($whole && $this->syncPlaced($copy) === null && $stamp->matches(FileStamp::of($aside))) {
            error_clear_last();
            if (!$this->removeSource($aside) && !$this->isReallyGone($aside)) {
                return Result::fileSystemFailure(sprintf('%s: could not remove %s, whose copy is at %s (%s).', LogText::name($options->label), $aside, $copy, $this->lastErrorMessage()))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $this->forgetStaging($aside);
            $this->logger->notice(sprintf('%s: removed %s, which a stopped move left beside its whole copy at %s.', LogText::name($options->label), $aside, $copy), LogCategory::forClass(self::class));

            return Result::successWithBool(true, 'The set-aside source was removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $name = TempDirectoryNames::nameBeforeMoveFinishing(basename($aside));
        $putBack = $name === null ? 'its name was cut to fit and no longer holds the old one' : $this->giveNameBack($aside, dirname($aside) . '/' . $name);
        if ($putBack !== null) {
            return Result::fileSystemFailure(sprintf(
                '%s: %s is a file that a stopped move set aside, and no whole copy of it is at %s. It could not take its old name back (%s), so it stays under this name.',
                LogText::name($options->label),
                $aside,
                $copy === '' ? 'the place it was moved to' : $copy,
                $putBack,
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $this->logger->notice(sprintf('%s: %s has its name back, because a stopped move set it aside as %s and left no whole copy of it at %s.', LogText::name($options->label), LogText::path(dirname($aside) . '/' . $name), basename($aside), $copy), LogCategory::forClass(self::class));

        return Result::successWithBool(false, 'The set-aside source has its name back.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Renames a set-aside source to the name it had, only while that name is free, and returns
     * why it could not, or null. A link is the step that cannot replace a file that arrives at
     * the name meanwhile, and where a filesystem makes no links the name is asked right before
     * the rename.
     */
    private function giveNameBack(string $aside, string $name): ?string
    {
        $placed = $this->placeWithoutReplacing($aside, $name);
        if ($placed === null) {
            $this->forgetStaging($aside);
        }

        return $placed;
    }

    /**
     * Whether a file opens at `$path` now and holds `$size` bytes. An open asks the server, where a
     * question about the path can be answered from what a share's client remembers.
     */
    private function opensWithSize(string $path, int $size): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $handle = @fopen($phpPath, 'rb');
        if ($handle === false) {
            return false;
        }
        $stamp = FileStamp::ofHandle($handle);
        fclose($handle);

        return $stamp !== null && $stamp->size === $size;
    }

    /** Whether two files hold the same bytes, read side by side. A file that cannot be read says no. */
    private function holdSameBytes(string $first, string $second): bool
    {
        $a = @fopen(WindowsLongPath::forPhp($first), 'rb');
        $b = @fopen(WindowsLongPath::forPhp($second), 'rb');
        try {
            if ($a === false || $b === false) {
                return false;
            }
            while (true) {
                $chunkA = @fread($a, self::COMPARE_CHUNK_BYTES);
                $chunkB = @fread($b, self::COMPARE_CHUNK_BYTES);
                if ($chunkA === false || $chunkB === false || $chunkA !== $chunkB) {
                    return false;
                }
                if ($chunkA === '') {
                    return feof($a) && feof($b);
                }
            }
        } finally {
            if ($a !== false) {
                fclose($a);
            }
            if ($b !== false) {
                fclose($b);
            }
        }
    }

    /** Sets an existing file's modified time, and says whether it took it. */
    public function setModifiedTime(string $path, int $mtime): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);
        $set = is_file($phpPath) && @touch($phpPath, $mtime);
        clearstatcache(true, $phpPath);

        return $set;
    }

    /**
     * A same-device rename and nothing else. A different device is a failure here, not a
     * fallback to a copy.
     *
     * The callers are the renames that must not become copies: the version-tag bump, a
     * sidecar rename, the in-place-edit rename. Each renames a file to a sibling name in
     * its own directory, so a cross-device answer means the caller computed a destination
     * it did not intend.
     *
     * A case-only rename is the common case here rather than an edge one. On a
     * case-insensitive filesystem the destination already exists and the source still
     * exists afterwards, because both spellings name one file. See {@see guardOperands()}
     * and {@see finishRename()}.
     *
     * @return Result<TransferReport>
     */
    public function rename(string $source, string $destination): Result
    {
        $options = TransferOptions::labeled('rename');
        $startedAt = $this->clock->now();

        // Both ends, as for a move. A rename removes one name and creates another.
        $refusal = $this->refuseUnwritable($options, $source, $destination) ?? $this->refuseOverlongName($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }

        $guard = $this->guardOperands($source, $destination, $options);
        if ($guard !== null) {
            return $guard;
        }
        $this->moveNotice?->beforeFileMove($source, $destination);

        $sameDevice = $this->deviceIdentity->sameDevice($source, dirname($destination));
        if ($sameDevice === false) {
            return Result::fileSystemFailure(sprintf(
                'Refusing to rename %s to %s: they are on different filesystems, and this caller '
                . 'asked for a rename precisely because a silent copy would be the bug.',
                $source,
                $destination,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return $this->finishRename($source, $destination, $options, $sameDevice, $startedAt, null);
    }

    /**
     * Moves a symbolic link or a Windows junction itself, its name and not what it points to,
     * by a same-device rename.
     *
     * The link keeps its target text, so the caller decides whether that text reaches the
     * right file from the new folder. A different device is a failure, because a copy would
     * replace the link with the bytes of what it points to.
     *
     * @return Result<TransferReport>
     */
    public function moveLink(string $link, string $destination): Result
    {
        $options = TransferOptions::labeled('move-link');
        $startedAt = $this->clock->now();

        $refusal = $this->refuseUnwritable($options, $link, $destination) ?? $this->refuseOverlongName($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->moveNotice?->beforeFileMove($link, $destination);
        if (!FilesystemLink::isLink($link)) {
            return Result::fileNotFoundFailure(LogText::name($options->label) . ': source is not a symbolic link: ' . $link)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_dir(WindowsLongPath::forPhp(dirname($destination)))) {
            return Result::fileSystemFailure(LogText::name($options->label) . ': destination folder does not exist: ' . LogText::path(dirname($destination)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ((file_exists(WindowsLongPath::forPhp($destination)) || FilesystemLink::isLink($destination)) && !$this->sameFileUnderAnotherCase($link, $destination)) {
            return Result::fileSystemFailure(LogText::name($options->label) . ': destination already exists: ' . $destination)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $sameDevice = $this->deviceIdentity->sameDevice($link, dirname($destination));
        if ($sameDevice !== true) {
            return Result::fileSystemFailure(sprintf(
                '%s: %s and %s are not on one filesystem, and a link moves only by a rename.',
                LogText::name($options->label),
                LogText::path($link),
                LogText::path(dirname($destination)),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        error_clear_last();
        if (!@rename(WindowsLongPath::forPhp($link), WindowsLongPath::forPhp($destination))) {
            return Result::fileSystemFailure(sprintf(
                '%s: rename failed: %s to %s (%s).',
                LogText::name($options->label),
                $link,
                $destination,
                $this->lastErrorMessage(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        clearstatcache(true, WindowsLongPath::forPhp($link));
        clearstatcache(true, WindowsLongPath::forPhp($destination));
        if (!FilesystemLink::isLink($destination) || FilesystemLink::isLink($link)) {
            return Result::fileSystemFailure(sprintf(
                '%s: rename reported success but the filesystem disagrees: %s to %s.',
                LogText::name($options->label),
                $link,
                $destination,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return $this->report(
            new TransferReport(TransferMethod::Rename, 0, 1, TransferVerification::None, $this->elapsedMs($startedAt), true, $options->label, ''),
            $link,
            $destination,
        );
    }

    /**
     * Whether {@see renameFolder()} can take `$folder` into `$destinationDirectory`, because both are
     * on one device. A destination that does not exist yet is asked by the nearest folder above it
     * that does, which is where the move would create it, and a device that no rung can tell is a
     * no, because a folder is only ever renamed.
     */
    public function mayRenameFolderInto(string $folder, string $destinationDirectory): bool
    {
        $existing = PathNormalizer::normalize($destinationDirectory);
        while (!is_dir(WindowsLongPath::forPhp($existing)) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }

        return is_dir(WindowsLongPath::forPhp($existing)) && $this->deviceIdentity->sameDevice(PathNormalizer::normalize($folder), $existing) === true;
    }

    /**
     * Renames a folder with everything in it, on one device. A link to a folder is refused, and so is
     * another device, because a copy of a folder that is stopped halfway leaves two parts of it.
     *
     * @return Result<TransferReport>
     */
    public function renameFolder(string $folder, string $destination): Result
    {
        $options = TransferOptions::labeled('rename-folder');
        $startedAt = $this->clock->now();

        $refusal = $this->refuseUnwritable($options, $folder, $destination) ?? $this->refuseOverlongName($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->moveNotice?->beforeFolderMove($folder, $destination);
        if (FilesystemLink::isLink($folder) || !is_dir(WindowsLongPath::forPhp($folder))) {
            return Result::fileNotFoundFailure(LogText::name($options->label) . ': source is not a folder: ' . LogText::path($folder))->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_dir(WindowsLongPath::forPhp(dirname($destination)))) {
            return Result::fileSystemFailure(LogText::name($options->label) . ': destination folder does not exist: ' . LogText::path(dirname($destination)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ((file_exists(WindowsLongPath::forPhp($destination)) || FilesystemLink::isLink($destination)) && !$this->sameFileUnderAnotherCase($folder, $destination)) {
            return Result::fileSystemFailure(LogText::name($options->label) . ': destination already exists: ' . $destination)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->deviceIdentity->sameDevice($folder, dirname($destination)) === false) {
            return Result::fileSystemFailure(sprintf('%s: %s and %s are on different filesystems, and a folder is only renamed.', LogText::name($options->label), LogText::path($folder), LogText::path(dirname($destination))))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $this->readers?->letGoOf($folder);
        error_clear_last();
        if (!@rename(WindowsLongPath::forPhp($folder), WindowsLongPath::forPhp($destination))) {
            return Result::fileSystemFailure(sprintf('%s: rename failed: %s to %s (%s).', LogText::name($options->label), LogText::path($folder), $destination, $this->lastErrorMessage()))
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (self::isCaseOnlyRename($folder, $destination) && !$this->listingShows($destination)) {
            $stuck = $this->renameThroughAWaypoint($folder, $destination, $options);
            if ($stuck !== null) {
                return $stuck;
            }
        }
        clearstatcache(true, WindowsLongPath::forPhp($folder));
        clearstatcache(true, WindowsLongPath::forPhp($destination));
        if (!is_dir(WindowsLongPath::forPhp($destination))) {
            return Result::fileSystemFailure(sprintf('%s: rename reported success but the filesystem disagrees: %s to %s.', LogText::name($options->label), LogText::path($folder), $destination))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->report(
            new TransferReport(TransferMethod::Rename, 0, 1, TransferVerification::None, $this->elapsedMs($startedAt), true, $options->label, ''),
            $folder,
            $destination,
        );
    }

    /**
     * Creates a folder and any missing parents above it.
     *
     * Each folder it creates outside the data root takes its parent's group and mode, as
     * {@see InheritedPermissions} describes. A folder that already exists is left as it is,
     * and losing a race with another creator is not a failure. A group or mode that could not
     * be set is a notice line and part of the success message, never a failure. A refusal
     * names `$what`, the folder and what the system said.
     *
     * The value is the folders it created, parents first, so a caller whose work then fails
     * can remove those and only those.
     *
     * @return Result<list<string>>
     */
    public function createDirectory(string $directory, string $what = 'folder'): Result
    {
        if ($directory === '' || is_dir(WindowsLongPath::forPhp($directory))) {
            // A folder a file waits in that an older version made has no `.ignore` file yet, which
            // it gets before the next file goes in, where Tabularr may write.
            if (WaitingFolders::isWaitingFolder($directory) && $this->refuseUnwritable(TransferOptions::labeled('Could not mark the ' . $what), $directory) === null) {
                $this->markWaitingFolder($directory);
            }

            return Result::successWithArray([], 'The folder exists.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $refusal = $this->refuseUnwritable(TransferOptions::labeled('Could not create the ' . $what), $directory);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage(), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $missing = $this->missingFolders($directory);
        $overlong = $this->refuseOverlongName(TransferOptions::labeled('No folder was made'), ...$missing);
        if ($overlong !== null) {
            return Result::fileSystemFailure('Could not create the ' . $what . ' ' . LogText::path($directory) . '. ' . $overlong->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $refused = $this->directoryMaker->refusal($directory);
        if ($refused !== '') {
            $technical = 'Could not create the ' . $what . ' ' . $directory . ', because ' . $refused . '.';
            // A folder that already exists on a share whose server stopped does not open either,
            // so a move to that share fails here for every file after the one it was copying.
            // Windows says only "Invalid argument" then, so a failure in other words asks the share.
            $lostShare = PathReachability::isLostShareError($refused);
            $share = $lostShare ? $this->holdingShare->nameOf($directory) : $this->holdingShare->notAnswering($directory);
            if ($lostShare || $share !== '') {
                $sentence = $share === ''
                    ? sprintf('The share that holds %s stopped answering, so the %s could not be opened or created there. ', $directory, $what)
                    : sprintf('The share %s does not answer, so the %s %s could not be opened or created on it. ', $share, $what, $directory);

                return Result::fileSystemFailure(
                    $sentence . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, then run the task again.'
                    . "\n" . $technical,
                )->withFailureReason(TransferFailure::ShareStoppedAnswering)->withCategory(LogCategory::forClass(self::class));
            }

            return Result::fileSystemFailure($technical)->withCategory(LogCategory::forClass(self::class));
        }

        $notes = [];
        foreach ($missing as $folder) {
            $note = $this->inheritedPermissions->settleNewFolder($folder);
            if ($note !== '') {
                $notes[] = $note;
            }
            // A folder a file waits in gets its `.ignore` file before any file goes in.
            $this->markWaitingFolder($folder);
        }

        if ($notes === []) {
            return Result::successWithArray($missing, 'Created ' . LogText::path($directory) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $message = 'Created ' . LogText::path($directory) . '. ' . implode(' ', $notes);
        $this->logger->notice($message, LogCategory::forClass(self::class));

        return Result::successWithArray($missing, $message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes folders {@see createDirectory()} made, deepest first, and returns the ones it
     * removed.
     *
     * A folder that holds anything stays, because `rmdir()` refuses it, so a folder another
     * file reached in the meantime is never taken. A folder a file waits in that holds only its
     * `.ignore` file counts as empty, as {@see removeEmptyWaitingFolder()} says.
     * A symbolic link or junction stays even when its target is empty.
     *
     * @param list<string> $folders Folders {@see createDirectory()} returned, from one call or several.
     * @return list<string>
     */
    public function removeCreatedFolders(array $folders): array
    {
        $deepestFirst = array_values(array_unique($folders));
        usort(
            $deepestFirst,
            static fn(string $a, string $b): int => substr_count(strtr($b, '\\', '/'), '/') <=> substr_count(strtr($a, '\\', '/'), '/'),
        );

        $removed = [];
        foreach ($deepestFirst as $folder) {
            if (FilesystemLink::isLink($folder)) {
                continue;
            }
            if (WaitingFolders::isWaitingFolder($folder) ? $this->removeEmptyWaitingFolder($folder) : @rmdir(WindowsLongPath::forPhp($folder))) {
                $removed[] = $folder;
            }
        }

        return $removed;
    }

    /**
     * Writes bytes the app produced to `$destination`, through a staging file in the folder's
     * `.tmp/` that is flushed, synced and renamed into place.
     *
     * The real name never holds a partial file. The file takes the permissions its folder
     * implies, or the mode and group of the file it replaces when the options overwrite one, as
     * {@see InheritedPermissions} describes. An existing destination is a failure unless the
     * options say to overwrite it, and so is a disk without the room {@see OutputRoom} asks for the
     * bytes, which is checked before anything is written.
     *
     * @return Result<TransferReport>
     */
    public function writeFile(string $destination, string $contents, TransferOptions $options): Result
    {
        $startedAt = $this->clock->now();

        $refusal = $this->refuseUnwritable($options, $destination) ?? $this->refuseOverlongName($options, $destination)
            ?? $this->refuseNfoChange($options, $destination);
        if ($refusal !== null) {
            return $refusal;
        }

        $directory = dirname($destination);
        if (!is_dir(WindowsLongPath::forPhp($directory))) {
            return Result::fileSystemFailure(
                LogText::name($options->label) . ': destination folder does not exist: ' . LogText::path($directory),
            )->withCategory(LogCategory::forClass(self::class));
        }
        if (!$options->overwrite && file_exists(WindowsLongPath::forPhp($destination))) {
            return Result::fileSystemFailure(
                LogText::name($options->label) . ': destination already exists: ' . $destination,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $room = $this->outputRoom->check($directory, strlen($contents), OutputRoom::outputOf($destination));
        if ($room->isFailure()) {
            return Result::fileSystemFailure($room->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // Read before the rename, which takes the replaced file's inode away.
        $replaced = $this->replacedState($destination, $options);

        $stagingDirectory = TempDirectoryNames::outputTempDirectoryFor($directory);
        $staging = $this->stagingDirectory($stagingDirectory, $options);
        if ($staging->isFailure()) {
            return Result::fileSystemFailure(sprintf(
                '%s: could not create the staging folder %s. %s',
                LogText::name($options->label),
                LogText::path($stagingDirectory),
                $staging->getMessage(),
            ))->withCause($staging)->withCategory(LogCategory::forClass(self::class));
        }

        $stagingPath = $stagingDirectory . DIRECTORY_SEPARATOR . TempDirectoryNames::stagingCopyName(basename($destination));
        $this->rememberStaging($stagingPath, $destination);

        $failure = $this->writeStaging($stagingPath, $contents);
        if ($failure === null) {
            error_clear_last();
            $notPlaced = $options->overwrite
                ? (@rename(WindowsLongPath::forPhp($stagingPath), WindowsLongPath::forPhp($destination)) ? null : $this->lastErrorMessage())
                : $this->placeWithoutReplacing($stagingPath, $destination);
            if ($notPlaced !== null) {
                $failure = sprintf('could not rename %s to %s (%s)', $stagingPath, $destination, $notPlaced);
            }
        }
        if ($failure !== null) {
            $this->discardStaging($stagingPath);
            $this->pruneStagingDirectory($stagingDirectory);

            return Result::fileSystemFailure(LogText::name($options->label) . ': ' . $failure . '.')->withCategory(LogCategory::forClass(self::class));
        }

        $this->forgetStaging($stagingPath);
        $this->pruneStagingDirectory($stagingDirectory);

        return $this->report(
            new TransferReport(
                TransferMethod::Write,
                strlen($contents),
                1,
                TransferVerification::Size,
                $this->elapsedMs($startedAt),
                true,
                $options->label,
                $this->inheritedPermissions->settlePlacedFile($destination, $replaced),
            ),
            $stagingPath,
            $destination,
        );
    }

    /**
     * Deletes a file the app emptied, which holds nothing. One that holds anything stays, and one
     * that is gone already is a success.
     *
     * @return Result<null>
     */
    public function removeEmptyFile(string $path, TransferOptions $options): Result
    {
        $refusal = $this->refuseUnwritable($options, $path) ?? $this->refuseNfoChange($options, $path);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage(), $refusal->getLogLevel())->withCategory(LogCategory::forClass(self::class));
        }
        $target = WindowsLongPath::forPhp($path);
        clearstatcache(true, $target);
        if (is_link($target) || (file_exists($target) && (!is_file($target) || @filesize($target) !== 0))) {
            return Result::fileSystemFailure(LogText::name($options->label) . ': the file is not empty: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }
        error_clear_last();
        if (file_exists($target) && !@unlink($target) && !$this->isReallyGone($path)) {
            return Result::fileSystemFailure(sprintf('%s: could not delete %s (%s).', LogText::name($options->label), LogText::path($path), $this->lastErrorMessage()))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Empty file deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether {@see rewriteInPlace()} with these options may write the file at `$path` and it
     * opens for writing, with the reason when not. Nothing in it changes, so a caller asks before
     * it copies the file to the trash.
     *
     * @return Result<null>
     */
    public function opensForRewrite(string $path, TransferOptions $options): Result
    {
        $refusal = $this->refuseUnwritable($options, $path) ?? $this->refuseNfoChange($options, $path);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage(), $refusal->getLogLevel())->withCause($refusal)
                ->withCategory(LogCategory::forClass(self::class));
        }
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        if ($handle === false) {
            return self::notWritten($path, $this->lastErrorReason());
        }
        fclose($handle);

        return Result::success('The file opens for writing.', LogLevel::Debug);
    }

    /**
     * Puts bytes the app produced into an existing file where it stands, so its other names, its
     * link, its owner, and its permissions stay. {@see writeFile()} replaces a file instead.
     *
     * The bytes it holds are read first and put back when the write fails, so a locked file or a
     * full disk leaves it as it was. Empty contents are refused, and so is a disk without the room
     * {@see OutputRoom} asks for the bytes the file grows by, since the bytes it holds are written
     * over where they stand.
     *
     * @return Result<TransferReport>
     */
    public function rewriteInPlace(string $path, string $contents, TransferOptions $options): Result
    {
        $startedAt = $this->clock->now();
        $refusal = $this->refuseUnwritable($options, $path) ?? $this->refuseNfoChange($options, $path);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($contents === '') {
            return self::notWritten($path, 'there is nothing to write into it');
        }
        $held = @filesize(WindowsLongPath::forPhp($path));
        $grows = strlen($contents) - (is_int($held) ? $held : 0);
        $room = $grows > 0 ? $this->outputRoom->check(dirname($path), $grows, OutputRoom::outputOf($path)) : null;
        if ($room !== null && $room->isFailure()) {
            return Result::fileSystemFailure($room->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        if ($handle === false) {
            return self::notWritten($path, $this->lastErrorReason());
        }
        try {
            error_clear_last();
            $before = @stream_get_contents($handle);
            $size = fstat($handle)['size'] ?? null;
            if ($before === false || strlen($before) !== $size) {
                return self::notWritten($path, 'what it holds could not be read: ' . $this->lastErrorReason());
            }
            $failure = $this->overwrite($handle, $contents);
            if ($failure !== null) {
                $restored = $this->putBack($handle, $before);

                return self::notWritten($path, $failure . ($restored === null
                    ? '. The file is as it was'
                    : '. What it held could not be put back: ' . $restored));
            }
        } finally {
            fclose($handle);
        }

        return $this->report(
            new TransferReport(
                TransferMethod::Write,
                strlen($contents),
                1,
                TransferVerification::Size,
                $this->elapsedMs($startedAt),
                true,
                $options->label,
                '',
            ),
            $path,
            $path,
        );
    }

    /**
     * Whether the disk of `$path` has the room {@see replaceContents()} asks for when it gives the
     * file `$contents`: the whole text for a file of one name, which is written beside it and
     * renamed, and the bytes it grows by for a link or a file with other names, which is written
     * where it stands. A task asks before it changes anything, such as the copy of the original it
     * keeps in the trash.
     *
     * @return Result<null>
     */
    public function roomToReplaceContents(string $path, string $contents): Result
    {
        $phpPath = WindowsLongPath::forPhp($path);
        if (is_link($phpPath) || HardLinkCount::of($path) > 1) {
            $held = @filesize($phpPath);
            $grows = strlen($contents) - (is_int($held) ? $held : 0);

            return $grows > 0
                ? $this->outputRoom->check(dirname($path), $grows, OutputRoom::outputOf($path))
                : Result::success('The file does not grow.', LogLevel::Debug);
        }

        return $this->outputRoom->check(dirname($path), strlen($contents), OutputRoom::outputOf($path));
    }

    /**
     * Whether the disk of `$destination` has room for a copy of `$source`, which `$file` names in
     * the refusal and sizes by its kind, such as "the copy of Movie.srt that Tabularr keeps in the
     * trash", a subtitle. A source whose size cannot be read is no refusal, because the copy then
     * says what is wrong with it.
     *
     * @return Result<null>
     */
    public function roomToCopy(string $source, string $destination, WrittenFile $file): Result
    {
        $size = @filesize(WindowsLongPath::forPhp($source));

        return is_int($size)
            ? $this->outputRoom->check(dirname($destination), $size, $file)
            : Result::success('Source size unknown; no space check.', LogLevel::Debug);
    }

    /**
     * Whether the disk of `$destination` has room for a copy of every file of `$sources` together,
     * such as a video and the subtitles that go with it, as {@see roomToCopy()} asks for one. A
     * source whose size cannot be read counts nothing, because its copy then says what is wrong.
     *
     * @param list<string> $sources
     * @return Result<null>
     */
    public function roomToCopyAll(array $sources, string $destination, WrittenFile $file): Result
    {
        $bytes = 0;
        foreach ($sources as $source) {
            $phpSource = WindowsLongPath::forPhp($source);
            $size = is_file($phpSource) ? @filesize($phpSource) : false;
            $bytes += is_int($size) ? $size : 0;
        }

        return $this->outputRoom->check(dirname($destination), $bytes, $file);
    }

    /**
     * Whether the disk of `$destination` has room for the files of `$sources` when {@see move()}
     * puts them there, the first being the file that moves to `$destination` and the others the
     * files that go with it, such as its subtitles. A move on one drive is a rename, which needs no
     * room, and a move to another drive is a copy, which asks as {@see roomToCopyAll()} does. A
     * drive that cannot be told is asked, because a refusal that names its folder is better than a
     * disk filled part way.
     *
     * @param list<string> $sources
     * @return Result<null>
     */
    public function roomToMove(array $sources, string $destination, WrittenFile $file): Result
    {
        $source = $sources[0] ?? '';
        if ($source === '' || is_link(WindowsLongPath::forPhp($source)) || $this->deviceIdentity->sameDevice($source, dirname($destination)) === true) {
            return Result::success('The move is a rename.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->roomToCopyAll($sources, $destination, $file);
    }

    /**
     * Gives an existing file new contents the app produced. A file with one name is replaced
     * through {@see writeFile()}, so a process that ends part way leaves the old file whole. A
     * link, or a file with other names, is written where it stands by {@see rewriteInPlace()},
     * so every name sees the change. Empty contents are refused.
     *
     * @return Result<TransferReport>
     */
    public function replaceContents(string $path, string $contents, TransferOptions $options): Result
    {
        if ($contents === '') {
            return self::notWritten($path, 'there is nothing to write into it');
        }
        if (is_link(WindowsLongPath::forPhp($path)) || HardLinkCount::of($path) > 1) {
            return $this->rewriteInPlace($path, $contents, $options);
        }

        return $this->writeFile($path, $contents, $options->overwriting());
    }

    /**
     * Makes an open file hold again what it held before a failed write, and returns why it could
     * not. A file the write changed nothing in is left alone, such as one another program locked
     * for reading, which would refuse this write too.
     *
     * @param resource $handle
     */
    private function putBack($handle, string $before): ?string
    {
        if (@fseek($handle, 0) === 0 && @stream_get_contents($handle) === $before) {
            return null;
        }

        return $this->overwrite($handle, $before);
    }

    /**
     * Gives a file that another program edited where it stands the pieces it held before, its size,
     * and its modified time, for an edit that failed part way.
     *
     * What the edit added to the end is cut off first, which gives a full disk back the room the
     * pieces need. Only a piece that changed is written, over the bytes that stand there, and one that
     * cannot be written keeps no other from its place. Then the file is opened again and each piece
     * read back, so a success means that the file holds them all. A file that holds them already is
     * not opened for writing.
     *
     * Its value is how many bytes stay after the file's earlier end. A full disk that writes each change
     * to a new place, as btrfs does, refuses to cut a file inside a block, so up to a block stays there.
     *
     * @param \Closure(): iterable<int, array{int, string|null}> $pieces Each piece in file order, as its
     *        place and its bytes, null for one that is lost.
     * @param int<0, max> $size
     * @param bool $cut Whether what stands after `$size` is cut off. It is not where another program
     *        still writes the file, whose bytes would be lost.
     * @return Result<int>
     */
    public function putBackPieces(string $path, \Closure $pieces, int $size, int $modifiedAt, bool $cut = true): Result
    {
        $after = self::bytesAfterPieces($path, $pieces, $size);
        if ($after === null || ($cut && $after !== 0)) {
            $failure = $this->writePieces($path, $pieces, $cut ? $size : null);
            $after = self::bytesAfterPieces($path, $pieces, $size);
            if ($after === null) {
                return self::notWritten($path, $failure ?? 'it does not read back as it was');
            }
        }
        $this->setModifiedTime($path, $modifiedAt);

        return Result::successWithInt($after, 'The file holds what it held before.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes each piece the file does not hold in its place, and says why one could not be written.
     *
     * @param \Closure(): iterable<int, array{int, string|null}> $pieces
     * @param int<0, max>|null $size The size a longer file is cut to first, or null to cut nothing off.
     */
    private function writePieces(string $path, \Closure $pieces, ?int $size): ?string
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        if ($handle === false) {
            return $this->lastErrorReason();
        }
        $failure = null;
        if ($size !== null && (fstat($handle)['size'] ?? 0) > $size) {
            @ftruncate($handle, $size);
        }
        foreach ($pieces() as [$offset, $bytes]) {
            error_clear_last();
            if ($bytes === null) {
                $failure ??= 'what the file held could not be read again';
                continue;
            }
            if (self::holdsAt($handle, $offset, $bytes)) {
                continue;
            }
            if (@fseek($handle, $offset) !== 0 || $this->writeChunk($handle, $bytes) !== strlen($bytes)) {
                $failure ??= $this->lastErrorReason();
            }
        }
        error_clear_last();
        if (!@fflush($handle) || !@fsync($handle)) {
            $failure ??= $this->lastErrorReason();
        }
        fclose($handle);

        return $failure;
    }

    /**
     * How many bytes the file holds past `$size`, or null when it is shorter, does not open, or does not
     * hold every piece in its place.
     *
     * @param \Closure(): iterable<int, array{int, string|null}> $pieces
     */
    private static function bytesAfterPieces(string $path, \Closure $pieces, int $size): ?int
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return null;
        }
        $after = (fstat($handle)['size'] ?? -1) - $size;
        $held = $after >= 0;
        foreach ($pieces() as [$offset, $bytes]) {
            $held = $held && $bytes !== null && self::holdsAt($handle, $offset, $bytes);
        }
        fclose($handle);

        return $held ? $after : null;
    }

    /** @param resource $handle */
    private static function holdsAt($handle, int $offset, string $bytes): bool
    {
        return @fseek($handle, $offset) === 0 && @stream_get_contents($handle, strlen($bytes)) === $bytes;
    }

    /**
     * Makes an open file hold `$contents`, and returns why it could not. The length is set last,
     * so a shorter text takes no new room.
     *
     * @param resource $handle
     */
    private function overwrite($handle, string $contents): ?string
    {
        error_clear_last();
        if (@fseek($handle, 0) !== 0) {
            return $this->lastErrorReason();
        }
        $wrote = $contents === '' ? 0 : $this->writeChunk($handle, $contents);
        if ($wrote !== strlen($contents)) {
            return sprintf('%d of %d bytes were written: %s', (int) $wrote, strlen($contents), $this->lastErrorReason());
        }

        return @fflush($handle) && @ftruncate($handle, strlen($contents)) && @fsync($handle) ? null : $this->lastErrorReason();
    }

    /** @return Result<never> */
    private static function notWritten(string $path, string $reason): Result
    {
        return Result::fileSystemFailure(sprintf("The file could not be written\n%s: %s", LogText::path($path), $reason))
            ->withCategory(LogCategory::forClass(self::class));
    }

    private function lastErrorReason(): string
    {
        return PhpErrorMessage::last('the system gave no reason');
    }

    /**
     * Opens a staging file for writing, or returns false with the reason in PHP's last error.
     *
     * Every run that writes into one folder shares its `.tmp/`, and each removes it once it is empty,
     * which can fall between this run making the folder and opening its file in it. So a `.tmp/` that
     * is gone is made again. The folder above it is not, because that one goes only with its share or
     * at a person's hand.
     *
     * @return resource|false
     */
    private function openStaging(string $stagingPath, string $mode)
    {
        $directory = dirname($stagingPath);
        for ($attempt = 1; ; $attempt++) {
            error_clear_last();
            $handle = @fopen(WindowsLongPath::forPhp($stagingPath), $mode);
            if ($handle !== false || $attempt === SettingsRegistry::TRANSFER_RETRY_ATTEMPTS) {
                return $handle;
            }
            clearstatcache();
            if (!is_dir(WindowsLongPath::forPhp(dirname($directory))) || $this->createDirectory($directory)->isFailure()) {
                return false;
            }
        }
    }

    /**
     * Writes `$contents` into a new staging file and syncs it, and returns why it could not,
     * or null once every byte is on disk.
     */
    private function writeStaging(string $stagingPath, string $contents): ?string
    {
        $out = $this->openStaging($stagingPath, 'xb');
        if ($out === false) {
            return 'could not create ' . $stagingPath . ' (' . $this->lastErrorMessage() . ')';
        }

        error_clear_last();
        $wrote = $contents === '' ? 0 : $this->writeChunk($out, $contents);
        $flushed = $wrote === strlen($contents) && @fflush($out);
        $synced = $flushed && @fsync($out);
        fclose($out);

        if ($wrote === false || $wrote < strlen($contents)) {
            return sprintf('wrote %d of %d bytes to %s (%s)', (int) $wrote, strlen($contents), $stagingPath, $this->lastErrorMessage());
        }
        if (!$synced) {
            return 'could not flush ' . $stagingPath . ' to disk (' . $this->lastErrorMessage() . ')';
        }

        return null;
    }

    /**
     * The folders from the topmost missing one down to `$directory`, parents first, so each
     * one is settled after the parent it inherits from.
     *
     * @return list<string>
     */
    private function missingFolders(string $directory): array
    {
        $missing = [];
        $path = $directory;
        for ($depth = 0; $depth < 64 && !is_dir(WindowsLongPath::forPhp($path)); $depth++) {
            $missing[] = $path;
            $parent = \dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }

        return array_reverse($missing);
    }

    /**
     * The state the destination takes over from the file it replaces, or null when it
     * replaces nothing. A caller that moved the replaced file away first names it in the
     * options.
     */
    private function replacedState(string $destination, TransferOptions $options): ?PermissionState
    {
        if ($options->replacing !== null) {
            return $options->replacing;
        }

        return $options->overwrite ? $this->inheritedPermissions->stateToKeep($destination) : null;
    }

    /**
     * Applies {@see InheritedPermissions} to a file that just landed and returns what could
     * not be set.
     *
     * A streamed copy is a new file, and a replacement inherits from what it replaced. A
     * rename leaves the permissions of a library file alone and settles a file the app wrote.
     */
    private function settleLanding(
        string           $source,
        string           $destination,
        TransferMethod   $method,
        ?PermissionState $replaced,
    ): string {
        if ($method === TransferMethod::Rename
            && $replaced === null
            && !$this->inheritedPermissions->isAppWritten($source)) {
            return '';
        }

        return $this->inheritedPermissions->settlePlacedFile($destination, $replaced);
    }

    /**
     * The install swap: trash the file that is there and put the processed output in its
     * place, under the original's name or a new one, as under version tagging or a container
     * change.
     *
     * The output is first copied beside the original when it is on another disk, so the swap
     * is two renames. The original vacates first, and the output takes its name or the new one,
     * so between the two hops the folder holds neither and never both. A process that ends
     * there leaves the original's owed trash record, which puts the original back, while both
     * files would stay and stop every later install under the new name. A second hop that
     * fails restores the original from the trash before reporting. A new name a file already
     * holds stops the install before either hop.
     *
     * `FileMutationMustUseInstallerRule` restricts the caller to
     * {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}, because only it records the
     * identity transition the reconciler reads.
     *
     * @param string $original       The current on-disk path of the file being replaced.
     * @param string $tempFile       The processed output.
     * @param string $trashFile      Where the original goes.
     * @param string $newVersionPath Where the output goes.
     * @param (\Closure(string $label, int $bytesDone, int $bytesTotal): void)|null $progress
     * @param bool $keepOutput Whether a failed install leaves the output at `$tempFile`, because
     *                         the caller can try again, rather than deleting it.
     * @return Result<null>
     */
    public function installNewVersion(
        string $original,
        string $tempFile,
        string $trashFile,
        string $newVersionPath,
        ?\Closure $progress = null,
        bool $keepOutput = false,
    ): Result {
        // Read before either hop, because in the same-name order the original is in the
        // trash by the time the output lands.
        $install = $this->installHopOptions(TransferOptions::INSTALL_LABEL, $progress, $this->inheritedPermissions->stateToKeep($original));
        // The original keeps its mtime in the trash, so a later restore puts back the file
        // its row describes and the next scan does not see it as changed.
        $trash = $this->installHopOptions('trash', $progress)->preservingMtime();

        // All four paths up front, rather than leaving it to the two move() calls below.
        // The hops are ordered so the library holds a complete file at every instant, and a
        // refusal arriving between them would strand the swap half done.
        $refusal = $this->refuseUnwritable($install, $original, $tempFile, $trashFile, $newVersionPath)
            ?? $this->refuseOverlongName($install, $newVersionPath, $trashFile)
            ?? $this->refuseNfoChange($install, $original, $newVersionPath);
        if ($refusal !== null) {
            // The staging file is left where it is. Discarding it is itself a write, and
            // the orphan sweeper collects an unrecorded one after a day.
            return Result::invalidArgumentFailure($refusal->getMessage(), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        // A new name that a file already holds, as one an earlier run left, stops the install
        // before anything moves, and the message names it.
        if ($newVersionPath !== $original) {
            $phpNew = WindowsLongPath::forPhp($newVersionPath);
            clearstatcache(true, $phpNew);
            if (file_exists($phpNew) || is_link($phpNew)) {
                if (!$keepOutput) {
                    $this->discardStaging($tempFile);
                }
                return Result::fileSystemFailure(sprintf(
                    '%s: destination already exists: %s. The original is untouched.',
                    LogText::name($install->label),
                    LogText::path($newVersionPath),
                ))->withCategory(LogCategory::forClass(self::class));
            }
        }

        // The output is copied beside the original first when it is on another disk, so the
        // library holds the original for the whole copy and the swap is two renames.
        $besideResult = $this->stageBesideOriginal($original, $tempFile, $install);
        if ($besideResult->isFailure()) {
            if (!$keepOutput) {
                $this->discardStaging($tempFile);
            }
            return Result::fileSystemFailure($besideResult->getMessage() . ' The original is untouched.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $output = $besideResult->getValue();

        $trashed = $this->move($original, $trashFile, $trash);
        if ($trashed->isFailure()) {
            // The original never moved, so aborting is safe and the orphan output goes.
            $this->dropOutputCopy($output, $tempFile);
            if (!$keepOutput) {
                $this->discardStaging($tempFile);
            }
            return Result::fileSystemFailure($trashed->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $installed = $this->move($output, $newVersionPath, $install);
        if (!$installed->isFailure()) {
            if ($output !== $tempFile) {
                $this->forgetStaging($output);
                $this->pruneStagingDirectory(dirname($output));
                $this->discardStaging($tempFile);
            }
            return Result::success('New version installed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $restored = $this->move($trashFile, $original, $this->installHopOptions('restore', $progress)->preservingMtime());
        if ($restored->isFailure()) {
            $this->logger->error(sprintf(
                'Failed to install the new version AND could not restore the original from '
                . 'trash: original=%s trash=%s temp=%s newVersion=%s.',
                $original,
                LogText::path($trashFile),
                LogText::path($tempFile),
                LogText::path($newVersionPath),
            ), LogCategory::forClass(self::class));
        }
        $this->dropOutputCopy($output, $tempFile);
        if (!$keepOutput) {
            $this->discardStaging($tempFile);
        }

        // The closing sentence says which of the two happened, and names the trash path
        // when the restore failed. That path is the whole of the recovery: a user told only
        // that the install failed does not go looking in the trash, which is the one place
        // the file is.
        return Result::fileSystemFailure($installed->getMessage() . ($restored->isFailure()
            ? sprintf(' The original could NOT be restored and is in the trash at %s.', LogText::path($trashFile))
            : ' The original was restored.'))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Places a new version at a name of its own beside the original, which stays where it is, as
     * a join places its joined file before part 1 goes to the trash. It is the install hop of
     * {@see installNewVersion()} without the trash hop before it: the output is copied beside the
     * original first when it is on another disk, takes the original's group and mode, and a name
     * a file already holds refuses it. The output stays at `$tempFile` when the place fails.
     *
     * @return Result<null>
     */
    public function placeNewVersion(string $original, string $tempFile, string $newVersionPath, ?\Closure $progress = null): Result
    {
        $install = $this->installHopOptions(TransferOptions::INSTALL_LABEL, $progress, $this->inheritedPermissions->stateToKeep($original));
        $refusal = $this->refuseUnwritable($install, $tempFile, $newVersionPath) ?? $this->refuseOverlongName($install, $newVersionPath);
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal->getMessage(), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $this->moveNotice?->beforeFileMove($original, $newVersionPath);
        $phpNew = WindowsLongPath::forPhp($newVersionPath);
        clearstatcache(true, $phpNew);
        if (file_exists($phpNew) || is_link($phpNew)) {
            return Result::fileSystemFailure(sprintf('%s: destination already exists: %s. The original is untouched.', LogText::name($install->label), LogText::path($newVersionPath)))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $besideResult = $this->stageBesideOriginal($original, $tempFile, $install);
        if ($besideResult->isFailure()) {
            return Result::fileSystemFailure($besideResult->getMessage() . ' The original is untouched.')->withCategory(LogCategory::forClass(self::class));
        }
        $output = $besideResult->getValue();
        $placed = $this->move($output, $newVersionPath, $install);
        if ($placed->isFailure()) {
            $this->dropOutputCopy($output, $tempFile);
            return Result::fileSystemFailure($placed->getMessage() . ' The original is untouched.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($output !== $tempFile) {
            $this->forgetStaging($output);
            $this->pruneStagingDirectory(dirname($output));
            $this->discardStaging($tempFile);
        }

        return Result::success('New version placed beside the original.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path the output installs from: its own when it is on the original's disk, or a verified
     * copy of it in the original's `.tmp/` folder when it is not. The copy is in the temp-file
     * ledger until the install takes it or {@see dropOutputCopy()} removes it.
     *
     * @return Result<string>
     */
    private function stageBesideOriginal(string $original, string $tempFile, TransferOptions $install): Result
    {
        if (!is_file(WindowsLongPath::forPhp($tempFile)) || $this->deviceIdentity->sameDevice($tempFile, dirname($original)) === true) {
            return Result::successWithString($tempFile, 'The output is on the disk of the original.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $staged = $this->stageVerifiedCopy($tempFile, $original, $install);
        if ($staged->isFailure()) {
            return Result::fileSystemFailure($staged->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        /** @var StagedCopy $copy */
        $copy = $staged->getValue();

        return Result::successWithString($copy->path, 'The output was copied beside the original.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Removes the copy {@see stageBesideOriginal()} made, when it made one, and the folder it leaves empty. */
    private function dropOutputCopy(string $output, string $tempFile): void
    {
        if ($output === $tempFile) {
            return;
        }
        $this->discardStaging($output);
        $this->pruneStagingDirectory(dirname($output));
    }

    /**
     * Gives each install hop its label when reporting progress, and the install hop the state
     * of the file it replaces.
     * @param (\Closure(string $label, int $bytesDone, int $bytesTotal): void)|null $progress
     */
    private function installHopOptions(string $label, ?\Closure $progress, ?PermissionState $replacing = null): TransferOptions
    {
        return new TransferOptions(
            progress: $progress === null ? null : static function (int $bytesDone, int $bytesTotal) use ($progress, $label): void {
                $progress($label, $bytesDone, $bytesTotal);
            },
            label: $label,
            replacing: $replacing,
        );
    }

    /**
     * The shared body of {@see move()} and {@see copy()}.
     *
     * @return Result<TransferReport>
     */
    private function transfer(
        string          $source,
        string          $destination,
        TransferOptions $options,
        bool            $unlinkSource,
        bool            $allowRename,
        ?PermissionState $replaced,
    ): Result {
        $startedAt = $this->clock->now();

        $guard = $this->guardOperands($source, $destination, $options);
        if ($guard !== null) {
            return $guard;
        }

        // A copy in the trash keeps the time of the file it was made from, and a file that comes
        // back from the trash keeps the time of its copy, whatever the caller asked for, because
        // a file with no row of its own, such as an NFO file or a picture, has nothing else that
        // records its time, and a move to a trash on another disk is a copy.
        if (!$options->preserveMtime && (TrashDirectoryNames::isTrashedCopy($destination) || TrashDirectoryNames::isTrashedCopy($source))) {
            $options = $options->preservingMtime();
        }

        $sameDevice = $allowRename
            ? $this->deviceIdentity->sameDevice($source, dirname($destination))
            : false;

        if ($sameDevice === true) {
            return $this->finishRename($source, $destination, $options, true, $startedAt, $replaced);
        }
        $readOnly = $unlinkSource ? $this->refuseReadOnlyAttribute($options, $source) : null;
        if ($readOnly !== null) {
            return $readOnly;
        }

        return $this->streamCopyHop($source, $destination, $options, $unlinkSource, $sameDevice, $startedAt, $replaced);
    }

    /**
     * Makes the `.tmp/` folder a staging copy goes into, and refuses one that leads where the app may
     * not write, because a `.tmp/` that is a link takes the copy where the link leads.
     *
     * @return Result<list<string>> The folders made, as {@see createDirectory()} answers.
     */
    private function stagingDirectory(string $stagingDirectory, TransferOptions $options): Result
    {
        $made = $this->createDirectory($stagingDirectory);
        if ($made->isFailure()) {
            return $made;
        }
        $refusal = $this->refuseUnwritable($options, $stagingDirectory . DIRECTORY_SEPARATOR . TempDirectoryNames::uniqueSegment());

        return $refusal === null ? $made : Result::invalidArgumentFailure($refusal->getMessage(), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refuse the hop when library access puts any of these paths out of reach.
     *
     * It is the last of the three layers, and the one a caller cannot route around. The
     * launch refuses a writing task by name and the batch loop skips a refused item, but
     * neither can see a destination the task worked out for itself, such as a copy into a
     * read-only library from a writable one.
     *
     * Nothing is attempted first, so a refusal leaves every path exactly as it was. It also asks
     * {@see AppFileBoundary::diskRefusal()}, because a table's verdict reads the spelling alone
     * and a write is the moment a link or another name for a folder has to be seen.
     *
     * @return Result<TransferReport>|null
     */
    private function refuseUnwritable(TransferOptions $options, string ...$paths): ?Result
    {
        foreach ($paths as $path) {
            $verdict = $this->writePolicy->placementVerdictFor($path);
            $refusal = $verdict->isRefused() ? $verdict->message : AppFileBoundary::diskRefusal($path, $this->config);
            if ($refusal !== null) {
                return Result::invalidArgumentFailure(
                    LogText::name($options->label) . ': ' . $refusal,
                    LogLevel::Error,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * The refusal of a change to the bytes at any of the paths while Allow Tabularr to Write NFO Files is
     * off and the path reaches an NFO file, or null. {@see NfoWriteGate} says which paths those are.
     *
     * @return Result<never>|null
     */
    private function refuseNfoChange(TransferOptions $options, string ...$paths): ?Result
    {
        foreach ($paths as $path) {
            $refused = NfoWriteGate::refusal($this->config, $path);
            if ($refused !== null) {
                return Result::invalidArgumentFailure(LogText::name($options->label) . ': ' . $refused->getMessage(), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * The same refusal for a move or a copy that would put another file's bytes over an NFO file that
     * stands at the destination. One that carries an NFO file to a free name keeps its bytes, so it goes
     * ahead, as a video that moves takes its NFO file along.
     *
     * @return Result<never>|null
     */
    private function refuseNfoOverwrite(TransferOptions $options, string $destination): ?Result
    {
        if (!$options->overwrite || !NfoWriteGate::reaches($destination)) {
            return null;
        }
        $native = WindowsLongPath::forPhp($destination);
        clearstatcache(true, $native);

        return file_exists($native) || is_link($native) ? $this->refuseNfoChange($options, $destination) : null;
    }

    /**
     * The refusal the first of these moves would meet because its file has the read-only
     * attribute, asked of every file before a byte of any is copied, or null when none would.
     *
     * A task that moves files which belong together, such as a video and its subtitles, asks this
     * first and refuses the whole group, because a refused file would otherwise stay behind
     * while the rest of its group moved. Only a move to another drive on Windows is refused, as
     * {@see refuseReadOnlyAttribute()} says. A destination folder that does not exist yet is
     * asked about through the nearest folder above it that does, and a link or a file that is
     * gone is left to the move itself.
     *
     * @param list<array{string, string}> $moves each file's path and the path it moves to
     * @return Result<never>|null
     */
    public function readOnlyGroupRefusal(array $moves, TransferOptions $options): ?Result
    {
        if (!HostPlatform::current()->isWindows()) {
            return null;
        }
        foreach ($moves as [$source, $destination]) {
            $phpSource = WindowsLongPath::forPhp($source);
            if (is_link($phpSource) || !is_file($phpSource) || !self::hasReadOnlyAttribute($phpSource)) {
                continue;
            }
            if ($this->deviceIdentity->sameDevice($source, self::nearestFolder(dirname($destination))) === true) {
                continue;
            }
            $refusal = $this->refuseReadOnlyAttribute($options, $source);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /** The folder itself when it exists, or the nearest folder above it that does. */
    private static function nearestFolder(string $folder): string
    {
        while (!is_dir(WindowsLongPath::forPhp($folder)) && dirname($folder) !== $folder) {
            $folder = dirname($folder);
        }

        return $folder;
    }

    /**
     * Whether the file has the read-only attribute. PHP's `stat()` on Windows builds the write
     * bits of the mode from the attribute alone, so a mode without them is the attribute and not
     * a right the account lacks.
     */
    private static function hasReadOnlyAttribute(string $phpPath): bool
    {
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);

        return $stat !== false && ($stat['mode'] & 0222) === 0;
    }

    /**
     * Refuses to move a file with the read-only attribute to another drive on Windows, before a
     * byte is copied.
     *
     * Windows does not delete a file with that attribute, so such a move would copy the whole
     * file, fail to remove the original with "Permission denied", and remove the copy again, on
     * every run. A move on one drive is a rename, which Windows allows, so only the copy is
     * refused. The first line of the failure is what the person reads, and the second is for
     * the log.
     *
     * @return Result<never>|null
     */
    private function refuseReadOnlyAttribute(TransferOptions $options, string $source): ?Result
    {
        if (!HostPlatform::current()->isWindows()) {
            return null;
        }
        if (!self::hasReadOnlyAttribute(WindowsLongPath::forPhp($source))) {
            return null;
        }

        return Result::fileSystemFailure(sprintf(
            '%s has the read-only attribute, and Windows does not let Tabularr delete such a file after it copies it to another drive, '
            . 'so nothing was copied. To clear the attribute, open the file\'s Properties in File Explorer and uncheck Read-only on the General tab, '
            . 'or run attrib -r "%s" in a Command Prompt, and then run the task again.',
            $source,
            str_replace('/', '\\', $source),
        ) . "\n" . sprintf('%s: refused to move %s to another drive, because it has the read-only attribute.', LogText::name($options->label), $source))
            ->withFailureReason(TransferFailure::ReadOnlyAttribute)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refuse a destination whose own name is past the {@see FittedFileName::MAX_LENGTH} a file
     * name can hold in its folder, before the filesystem sees it. The name is counted in the
     * unit of that folder, so a Windows host counts a name on a network share in bytes.
     *
     * Every producer fits its names first and app-internal names are fitted with a hash, so
     * only a producer defect reaches this refusal. It names the name's length rather than
     * leaving the system's "File name too long" to arrive after the work is done.
     *
     * @return Result<TransferReport>|null
     */
    private function refuseOverlongName(TransferOptions $options, string ...$destinations): ?Result
    {
        foreach ($destinations as $destination) {
            $name = basename($destination);
            $unit = $this->shares->nameLengthUnit(dirname($destination));
            if (!FittedFileName::fits($name, $unit)) {
                return Result::fileSystemFailure(sprintf(
                    '%s: the name %s is %s, past the %d a file name can hold, so nothing was written to %s.',
                    LogText::name($options->label),
                    LogText::name($name),
                    FittedFileName::measure(FittedFileName::length($name, $unit), $unit),
                    FittedFileName::MAX_LENGTH,
                    LogText::path(dirname($destination)),
                ))->withCategory(LogCategory::forClass(self::class));
            }
        }

        return null;
    }

    /**
     * The guards every rung shares: a readable source, a destination directory that
     * exists, and a destination that is free unless the caller said to overwrite it.
     *
     * Creating the destination directory is the caller's decision and is not done here.
     *
     * Null means there is nothing to object to. Anything else is the failure to hand back
     * unchanged, so the caller keeps the subtype the guard chose.
     *
     * @return Result<TransferReport>|null
     */
    private function guardOperands(string $source, string $destination, TransferOptions $options): ?Result
    {
        if (!is_file(WindowsLongPath::forPhp($source))) {
            return Result::fileNotFoundFailure(
                LogText::name($options->label) . ': source does not exist or is not a regular file: ' . LogText::path($source),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($source === $destination) {
            return Result::invalidArgumentFailure(
                LogText::name($options->label) . ': source and destination are the same path: ' . $source,
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $destinationDirectory = dirname($destination);
        if (!is_dir(WindowsLongPath::forPhp($destinationDirectory))) {
            return Result::fileSystemFailure(
                LogText::name($options->label) . ': destination folder does not exist: ' . LogText::path($destinationDirectory),
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($options->overwrite || !file_exists(WindowsLongPath::forPhp($destination))) {
            return null;
        }

        // A case-only rename on a case-insensitive filesystem trips this guard on the
        // source itself. Measured on a Windows 10 host with `Abc.txt` on disk:
        // `file_exists('abc.txt')` is true, `stat()` of both spellings returns one dev and
        // one ino, and `realpath()` of both returns `Abc.txt`. Windows, macOS and any CIFS
        // or Samba mount from Linux behave this way. A case fix is what the four rename
        // tasks, the version-tag bump and `SidecarFiles` do, so without this
        // exemption the commonest rename in the app is refused as already existing.
        if ($this->sameFileUnderAnotherCase($source, $destination)) {
            return null;
        }

        return Result::fileSystemFailure(
            LogText::name($options->label) . ': destination already exists: ' . $destination,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a file or folder has this name now, for a run that decides from the names on the disk
     * what a stopped run had done.
     *
     * A process that is killed while it renames a file on an NFS share leaves the share's client
     * with the name the file no longer has. `file_exists()` and `stat()` find the file at both
     * names, and an open of the old one succeeds, for more than a minute (Linux 6.8, NFS 4.2,
     * 2026-12-20), while a listing of the folder is right at once. So a name the listing does not
     * show is renamed to a hidden one. The server refuses that, because nothing has the name,
     * and the client then forgets it, so a file can be given the name again. Were the listing
     * wrong, the rename would work, and the file gets its name back. On Windows a name can stand for
     * a file the listing shows under another, such as a short name, so there the file is there.
     */
    public function isThere(string $path): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        if (!file_exists($phpPath) && !is_link($phpPath)) {
            return false;
        }
        if (HostPlatform::current() === HostPlatform::Windows || $this->listingShows($path)) {
            return true;
        }
        $entries = @FolderListing::scan(WindowsLongPath::forPhp(\dirname($path)));
        $name = FolderCase::key(basename($path), true);
        if ($entries === false || array_any($entries, static fn(string $entry): bool => FolderCase::key($entry, true) === $name)) {
            return true;
        }
        $hidden = WindowsLongPath::forPhp(TempDirectoryNames::tradingNamesFolder(\dirname($path), TempDirectoryNames::uniqueSegment()));
        if (@rename($phpPath, $hidden)) {
            return @rename($hidden, $phpPath) || file_exists($phpPath);
        }
        clearstatcache(true, $phpPath);

        return false;
    }

    /**
     * Has a share forget the name a stopped run renamed a file from, for a run that may write to both
     * folders and is about to decide from which of the two names is there.
     *
     * Only such a name and a hard link lead two paths to one file, so a listing is read for these two
     * alone, see {@see isThere()}, and never for the files of an ordinary run. Which of the two is the
     * former name is asked rather than given, because an undo renames the other way. A folder is not
     * asked about, because a share forgets the former name of a folder by itself.
     */
    public function forgetFormerName(string $one, string $other): void
    {
        $paths = [WindowsLongPath::forPhp($one), WindowsLongPath::forPhp($other)];
        clearstatcache(true, $paths[0]);
        clearstatcache(true, $paths[1]);
        if ($one === $other || !is_file($paths[0]) || !is_file($paths[1]) || self::isCaseOnlyRename($one, $other) || !self::isSameInode($one, $other)) {
            return;
        }
        $this->isThere($one);
        $this->isThere($other);
    }

    /**
     * Does the parent directory really list this exact spelling?
     *
     * scandir() is the only witness a case-only rename has. Lookup on a case-insensitive
     * mount answers every other question about the new spelling from the old file, so
     * file_exists(), is_file() and stat() all succeed whether or not anything happened.
     */
    private function listingShows(string $path): bool
    {
        if ($this->listingProbe !== null) {
            return ($this->listingProbe)($path);
        }

        clearstatcache(true, WindowsLongPath::forPhp($path));
        $entries = @FolderListing::scan(WindowsLongPath::forPhp(\dirname($path)));

        return is_array($entries) && in_array(basename($path), $entries, true);
    }

    /**
     * Rename through a temporary name in the same directory, for a case-only rename the
     * server would not otherwise perform.
     *
     * Some SMB servers treat a rename between two spellings of one name as a no-op and
     * report success. Going out to a third name and back is two renames the server cannot
     * read that way, and both stay inside one directory, so both are renames rather than
     * copies and no bytes move.
     *
     * The waypoint carries no media extension, so a process that dies between the two
     * steps leaves something the scan's extension filter ignores rather than indexes. A
     * failed second step puts the file back under the name it started with. A folder is renamed
     * the same way, with everything in it.
     *
     * @return Result<TransferReport>|null a failure to return, or null when the rename landed
     */
    private function renameThroughAWaypoint(
        string          $source,
        string          $destination,
        TransferOptions $options,
    ): ?Result {
        $waypoint = \dirname($destination) . '/' . self::caseRenameWaypointName(basename($destination), TempDirectoryNames::uniqueSegment());

        error_clear_last();

        if (!@rename(WindowsLongPath::forPhp($source), WindowsLongPath::forPhp($waypoint))) {
            return Result::fileSystemFailure(sprintf(
                '%s: the share reported a case-only rename of %s as done without performing '
                . 'it, and it could not be renamed to a temporary name either (%s).',
                LogText::name($options->label),
                $source,
                $this->lastErrorMessage(),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $this->waitForTheClientToForget($destination);

        if (!@rename(WindowsLongPath::forPhp($waypoint), WindowsLongPath::forPhp($destination)) || !$this->listingShows($destination)) {
            // Put the file back under the name it started with, from wherever it now is.
            // Restoring only from the waypoint is not enough: the second rename can have
            // moved the file and the listing still disagree, and then the waypoint no
            // longer exists and the file is left under a name the caller never asked for.
            foreach ([$waypoint, $destination] as $current) {
                if (file_exists(WindowsLongPath::forPhp($current)) && @rename(WindowsLongPath::forPhp($current), WindowsLongPath::forPhp($source))) {
                    break;
                }
            }
            return Result::fileSystemFailure(sprintf(
                '%s: the share will not rename %s to %s, which differs only in case; the '
                . 'file is unchanged at its original name.',
                LogText::name($options->label),
                basename($source),
                basename($destination),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        clearstatcache(true, WindowsLongPath::forPhp($destination));

        return null;
    }

    /**
     * The temporary name a case-only rename to the file name `$name` passes through, with the unique
     * segment `$segment`, see {@see renameThroughAWaypoint()}.
     */
    private static function caseRenameWaypointName(string $name, string $segment): string
    {
        return FittedFileName::fit('', $name, '.' . $segment . self::CASE_RENAME_ENDING);
    }

    /**
     * The one name of `$names`, the names a folder lists, that is the temporary name of a case-only
     * rename to the file name `$name`, or null where the folder lists none or more than one. A run
     * stopped between the two renames of {@see renameThroughAWaypoint()} leaves its file or folder under
     * that name, which Finish Stopped Renames gives the new name, see
     * {@see \App\Tasks\Batch\Processors\StoppedRunLists::finishCaseRenames()}.
     *
     * @param list<string> $names
     */
    public static function caseRenameWaypointAmong(string $name, array $names): ?string
    {
        $segment = str_repeat('0', strlen(TempDirectoryNames::uniqueSegment()));
        $fitted = self::caseRenameWaypointName($name, $segment);
        $pattern = '/^' . preg_quote(substr($fitted, 0, -strlen('.' . $segment . self::CASE_RENAME_ENDING)), '/')
            . '\.[0-9a-f]{' . strlen($segment) . '}' . preg_quote(self::CASE_RENAME_ENDING, '/') . '$/D';
        $found = array_values(array_filter($names, static fn(string $listed): bool => preg_match($pattern, $listed) === 1));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Waits until the client stops answering for a spelling nothing on disk carries.
     *
     * Looking the destination spelling up to discover the share ignored the rename leaves
     * a case-insensitive client a positive entry for the new name pointing at the file's
     * old inode. The file then moves to the waypoint and the entry stays. A rename onto a
     * name the client believes is the same inode is a no-op it reports as success, so
     * without this wait the second rename never reaches the server either.
     *
     * The entry expired at 1.005 s on each of four runs over CIFS from Linux with
     * `actimeo=1`, after 21 probes, and the rename then landed on the server. The wait
     * ends the moment the client answers, so a client holding nothing pays one probe.
     *
     * @return int the number of probes, for the caller that wants to log it
     */
    private function waitForTheClientToForget(string $path): int
    {
        $deadline = $this->clock->now() + SettingsRegistry::TRANSFER_CASE_RENAME_WAIT_SECONDS;
        $probes = 0;

        while (true) {
            ++$probes;
            if (!$this->clientStillSees($path)) {
                return $probes;
            }

            if ($this->clock->now() >= $deadline) {
                return $probes;
            }

            // The probe stands in for the wait as well as the answer, the way the chunk
            // writer stands in for the write: a test drives the loop without sleeping it.
            if ($this->existenceProbe === null) {
                usleep(SettingsRegistry::TRANSFER_CASE_RENAME_POLL_MICROSECONDS);
            }
        }
    }

    /**
     * Does the client still answer for this path?
     *
     * `clearstatcache()` drops PHP's own cache and nothing else; the entry being waited
     * out belongs to the kernel's client, so the question has to be asked again rather
     * than answered from a value already held.
     */
    private function clientStillSees(string $path): bool
    {
        if ($this->existenceProbe !== null) {
            return ($this->existenceProbe)($path);
        }

        clearstatcache(true, WindowsLongPath::forPhp($path));

        return file_exists(WindowsLongPath::forPhp($path));
    }

    /**
     * True when the destination is the source itself under another letter case.
     *
     * A case-insensitive filesystem answers the new spelling of a case-only rename from the
     * file being renamed, so the destination exists before the rename. A caller asks this
     * before it calls a taken name a conflict, and {@see guardOperands()} asks it before it
     * refuses one, so both give the same answer.
     */
    public function sameFileUnderAnotherCase(string $source, string $destination): bool
    {
        return self::isCaseOnlyRename($source, $destination) && self::isOneFileOnDisk($source, $destination);
    }

    /**
     * True when another file or folder already stands at `$destination`, so a move of `$source`
     * there would merge the two or replace it. The source itself, which a file system that
     * ignores case answers for its own name in another letter case, is not another one, and on a
     * file system that tells case apart `Show` beside `show` is.
     */
    public static function isTakenByAnother(string $source, string $destination): bool
    {
        return file_exists(WindowsLongPath::forPhp($destination))
            && !(self::isCaseOnlyRename($source, $destination) && self::isOneFileOnDisk($source, $destination));
    }

    /**
     * True when the two paths are one name in two spellings.
     *
     * Case-folded with {@see UnicodeLower} rather than `strtolower()` for the reason
     * {@see \App\Core\Utils\PathNormalizer::onDiskKey()} states: NTFS and SMB are
     * case-insensitive across the whole repertoire, not just ASCII, so `Médias` and
     * `MÉDIAS` are one file there.
     */
    public static function isCaseOnlyRename(string $source, string $destination): bool
    {
        return $source !== $destination
            && UnicodeLower::lower($source) === UnicodeLower::lower($destination);
    }

    /**
     * True when two paths that exist are provably one file on disk.
     *
     * This is what keeps the case-only exemption safe on a case-sensitive filesystem,
     * where `Abc.mkv` and `abc.mkv` are two files and overwriting one with the other
     * destroys data. `dev` and `ino` are the primary answer and are real on both
     * platforms: on Windows PHP reports the NTFS file index as `ino` and the volume serial
     * as `dev`. A filesystem that synthesizes zeros, such as FAT and some shares, falls
     * through to `realpath()`, which on Windows returns the canonical on-disk casing for
     * either spelling.
     */
    private static function isOneFileOnDisk(string $source, string $destination): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($source));
        clearstatcache(true, WindowsLongPath::forPhp($destination));

        $sourceStat = @stat(WindowsLongPath::forPhp($source));
        $destinationStat = @stat(WindowsLongPath::forPhp($destination));
        if ($sourceStat !== false && $destinationStat !== false) {
            $sourceInode = (int) ($sourceStat['ino'] ?? 0);
            if ($sourceInode !== 0
                && $sourceInode === (int) ($destinationStat['ino'] ?? 0)
                && (int) ($sourceStat['dev'] ?? 0) === (int) ($destinationStat['dev'] ?? 0)) {
                return true;
            }
        }

        $sourceReal = PathNormalizer::landingPath($source);
        $destinationReal = PathNormalizer::landingPath($destination);

        return $sourceReal !== false && $destinationReal !== false && PathNormalizer::equalsOnDisk($sourceReal, $destinationReal);
    }

    /**
     * Rung 2, the atomic hop. No bytes move, so the verification is the rename's own
     * outcome: the destination is there and the source is not.
     *
     * @return Result<TransferReport>
     */
    private function finishRename(
        string          $source,
        string          $destination,
        TransferOptions $options,
        ?bool           $sameDevice,
        float           $startedAt,
        ?PermissionState $replaced,
    ): Result {
        $caseOnly = self::isCaseOnlyRename($source, $destination);
        $inodeBefore = $this->inodeOf($source);

        // Suppressed because every failure below is reported through the Result; the raw
        // E_WARNING would only duplicate it into the log with no path context.
        //
        // Cleared first so lastErrorMessage() can only report this rename. See its docblock.
        // A file out of a `.tmp/` folder is an output or a staged copy, which never has a second
        // real name, so it takes its name without replacing one that arrived since the guard.
        $notPlaced = null;
        $this->readers?->letGoOf($source);
        if ($options->overwrite && !$caseOnly) {
            $this->readers?->letGoOf($destination);
        }
        error_clear_last();
        if (!$options->overwrite && !$caseOnly && TempDirectoryNames::isOutputTempDirectory(\dirname($source)) && !is_link(WindowsLongPath::forPhp($source))) {
            $notPlaced = $this->placeWithoutReplacing($source, $destination);
        } elseif (!@rename(WindowsLongPath::forPhp($source), WindowsLongPath::forPhp($destination))) {
            $notPlaced = $this->lastErrorMessage();
        }
        if ($notPlaced !== null) {
            return Result::fileSystemFailure(sprintf(
                '%s: rename failed on one filesystem: %s to %s (%s).',
                LogText::name($options->label),
                $source,
                $destination,
                $notPlaced,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        clearstatcache(true, WindowsLongPath::forPhp($source));
        clearstatcache(true, WindowsLongPath::forPhp($destination));

        // The source check is skipped for a case-only rename. On a case-insensitive
        // filesystem the old spelling still resolves to the file that now carries the new
        // one, so `is_file($source)` stays true after a rename that succeeded. The
        // destination check carries the weight and is kept for every rename.
        if (!is_file(WindowsLongPath::forPhp($destination)) || (!$caseOnly && is_file(WindowsLongPath::forPhp($source)))) {
            return Result::fileSystemFailure(sprintf(
                '%s: rename reported success but the filesystem disagrees: %s to %s.',
                LogText::name($options->label),
                $source,
                $destination,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        // A case-only rename can report success and do nothing, and only the directory
        // listing knows. Measured over CIFS from Linux: rename() returns true in 0 ms and
        // the folder still holds the old spelling. Every check above is blind to it,
        // because the mount is case-insensitive on lookup, so file_exists() of the new
        // spelling is true and stat() of it returns the old file's dev and ino. The app
        // would then store a path whose casing the filesystem does not have, against
        // LibraryPathSpelling's rule that the filesystem's own casing applies below the
        // root.
        if ($caseOnly && !$this->listingShows($destination)) {
            $failure = $this->renameThroughAWaypoint($source, $destination, $options);
            if ($failure !== null) {
                return $failure;
            }
        }

        $this->warnIfTheRenameWasReallyACopy($options, $source, $destination, $inodeBefore);

        return $this->report(
            new TransferReport(
                TransferMethod::Rename,
                0,
                1,
                TransferVerification::None,
                $this->elapsedMs($startedAt),
                $sameDevice,
                $options->label,
                $this->settleLanding($source, $destination, TransferMethod::Rename, $replaced),
            ),
            $source,
            $destination,
        );
    }

    /**
     * The tripwire for the one thing {@see DeviceIdentity} can still get wrong.
     *
     * A rename that kept the file keeps its inode, and a rename PHP turned into a copy
     * produces a new one. Two different inodes therefore mean `rename()` moved bytes with
     * nothing verifying them, which is the failure the ladder exists to prevent, arriving
     * through the device answer rather than through the engine.
     *
     * This logs and never fails. Some filesystems synthesize inode numbers per open rather
     * than per file, and a refusal here would break a working install to report a
     * suspicion. The line names both paths so the next reader can measure. It is
     * Linux-only for the same reason `DeviceIdentity`'s mount rung is.
     */
    private function warnIfTheRenameWasReallyACopy(
        TransferOptions $options,
        string          $source,
        string          $destination,
        ?int            $inodeBefore,
    ): void {
        if (HostPlatform::current() !== HostPlatform::Linux || $inodeBefore === null) {
            return;
        }

        $inodeAfter = $this->inodeOf($destination);
        if ($inodeAfter === null || $inodeAfter === $inodeBefore) {
            return;
        }

        $this->logger->warning(sprintf(
            '%s: %s to %s changed inode (%d to %d), so rename() was a silent copy. The two '
            . 'paths are not on one filesystem after all. The bytes are unverified and the '
            . 'device detection needs a look.',
            LogText::name($options->label),
            $source,
            $destination,
            $inodeBefore,
            $inodeAfter,
        ), LogCategory::forClass(self::class));
    }

    /** A path's inode, or null when the platform or the filesystem does not report one. */
    private function inodeOf(string $path): ?int
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));
        $stat = @stat(WindowsLongPath::forPhp($path));
        if ($stat === false) {
            return null;
        }

        $inode = (int) ($stat['ino'] ?? 0);

        return $inode === 0 ? null : $inode;
    }

    /**
     * Rungs 3 and 4. Stage into the destination's own temp directory, verify, swap into
     * place, and for a move drop the source last.
     *
     * @return Result<TransferReport>
     */
    private function streamCopyHop(
        string          $source,
        string          $destination,
        TransferOptions $options,
        bool            $unlinkSource,
        ?bool           $sameDevice,
        float           $startedAt,
        ?PermissionState $replaced,
    ): Result {
        $stagingDirectory = TempDirectoryNames::outputTempDirectoryFor(dirname($destination));
        $stagedResult = $this->stageVerifiedCopy($source, $destination, $options);
        if ($stagedResult->isFailure()) {
            return $stagedResult;
        }
        /** @var StagedCopy $staged */
        $staged = $stagedResult->getValue();

        $swapped = $this->swapIntoPlace($source, $staged->path, $destination, $options, $unlinkSource, $staged->readout);
        $this->pruneStagingDirectory($stagingDirectory);
        if ($swapped !== null) {
            return $swapped;
        }

        return $this->report(
            new TransferReport(
                TransferMethod::StreamCopy,
                $staged->readout->bytes,
                $staged->attempts,
                $staged->fullHash ? TransferVerification::FullHash : TransferVerification::SizeAndWindows,
                $this->elapsedMs($startedAt),
                $sameDevice,
                $options->label,
                $this->settleLanding($source, $destination, TransferMethod::StreamCopy, $replaced),
            ),
            $source,
            $destination,
        );
    }

    /**
     * Copies `$source` under a staging name in the `.tmp/` folder beside `$destination` and
     * verifies it, with the retries of rung 4. The staging file is in the temp-file ledger, and a
     * failure leaves none behind.
     *
     * @return Result<StagedCopy>
     */
    private function stageVerifiedCopy(string $source, string $destination, TransferOptions $options): Result
    {
        $verifyFullHash = $options->verifyFullHash ?? $this->config->settingBool('transfer.verify_full_hash');

        if (!in_array(self::HASH_ALGORITHM, hash_algos(), true)) {
            return Result::runtimeFailure(sprintf(
                '%s: this PHP build has no %s digest, so a copy cannot be verified; refusing to move %s.',
                LogText::name($options->label),
                self::HASH_ALGORITHM,
                $source,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $stagingDirectory = TempDirectoryNames::outputTempDirectoryFor(dirname($destination));
        $staging = $this->stagingDirectory($stagingDirectory, $options);
        if ($staging->isFailure()) {
            return Result::fileSystemFailure(sprintf(
                '%s: could not create the staging folder %s. %s',
                LogText::name($options->label),
                LogText::path($stagingDirectory),
                $staging->getMessage(),
            ))->withCause($staging)->withCategory(LogCategory::forClass(self::class));
        }

        $this->removeAbandonedStaging($source, $stagingDirectory);

        $attempts = 0;
        $lastFailure = null;
        $lostShareFailure = null;
        $readout = null;
        $stagingPath = '';

        while ($attempts < SettingsRegistry::TRANSFER_RETRY_ATTEMPTS) {
            $attempts++;
            $stagingPath = $stagingDirectory . DIRECTORY_SEPARATOR . TempDirectoryNames::stagingCopyName(basename($destination));

            // Recorded before a byte is written, because the ladder can give up holding a
            // staging file it cannot delete. An NFS export withdrawn mid-copy ended the
            // retries in ESTALE and failed discardStaging()'s unlink against the same
            // stale handle, leaving 1,149,239,296 bytes in the destination's `.tmp/`.
            // Without a row the only reclaimer is OrphanedOutputTempSweeper, which needs a
            // scan to walk that folder and the file to be older than
            // SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS. The row lets
            // Clean Up Tabularr Data reclaim it instead, on the terms
            // OutputTempPathProvider already gives the encode's output.
            $this->rememberStaging($stagingPath, $source);

            $copied = $this->copyBytes($source, $stagingPath, $options, $verifyFullHash);
            if ($copied->isSuccess()) {
                /** @var StreamedCopyReadout $candidate */
                $candidate = $copied->getValue();
                $verified = $this->verify($source, $stagingPath, $candidate, $verifyFullHash);
                if ($verified->isSuccess()) {
                    $readout = $candidate;
                    break;
                }
                $lastFailure = $verified;
            } else {
                $lastFailure = $copied;
            }

            $this->discardStaging($stagingPath);
            if (PathReachability::isLostShareError($lastFailure->getMessage())) {
                $lostShareFailure = $lastFailure;
            }

            if ($this->isPermanent($lastFailure, $stagingDirectory)) {
                $this->pruneStagingDirectory($stagingDirectory);
                return $this->failAfterAttempts($lastFailure, $options, $source, $destination, $attempts, retryable: false);
            }

            if ($attempts < SettingsRegistry::TRANSFER_RETRY_ATTEMPTS) {
                $this->logger->warning(sprintf(
                    '%s: copy attempt %d of %d failed for %s to %s (%s); retrying.',
                    LogText::name($options->label),
                    $attempts,
                    SettingsRegistry::TRANSFER_RETRY_ATTEMPTS,
                    $source,
                    $destination,
                    $lastFailure->getMessage(),
                ), LogCategory::forClass(self::class));
                $this->waitBeforeRetry($attempts);
            }
        }

        if ($readout === null) {
            $this->pruneStagingDirectory($stagingDirectory);
            if ($lostShareFailure !== null) {
                // The failure names the staging folder isolated when it opened no file there, so the
                // question reads the path both ways.
                $atDestination = LogText::names($lostShareFailure->getMessage(), $stagingDirectory);
                $share = $this->holdingShare->nameOf($atDestination ? $stagingDirectory : $source);

                return $this->failOnLostShare($lastFailure ?? $lostShareFailure, $options, $source, $destination, $atDestination, $share, $attempts);
            }
            // Windows says "No such file or directory" or "stat failed" for a share whose server
            // stopped, so a copy that failed in other words asks each end's share.
            $silentDestination = $lastFailure === null ? '' : $this->holdingShare->notAnswering($stagingDirectory);
            $silentSource = $lastFailure === null || $silentDestination !== '' ? '' : $this->holdingShare->notAnswering($source);
            if ($lastFailure !== null && ($silentDestination !== '' || $silentSource !== '')) {
                return $this->failOnLostShare($lastFailure, $options, $source, $destination, $silentDestination !== '', $silentDestination . $silentSource, $attempts);
            }
            return $this->failAfterAttempts(
                $lastFailure ?? Result::fileSystemFailure('no attempt ran'),
                $options,
                $source,
                $destination,
                $attempts,
                retryable: true,
            );
        }

        return Result::successWithObject(new StagedCopy($stagingPath, $readout, $attempts, $verifyFullHash), 'Copied and verified.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the staging copies an earlier run made of `$source` in this folder and never placed.
     *
     * A run that Stop or a crash ended during its copy leaves the partial copy here, and the daily
     * sweep takes it only once it is a day old, so the next copy of the same file removes it first,
     * as {@see OutputTempPathProvider} does for an output. The ledger names every temp file of the
     * source, and a task's output among them can be one a person has yet to accept, so only a file
     * in this folder under a staging copy's name is taken. A copy whose process is alive is that
     * process's work and stays.
     */
    private function removeAbandonedStaging(string $source, string $stagingDirectory, ?int $endedProcess = null): int
    {
        $issued = $this->tempFiles->issuedFor($source);
        if ($issued->isFailure()) {
            $this->logger->warning('Could not read the temp-file ledger for ' . $source . ': ' . $issued->getMessage(), LogCategory::forClass(self::class));

            return 0;
        }
        $removed = 0;
        foreach ($issued->getValue() as $path => $pid) {
            if (!PathNormalizer::equalsOnDisk(dirname($path), $stagingDirectory)
                || !TempDirectoryNames::isStagingCopyName(basename($path))
                || ($pid > 0 && $pid !== $endedProcess && ProcessUtils::isAlive($pid))) {
                continue;
            }
            $existed = is_file(WindowsLongPath::forPhp($path));
            $this->discardStaging($path);
            if ($existed && $this->isReallyGone($path)) {
                $removed++;
                $this->logger->info('Removed the partial copy that an earlier run left of ' . $source . ': ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }

        return $removed;
    }

    /**
     * Removes the staging copies that a run which ended left of `$source` in the `.tmp/` folder
     * beside `$destination`, for a move that will not be made again, and returns how many went.
     *
     * A move that is made again removes them itself, through {@see removeAbandonedStaging()}. A
     * move to the trash that a Reject puts back, or one whose run no longer exists, is never made
     * again, and the daily sweep takes its copy only once it is a day old, so the caller asks.
     * The same rules hold: only a staging copy the ledger names for this file in this folder
     * goes, and one whose process is alive stays. `$endedProcess` is the number of a process the
     * caller knows to have ended by more than its number, as a process's start mark tells, so a
     * copy of that process goes although another process has taken the number since. A folder
     * the app may not write to is left as it is.
     */
    public function removeAbandonedCopies(string $source, string $destination, ?int $endedProcess = null): int
    {
        $stagingDirectory = TempDirectoryNames::outputTempDirectoryFor(dirname($destination));
        if (!is_dir(WindowsLongPath::forPhp($stagingDirectory))
            || $this->refuseUnwritable(TransferOptions::labeled('leftovers'), $stagingDirectory . DIRECTORY_SEPARATOR . TempDirectoryNames::uniqueSegment()) !== null) {
            return 0;
        }
        $removed = $this->removeAbandonedStaging($source, $stagingDirectory, $endedProcess);
        $this->pruneStagingDirectory($stagingDirectory);

        return $removed;
    }

    /**
     * One pass of the copy loop.
     *
     * The loop is not `copy()` or a single `stream_copy_to_stream()`, because the running
     * hash, the sampled windows, the short-write detection and the throttled progress
     * callback all live inside it and none of them can be added to a one-call copy.
     *
     * @return Result<StreamedCopyReadout>
     */
    private function copyBytes(
        string          $source,
        string          $stagingPath,
        TransferOptions $options,
        bool            $verifyFullHash,
    ): Result {
        clearstatcache(true, WindowsLongPath::forPhp($source));
        // Every guarded call in this method clears first. See lastErrorMessage().
        error_clear_last();
        $sourceSize = @filesize(WindowsLongPath::forPhp($source));
        if ($sourceSize === false) {
            return Result::fileSystemFailure(
                'could not read the size of ' . $source . ' (' . $this->lastErrorMessage() . ')',
            )->withCategory(LogCategory::forClass(self::class));
        }

        error_clear_last();
        $in = @fopen(WindowsLongPath::forPhp($source), 'rb');
        if ($in === false) {
            return Result::fileSystemFailure(
                'could not open ' . $source . ' for reading (' . $this->lastErrorMessage() . ')',
            )->withCategory(LogCategory::forClass(self::class));
        }
        // From the open file, which a Windows share answers from the server, and which is the
        // file the bytes come from even when another one takes its name meanwhile.
        $sourceBefore = FileStamp::ofHandle($in);
        if ($sourceBefore !== null) {
            $sourceSize = $sourceBefore->size;
        }

        $out = $this->openStaging($stagingPath, 'wb');
        if ($out === false) {
            fclose($in);
            return Result::fileSystemFailure(
                'could not open ' . LogText::path($stagingPath) . ' for writing (' . $this->lastErrorMessage() . ')',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $windows = $this->windowsFor($sourceSize);
        $windowContexts = [];
        foreach ($windows as $index => $_window) {
            $windowContexts[$index] = hash_init(self::HASH_ALGORITHM);
        }
        $fullContext = $verifyFullHash ? hash_init(self::HASH_ALGORITHM) : null;

        $progress = $options->progressCallback();
        $openedAt = $this->clock->now();
        $lastReportedAt = null;
        $quartersLogged = 0;
        $written = 0;
        $failure = null;

        while (!feof($in)) {
            error_clear_last();
            $chunk = @fread($in, SettingsRegistry::TRANSFER_COPY_CHUNK_BYTES);
            if ($chunk === false) {
                $failure = 'read failed at offset ' . $written . ' of ' . $source
                    . ' (' . $this->lastErrorMessage() . ')';
                break;
            }
            if ($chunk === '') {
                continue;
            }

            error_clear_last();
            $wrote = $this->writeChunk($out, $chunk);
            if ($wrote === false) {
                $failure = 'write failed at offset ' . $written . ' of ' . $stagingPath
                    . ' (' . $this->lastErrorMessage() . ')';
                break;
            }
            if ($wrote < strlen($chunk)) {
                $failure = sprintf(
                    'short write at offset %d of %s: %d of %d bytes (%s)',
                    $written,
                    $stagingPath,
                    $wrote,
                    strlen($chunk),
                    $this->lastErrorMessage(),
                );
                break;
            }

            $this->hashChunkIntoWindows($chunk, $written, $windows, $windowContexts);
            if ($fullContext !== null) {
                hash_update($fullContext, $chunk);
            }

            $written += $wrote;
            $lastReportedAt = $this->reportProgress($progress, $written, $sourceSize, $openedAt, $lastReportedAt);
            $quartersLogged = $this->logQuarterMark(
                $options,
                $source,
                $written,
                $sourceSize,
                $openedAt,
                $quartersLogged,
            );
        }

        // fflush before fsync: the userland buffer has to reach the kernel before the
        // kernel is asked to reach the disk. Neither return decides on its own whether the
        // bytes landed, which is what the size and window checks below are for. A failing
        // fsync is the shape of a share that dropped mid-write, so it is recorded.
        error_clear_last();
        $flushed = $failure === null && @fflush($out);
        $synced = $flushed && @fsync($out);
        fclose($out);
        fclose($in);

        if ($failure !== null) {
            return Result::fileSystemFailure($failure)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$synced) {
            return Result::fileSystemFailure(
                'could not flush ' . LogText::path($stagingPath) . ' to disk (' . $this->lastErrorMessage() . ')',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $windowHashes = [];
        foreach ($windowContexts as $context) {
            $windowHashes[] = hash_final($context);
        }

        return Result::successWithObject(new StreamedCopyReadout(
            $written,
            $sourceSize,
            $windows,
            $windowHashes,
            $fullContext === null ? null : hash_final($fullContext),
            $sourceBefore,
        ), 'Copied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write one chunk, through the injected writer when a test supplied one.
     *
     * @param resource $out
     * @return int|false
     */
    private function writeChunk($out, string $chunk): int|false
    {
        if ($this->chunkWriter !== null) {
            return ($this->chunkWriter)($out, $chunk);
        }

        return @fwrite($out, $chunk);
    }

    /**
     * Where the sampled windows sit: the first, the last, and the rest evenly spaced.
     *
     * The first and the last cover the two shapes a real transfer failure takes: a
     * truncated copy loses the tail and a mis-seeked one loses the head. A file no bigger
     * than one window is covered completely, which makes the default verification exact
     * for every sidecar and subtitle.
     *
     * @return list<array{int, int}>
     */
    private function windowsFor(int $size): array
    {
        if ($size <= 0) {
            return [];
        }

        $windowBytes = SettingsRegistry::TRANSFER_VERIFY_WINDOW_BYTES;
        if ($size <= $windowBytes) {
            return [[0, $size]];
        }

        $count = SettingsRegistry::TRANSFER_VERIFY_WINDOW_COUNT;
        $last = $size - $windowBytes;
        $windows = [];
        $step = intdiv($last, $count - 1);
        for ($index = 0; $index < $count; $index++) {
            $offset = $index === $count - 1 ? $last : $index * $step;
            $length = min($windowBytes, $size - $offset);
            if ($windows !== [] && $windows[count($windows) - 1][0] === $offset) {
                continue;
            }
            $windows[] = [$offset, $length];
        }

        return $windows;
    }

    /**
     * Fold the part of this chunk that falls inside each window into that window's hash.
     *
     * @param list<array{int, int}>       $windows
     * @param array<int, \HashContext>    $contexts
     */
    private function hashChunkIntoWindows(string $chunk, int $chunkOffset, array $windows, array $contexts): void
    {
        $chunkEnd = $chunkOffset + strlen($chunk);

        foreach ($windows as $index => [$offset, $length]) {
            $from = max($offset, $chunkOffset);
            $to = min($offset + $length, $chunkEnd);
            if ($to <= $from) {
                continue;
            }
            hash_update($contexts[$index], substr($chunk, $from - $chunkOffset, $to - $from));
        }
    }

    /**
     * The three checks: the source did not change under the copy, the destination is
     * exactly as long, and the sampled windows agree. A full digest is added when the user
     * turned it on.
     *
     * @return Result<null>
     */
    private function verify(
        string              $source,
        string              $stagingPath,
        StreamedCopyReadout $readout,
        bool                $verifyFullHash,
    ): Result {
        $sourceChange = $this->sourceChange($source, $readout);
        if ($sourceChange !== '') {
            return Result::fileSizeFailure(sprintf('the source changed under the copy: %s: %s', $source, $sourceChange))
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($readout->bytes !== $readout->sourceSizeBefore) {
            return Result::fileSizeFailure(sprintf(
                'the copy wrote %d of %d bytes of %s',
                $readout->bytes,
                $readout->sourceSizeBefore,
                $source,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        clearstatcache(true, WindowsLongPath::forPhp($stagingPath));
        $destinationSize = @filesize(WindowsLongPath::forPhp($stagingPath));
        if ($destinationSize === false || $destinationSize !== $readout->sourceSizeBefore) {
            return Result::fileSizeFailure(sprintf(
                'the copy of %s is %s bytes on disk, not %d',
                $source,
                $destinationSize === false ? 'unreadable' : (string) $destinationSize,
                $readout->sourceSizeBefore,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $windowCheck = $this->verifyWindows($stagingPath, $readout);
        if ($windowCheck->isFailure()) {
            return $windowCheck;
        }

        if (!$verifyFullHash) {
            return Result::success('Verified by size and sampled windows.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $destinationHash = @hash_file(self::HASH_ALGORITHM, WindowsLongPath::forPhp($stagingPath));
        if ($destinationHash === false || $destinationHash !== $readout->fullHash) {
            return Result::fileSystemFailure(sprintf(
                'the full %s digest of the copy of %s does not match the source',
                self::HASH_ALGORITHM,
                $source,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Verified by full hash.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What changed in the source since the copy opened it, by {@see FileStamp}, or '' when
     * nothing did. A source that cannot be read counts as changed.
     */
    private function sourceChange(string $source, StreamedCopyReadout $readout): string
    {
        $now = $this->sourceStampNow($source);
        if ($readout->sourceBefore !== null) {
            return $readout->sourceBefore->changeIn($now);
        }
        if ($now === null) {
            return 'it cannot be read';
        }

        return $now->size === $readout->sourceSizeBefore ? '' : sprintf('it was %d bytes and is %d now', $readout->sourceSizeBefore, $now->size);
    }

    /**
     * The source's stamp now, from a fresh open, because a `stat()` of a path on a Windows share
     * can repeat an answer up to ten seconds old. Null when there is no file to open.
     */
    private function sourceStampNow(string $source): ?FileStamp
    {
        $phpSource = WindowsLongPath::forPhp($source);
        clearstatcache(true, $phpSource);
        $handle = is_file($phpSource) ? @fopen($phpSource, 'rb') : false;
        if ($handle === false) {
            return FileStamp::of($source);
        }
        $stamp = FileStamp::ofHandle($handle);
        fclose($handle);

        return $stamp;
    }

    /**
     * Re-read each sampled window from the closed destination and compare it with the
     * hash taken while the source streamed past.
     *
     * @return Result<null>
     */
    private function verifyWindows(string $stagingPath, StreamedCopyReadout $readout): Result
    {
        if ($readout->windows === []) {
            return Result::success('No windows to check.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($stagingPath), 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure(
                'could not reopen ' . LogText::path($stagingPath) . ' to verify it (' . $this->lastErrorMessage() . ')',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $mismatch = null;
        foreach ($readout->windows as $index => [$offset, $length]) {
            if (@fseek($handle, $offset) !== 0) {
                $mismatch = 'could not seek to offset ' . $offset . ' of ' . $stagingPath;
                break;
            }

            $context = hash_init(self::HASH_ALGORITHM);
            $remaining = $length;
            while ($remaining > 0) {
                $block = @fread($handle, min($remaining, SettingsRegistry::TRANSFER_COPY_CHUNK_BYTES));
                if ($block === false || $block === '') {
                    break;
                }
                hash_update($context, $block);
                $remaining -= strlen($block);
            }

            if ($remaining !== 0 || hash_final($context) !== ($readout->windowHashes[$index] ?? '')) {
                $mismatch = sprintf(
                    'the copy differs from the source in the %d bytes at offset %d',
                    $length,
                    $offset,
                );
                break;
            }
        }

        fclose($handle);

        if ($mismatch !== null) {
            return Result::fileSystemFailure($mismatch)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Sampled windows match.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Put the verified staging file under the real name and, for a move, drop the source.
     *
     * The order is the invariant: the destination becomes complete in one step from a file that
     * is already verified, it is synced so the new name survives a power cut, the source is asked
     * once more whether it is the file that was copied, and only then does it stop existing.
     *
     * A destination the caller did not say to overwrite is never replaced, also by a file that
     * arrived during the copy, through {@see placeWithoutReplacing()}.
     *
     * Null means the swap stands; anything else is the failure to hand back.
     *
     * @return Result<TransferReport>|null
     */
    private function swapIntoPlace(
        string              $source,
        string              $stagingPath,
        string              $destination,
        TransferOptions     $options,
        bool                $unlinkSource,
        StreamedCopyReadout $readout,
    ): ?Result {
        if ($options->preserveMtime) {
            $mtime = $readout->sourceBefore->mtime ?? @filemtime(WindowsLongPath::forPhp($source));
            if ($mtime !== false) {
                @touch(WindowsLongPath::forPhp($stagingPath), $mtime);
            }
        }

        // Only an overwrite can replace a file, so only an overwrite has one it cannot give back.
        $destinationExisted = $options->overwrite
            && (file_exists(WindowsLongPath::forPhp($destination)) || is_link(WindowsLongPath::forPhp($destination)));

        if ($options->overwrite) {
            $this->readers?->letGoOf($destination);
        }
        error_clear_last();
        $notPlaced = $options->overwrite
            ? (@rename(WindowsLongPath::forPhp($stagingPath), WindowsLongPath::forPhp($destination)) ? null : $this->lastErrorMessage())
            : $this->placeWithoutReplacing($stagingPath, $destination);
        if ($notPlaced !== null) {
            $this->discardStaging($stagingPath);
            return Result::fileSystemFailure(sprintf(
                '%s: the verified copy of %s could not be moved into place at %s (%s); '
                . 'the original is untouched.',
                LogText::name($options->label),
                $source,
                $destination,
                $notPlaced,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        // The staging file is now the destination, so its ledger row has nothing left
        // to describe.
        if ($this->isReallyGone($stagingPath)) {
            $this->forgetStaging($stagingPath);
        }

        $unsynced = $this->syncPlaced($destination);
        if ($unsynced !== null) {
            return $this->undoPlacement($source, $destination, $options, $destinationExisted, sprintf(
                'the copy could not be synced to disk (%s)',
                $unsynced,
            ));
        }

        if (!$unlinkSource) {
            return null;
        }

        return $this->removeCopiedSource($source, $destination, $options, $destinationExisted, $readout);
    }

    /**
     * Deletes the source of a move whose copy is in place, once it is still the file that was
     * copied. A delete that fails is undone only while the source is provably there, because a
     * source that another program removed, or whose delete answered after the share dropped it,
     * leaves the copy as the only one.
     *
     * @return Result<TransferReport>|null
     */
    private function removeCopiedSource(
        string              $source,
        string              $destination,
        TransferOptions     $options,
        bool                $destinationExisted,
        StreamedCopyReadout $readout,
    ): ?Result {
        $now = $this->sourceStampNow($source);
        if ($now !== null) {
            $change = $readout->sourceBefore?->changeIn($now) ?? '';
            if ($change !== '') {
                return $this->undoPlacement($source, $destination, $options, $destinationExisted, sprintf(
                    'the source changed after it was copied: %s',
                    $change,
                ));
            }

            $this->readers?->letGoOf($source);
            error_clear_last();
            if ($this->removeSource($source)) {
                return null;
            }
            $refusal = $this->lastErrorMessage();
            clearstatcache(true, WindowsLongPath::forPhp($source));
            if (is_file(WindowsLongPath::forPhp($source))) {
                return $this->keepSource($source, $destination, $options, $destinationExisted, $refusal);
            }
        }

        if ($this->isReallyGone($source)) {
            $this->logger->notice(sprintf(
                '%s: %s was gone when the move came to remove it, so the copy at %s is the file now.',
                LogText::name($options->label),
                $source,
                $destination,
            ), LogCategory::forClass(self::class));

            return null;
        }

        return Result::fileSystemFailure(sprintf(
            '%s: copied %s to %s, but the source could not be removed and its folder does not answer. '
            . 'The copy is kept, so check both places before removing either.',
            LogText::name($options->label),
            $source,
            $destination,
        ))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Answers a source that is still there after its delete failed. What to do depends on what
     * the destination replaced:
     *
     *  - Nothing, the ordinary move. Removing the destination restores the state before the
     *    call, and the source is still the file of record.
     *  - Something, an overwrite. The file the destination replaced is already gone, so
     *    removing the destination would destroy data rather than restore any. The transfer
     *    stands and the leftover source is reported instead.
     *
     * @return Result<TransferReport>|null
     */
    private function keepSource(string $source, string $destination, TransferOptions $options, bool $destinationExisted, string $refusal): ?Result
    {
        if (!$destinationExisted) {
            return $this->undoPlacement($source, $destination, $options, false, sprintf('could not remove the source (%s)', $refusal));
        }

        $this->logger->warning(sprintf(
            '%s: %s was replaced by a verified copy of %s, but the source could not be removed (%s). '
            . 'The destination is correct; the source is a leftover duplicate.',
            LogText::name($options->label),
            $destination,
            $source,
            $refusal,
        ), LogCategory::forClass(self::class));

        return null;
    }

    /**
     * Takes a placed copy away again, so the source stays the file of record, and returns the
     * failure that says why. A copy that replaced a file stays, because removing it would lose
     * that file too, and the failure says both are there.
     *
     * @return Result<TransferReport>
     */
    private function undoPlacement(string $source, string $destination, TransferOptions $options, bool $destinationExisted, string $why): Result
    {
        if ($destinationExisted) {
            return Result::fileSystemFailure(sprintf(
                '%s: copied %s over %s, but %s. Both are kept.',
                LogText::name($options->label),
                $source,
                $destination,
                $why,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        @unlink(WindowsLongPath::forPhp($destination));

        return Result::fileSystemFailure(sprintf(
            '%s: copied %s to %s, but %s; the move was undone.',
            LogText::name($options->label),
            $source,
            $destination,
            $why,
        ))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a verified staging file the destination's name only while that name is free, and
     * returns why it could not, or null once it is there.
     *
     * A hard link is the step that cannot replace: it fails when the name is taken, on every
     * platform, so a file that arrives at any moment before it is kept. The staging name is then
     * removed. Where links are not available, as on FAT, exFAT and a macOS SMB mount, the name is
     * asked once more right before a rename that would replace it, which leaves a moment rather
     * than the minutes of the copy. An NFS link whose answer was lost and sent again reports the
     * name taken by the file itself, which counts as placed.
     */
    private function placeWithoutReplacing(string $stagingPath, string $destination): ?string
    {
        $phpStaging = WindowsLongPath::forPhp($stagingPath);
        $phpDestination = WindowsLongPath::forPhp($destination);

        error_clear_last();
        if (!@link($phpStaging, $phpDestination)) {
            $linkRefusal = $this->lastErrorMessage();
            clearstatcache(true, $phpDestination);
            $taken = file_exists($phpDestination) || is_link($phpDestination);
            if ($taken && !self::isSameInode($stagingPath, $destination)) {
                return 'a file arrived at that name while the copy was made, and it is kept';
            }
            if (!$taken) {
                $this->logger->debug(
                    sprintf('No link places %s (%s), so its name is asked once more before the rename.', $destination, $linkRefusal),
                    LogCategory::forClass(self::class),
                );
                error_clear_last();

                return @rename($phpStaging, $phpDestination) ? null : $this->lastErrorMessage();
            }
        }

        error_clear_last();
        if (!@unlink($phpStaging) && !$this->isReallyGone($stagingPath)) {
            $this->logger->warning(sprintf(
                NameMark::fromStars('The staging name %s stayed after the copy took the name %s (%s). It is a second name of that file, and *Clean Up Tabularr Data* removes it.'),
                LogText::path($stagingPath),
                $destination,
                $this->lastErrorMessage(),
            ), LogCategory::forClass(self::class));
        }

        return null;
    }

    /**
     * Waits until the disk holds what was written into the file, and says whether the system refused that.
     * Windows syncs a file only through a handle that may write, so a file that does not open so is left alone.
     */
    public function syncToDisk(string $path): bool
    {
        $handle = @fopen(WindowsLongPath::forPhp($path), HostPlatform::current() === HostPlatform::Windows ? 'r+b' : 'rb');
        if ($handle === false) {
            return true;
        }
        $synced = @fsync($handle);
        fclose($handle);

        return $synced;
    }

    /** True when both paths name one file by device and inode. A filesystem that numbers no files says no. */
    public static function isSameInode(string $first, string $second): bool
    {
        $a = @stat(WindowsLongPath::forPhp($first));
        $b = @stat(WindowsLongPath::forPhp($second));

        return $a !== false && $b !== false && (int) $a['ino'] !== 0 && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
    }

    /** Deletes the source of a move, and says whether the system said it did. A test scripts the answer. */
    protected function removeSource(string $source): bool
    {
        return @unlink(WindowsLongPath::forPhp($source));
    }

    /**
     * Syncs a copy that was just placed, so its new name is on disk before its source goes, and
     * returns why it could not, or null. A test scripts the answer.
     *
     * The rename is what a power cut can lose, and Linux and macOS keep it with the folder, so the
     * folder is synced too. A folder some filesystems will not sync is no failure, because the
     * system does not say which refusal that was. A file that will not open is left as the copy loop
     * synced it, as {@see syncToDisk()} says.
     */
    protected function syncPlaced(string $destination): ?string
    {
        if (!$this->syncToDisk($destination)) {
            return 'the system would not write it to disk';
        }
        if (HostPlatform::current() === HostPlatform::Windows) {
            return null;
        }

        $folder = @fopen(WindowsLongPath::forPhp(\dirname($destination)), 'rb');
        if ($folder !== false) {
            if (!@fsync($folder)) {
                $this->logger->debug('The folder of ' . $destination . ' could not be synced. Some filesystems do not sync folders.', LogCategory::forClass(self::class));
            }
            fclose($folder);
        }

        return null;
    }

    /**
     * Call the caller's progress callback, but only once the transfer has been running
     * long enough to be worth reporting and never more than once per interval.
     *
     * The throttle is here rather than in every consumer downstream, because frequent
     * real-time updates slow task processing and a rule that lives in one place stays
     * true.
     *
     * @param (callable(int, int): void)|null $progress
     * @return float|null The new "last reported at", to be passed back on the next call.
     */
    private function reportProgress(
        ?callable $progress,
        int       $bytesDone,
        int       $bytesTotal,
        float     $openedAt,
        ?float    $lastReportedAt,
    ): ?float {
        if ($progress === null) {
            return $lastReportedAt;
        }

        $now = $this->clock->now();
        if ($now - $openedAt < SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS) {
            return $lastReportedAt;
        }
        if ($lastReportedAt !== null
            && $now - $lastReportedAt < SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS) {
            return $lastReportedAt;
        }

        $progress($bytesDone, $bytesTotal);

        return $now;
    }

    /**
     * One INFO line per quarter of a transfer that ran long enough to be worth narrating.
     *
     * The line is per quarter, gated on the same silence window as the live callback. A
     * line per chunk buries the log of a job that copied a 40 GB file under five thousand
     * lines saying nothing, while three lines leave the copy legible after the fact.
     *
     * @return int The number of quarters logged so far, to be passed back on the next call.
     */
    private function logQuarterMark(
        TransferOptions $options,
        string          $source,
        int             $bytesDone,
        int             $bytesTotal,
        float           $openedAt,
        int             $quartersLogged,
    ): int {
        if ($bytesTotal <= 0
            || $this->clock->now() - $openedAt < SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS) {
            return $quartersLogged;
        }

        $quarter = (int) floor(($bytesDone / $bytesTotal) * 4);
        if ($quarter <= $quartersLogged || $quarter > 4) {
            return $quartersLogged;
        }

        $this->logger->debug(sprintf(
            '%s: %d%% of %s copied (%d of %d bytes).',
            LogText::name($options->label),
            $quarter * 25,
            $source,
            $bytesDone,
            $bytesTotal,
        ), LogCategory::forClass(self::class));

        return $quarter;
    }

    /**
     * Which failures a retry cannot change.
     *
     * No space and permission denied are the two, because waiting does not create a
     * filesystem or grant a right. Everything else is transient by default, including an
     * `EIO`, a share that blinked, a timed-out mount and an `fopen` that returned false
     * once. That is the safe direction: retrying a permanent failure costs a minute, while
     * giving up on a transient one costs the whole task.
     *
     * @param Result<mixed>|null $failure
     */
    private function isPermanent(?Result $failure, string $stagingDirectory): bool
    {
        if ($failure === null) {
            return false;
        }

        $message = strtolower($failure->getMessage());

        $outOfSpace = str_contains($message, 'no space left')
            || str_contains($message, 'not enough space')
            || str_contains($message, 'disk full')
            || str_contains($message, 'enospc');
        if ($outOfSpace) {
            return true;
        }

        $denied = str_contains($message, 'permission denied')
            || str_contains($message, 'access is denied')
            || str_contains($message, 'eacces');
        if ($denied) {
            return true;
        }

        // A filesystem that filled up under the copy does not always say so. On some
        // shares the only symptom is a short write, or a `false` from `fwrite()` with a
        // message naming neither space nor a right. The free space is the second signal,
        // and it is independent of how the platform words its errno.
        $writeFailed = str_contains($message, 'short write') || str_contains($message, 'write failed');
        if (!$writeFailed) {
            return false;
        }

        $free = @disk_free_space(WindowsLongPath::forPhp($stagingDirectory));

        return $free !== false && $free < (float) SettingsRegistry::TRANSFER_COPY_CHUNK_BYTES;
    }

    /**
     * The failure the caller sees after the ladder ran out, naming both paths, the
     * attempts and which check actually failed.
     *
     * @param Result<mixed> $lastFailure
     * @return Result<never>
     */
    private function failAfterAttempts(
        Result          $lastFailure,
        TransferOptions $options,
        string          $source,
        string          $destination,
        int             $attempts,
        bool            $retryable,
    ): Result {
        return Result::fileSystemFailure($this->afterAttemptsMessage($lastFailure, $options, $source, $destination, $attempts, $retryable))
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The message of {@see failAfterAttempts()}, which also follows the sentences of a copy whose
     * share stopped answering, for the log.
     *
     * @param Result<mixed> $lastFailure
     */
    private function afterAttemptsMessage(
        Result          $lastFailure,
        TransferOptions $options,
        string          $source,
        string          $destination,
        int             $attempts,
        bool            $retryable,
    ): string {
        // "The original is untouched." is a claim about `$source`, and on the install hop
        // the source is the processed output rather than the user's file. It is left off
        // there, and installNewVersion(), which knows where the original is, says so
        // itself.
        return sprintf(
            '%s: failed to copy %s to %s after %s%s: %s.%s',
            $options->label,
            $source,
            $destination,
            CountFormatter::withNoun($attempts, 'attempt', 'attempts'),
            $retryable ? '' : ' (not retried: retrying cannot change this)',
            $lastFailure->getMessage(),
            $options->isInstallHop() ? '' : ' The original is untouched.',
        );
    }

    /**
     * The failure of a copy during which the server of a share at one end stopped answering.
     *
     * Its first line says so to a person in whole sentences, with what they can do, and names the
     * share and the folder on it, because the PHP warning, such as "Host is down" or on Windows
     * "No such file or directory", says neither. The end that is on the share is the destination
     * when the failed call named the staging folder or the destination's share does not answer,
     * and the source otherwise. The second line is the message that {@see afterAttemptsMessage()}
     * gives, for the log.
     *
     * @param Result<mixed> $lastFailure The last attempt's failure.
     * @param string        $share       The share at that end, or '' when the mount table does not name it.
     * @return Result<never>
     */
    private function failOnLostShare(
        Result          $lastFailure,
        TransferOptions $options,
        string          $source,
        string          $destination,
        bool            $atDestination,
        string          $share,
        int             $attempts,
    ): Result {
        $folder = $atDestination ? dirname($destination) : dirname($source);
        $original = $options->isInstallHop() ? '' : ', and the original is untouched';
        $sentence = $share === ''
            ? sprintf('The share that holds %s stopped answering during the copy, so the file was not copied%s%s. ', $folder, $atDestination ? ' there' : '', $original)
            : sprintf('The share %s stopped answering during the copy, so the file was not copied%s%s. ', $share, $atDestination ? ' to ' . $folder : ' from ' . $folder, $original);
        $technical = $this->afterAttemptsMessage($lastFailure, $options, $source, $destination, $attempts, retryable: true);

        return Result::fileSystemFailure(
            $sentence . 'Check that the server of the share is on and that the computer Tabularr runs on can reach it, '
            . 'then run the task again, which removes the partial copy and copies the file again.' . "\n" . $technical,
        )
            ->withFailureReason(TransferFailure::ShareStoppedAnswering)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Sleep out the backoff for the attempt that just failed. */
    private function waitBeforeRetry(int $attemptsSoFar): void
    {
        $backoff = SettingsRegistry::TRANSFER_RETRY_BACKOFF_SECONDS;
        $seconds = $backoff[$attemptsSoFar - 1] ?? $backoff[count($backoff) - 1] ?? 0;
        if ($seconds <= 0) {
            return;
        }

        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);
            return;
        }

        sleep($seconds);
    }

    /**
     * Removes a staging file that will never be used. Its absence is the success case.
     *
     * The ledger row is dropped only when the file is provably gone. A file the filesystem
     * would not delete keeps its row, which lets the cleanup task reclaim it without
     * waiting for a scan to walk that folder.
     *
     * `is_file()` answering false is not that proof, and the failure this method exists
     * for is where it lies. Measured with an NFS export withdrawn mid-copy and
     * 1,149,239,296 bytes on the server the whole time: `is_file()`, `file_exists()`,
     * `is_dir()` and `stat()` all answer false against the stale handle, and no unlink is
     * attempted. Believing them drops the row for a file that is still there, which leaves
     * the ledger empty for the one transfer it exists for.
     */
    private function discardStaging(string $stagingPath): void
    {
        if (is_file(WindowsLongPath::forPhp($stagingPath))) {
            @unlink(WindowsLongPath::forPhp($stagingPath));
        }

        if ($this->isReallyGone($stagingPath)) {
            $this->forgetStaging($stagingPath);
        }
    }

    /**
     * Is this file really gone, or is it only the filesystem that is not answering?
     *
     * `is_file()` cannot tell the two apart, and the failure this question exists for is
     * where it lies. The directory can: `scandir()` returns an array for a directory that
     * is empty and `false` for one it cannot read. An absence a directory reports is an
     * absence, while an absence from a directory that will not answer is nothing at all. A
     * directory that was itself removed also answers false, which keeps the row. That is
     * the safe direction, since a row for a file that is gone costs the cleanup task one
     * failed unlink.
     */
    private function isReallyGone(string $path): bool
    {
        if ($this->absenceProbe !== null) {
            return ($this->absenceProbe)($path);
        }

        clearstatcache(true, WindowsLongPath::forPhp($path));
        if (is_file(WindowsLongPath::forPhp($path))) {
            return false;
        }

        return is_array(@FolderListing::scan(WindowsLongPath::forPhp(\dirname($path))));
    }

    /**
     * Records a staging file in the temp-file ledger, so an abandoned one can be reclaimed.
     *
     * A ledger the app cannot write is a reason to log and not a reason to refuse a
     * transfer the user asked for.
     */
    private function rememberStaging(string $stagingPath, string $source): void
    {
        $remembered = $this->tempFiles->remember($stagingPath, $source);
        if ($remembered->isFailure()) {
            $this->logger->warning(
                'Could not record the staging file in the temp-file ledger: '
                . $remembered->getMessage(),
                LogCategory::forClass(self::class),
            );
        }
    }

    /** Drop a staging file's ledger row once the file itself is gone. */
    private function forgetStaging(string $stagingPath): void
    {
        $forgotten = $this->tempFiles->forget($stagingPath);
        if ($forgotten->isFailure()) {
            $this->logger->warning(
                'Could not drop the staging file from the temp-file ledger: '
                . $forgotten->getMessage(),
                LogCategory::forClass(self::class),
            );
        }
    }

    /** Whether a folder a file waits in holds its `.ignore` file already. */
    public function waitingFolderIsMarked(string $directory): bool
    {
        return is_file(WindowsLongPath::forPhp($directory . DIRECTORY_SEPARATOR . WaitingFolders::IGNORE_FILE));
    }

    /**
     * Writes the empty `.ignore` file into a folder a file waits in that has none, with the group and
     * mode its folder implies, and answers whether the folder has one now. Any other folder, a folder
     * that is not there, and a link are left alone, and an `.ignore` file that is there is never
     * written over. {@see WaitingFolders} says why the file is there.
     */
    public function markWaitingFolder(string $directory): bool
    {
        if (!WaitingFolders::isWaitingFolder($directory) || FilesystemLink::isLink($directory) || !is_dir(WindowsLongPath::forPhp($directory))) {
            return false;
        }
        $file = $directory . DIRECTORY_SEPARATOR . WaitingFolders::IGNORE_FILE;
        $phpFile = WindowsLongPath::forPhp($file);
        if (is_file($phpFile)) {
            return true;
        }
        // The x mode never replaces a file another process wrote a moment before.
        $handle = @fopen($phpFile, 'x');
        if ($handle === false) {
            return is_file($phpFile);
        }
        fclose($handle);
        $note = $this->inheritedPermissions->settlePlacedFile($file, null);
        if ($note !== '') {
            $this->logger->notice($note, LogCategory::forClass(self::class));
        }

        return true;
    }

    /**
     * Removes a folder a file waits in that holds nothing but its `.ignore` file, the file first,
     * and answers whether the folder is gone.
     *
     * A folder that holds anything else, a person's own file included, keeps its file and stays.
     * When a file arrives between the removal of the `.ignore` file and the folder's, `rmdir()`
     * refuses the folder, which gets its `.ignore` file again, so the file that arrived never waits
     * in a folder without one.
     */
    public function removeEmptyWaitingFolder(string $directory): bool
    {
        if (!WaitingFolders::isWaitingFolder($directory) || FilesystemLink::isLink($directory)) {
            return false;
        }
        $phpDirectory = WindowsLongPath::forPhp($directory);
        if (!is_dir($phpDirectory)) {
            return true;
        }
        $entries = @FolderListing::scan($phpDirectory);
        if ($entries === false || !WaitingFolders::holdsNothingElse($entries)) {
            return false;
        }
        @unlink(WindowsLongPath::forPhp($directory . DIRECTORY_SEPARATOR . WaitingFolders::IGNORE_FILE));
        if (@rmdir($phpDirectory)) {
            return true;
        }
        $this->markWaitingFolder($directory);

        return false;
    }

    /**
     * Drop the staging directory once it is empty, so library folders do not accumulate
     * empty `.tmp` directories. Only a directory that holds nothing but its `.ignore` file goes,
     * so a worker that just staged into it keeps it, which is not an error and is not reported.
     */
    private function pruneStagingDirectory(string $stagingDirectory): void
    {
        $this->removeEmptyWaitingFolder($stagingDirectory);
    }

    /**
     * Log the outcome at the level that says something, and hand the report to the caller.
     *
     * A stream copy logs at INFO because it says the install is on the slow path. That is
     * a property of how the machine is laid out, so it belongs in the log of every task
     * that meets it rather than only in a debug session.
     *
     * @return Result<TransferReport>
     */
    private function report(TransferReport $report, string $source, string $destination): Result
    {
        $line = $report->describe($source, $destination);

        if ($report->attempts > 1) {
            $this->logger->warning($line, LogCategory::forClass(self::class));
        } elseif ($report->permissions !== '') {
            // A notice keeps it in the task log and off Events, because a share that ignores
            // groups would otherwise add a row for every file.
            $this->logger->notice($line, LogCategory::forClass(self::class));
        } elseif ($report->method === TransferMethod::StreamCopy) {
            $this->logger->info($line, LogCategory::forClass(self::class));
        } else {
            $this->logger->debug($line, LogCategory::forClass(self::class));
        }

        return Result::successWithObject($report, $line, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round(($this->clock->now() - $startedAt) * 1000);
    }

    /**
     * The message PHP recorded for the suppressed warning that just fired, if any.
     *
     * error_get_last() is process-wide and returns the most recent diagnostic from
     * anywhere, so every caller clears it immediately before the operation it guards.
     * Without that the message names whatever ran last: a full disk has been reported as a
     * failure to read /sys/fs/cgroup/memory/memory.limit_in_bytes, and as "no error
     * reported".
     */
    private function lastErrorMessage(): string
    {
        $error = error_get_last();

        return $error === null ? 'no error reported' : $error['message'];
    }
}
