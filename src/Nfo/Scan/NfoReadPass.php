<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Config\InstallationId;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Scanner\ScanTitlePathCache;
use App\MediaInfo\Services\SilentShareBudget;
use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoDocument;
use App\Nfo\Reading\NfoFileReader;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoReading;
use App\Nfo\Reading\NfoReadRefusal;
use App\Nfo\Reading\NfoState;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoFileRow;
use App\Nfo\Storage\NfoHeldValues;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoValueChange;
use App\Nfo\Storage\NfoValueWriter;
use App\Nfo\Writing\NfoFiller;

/**
 * Reads the NFO files that owe a read, and joins the files of titles a scan changed again.
 *
 * Files are read outside any transaction and written a batch at a time, so a share that is slow
 * holds no lock. A read stays owed until it is written, so a run that stops, a file that cannot be
 * read, and storage that is away leave it to the next scan of their folders. A file that can never
 * be read is opened once per scan, as a file with no edge hash is. What a file says takes many
 * times its bytes, so a batch that holds as many as the largest file may is written at once.
 */
class NfoReadPass
{
    public function __construct(
        private readonly NfoWalkFactory $walks,
        private readonly NfoFileReader $reader,
        private readonly NfoFileRepository $files,
        private readonly NfoValueWriter $values,
        private readonly NfoJoin $join,
        private readonly NfoIdChanges $idChanges,
        private readonly MediaWriteTransaction $transaction,
        private readonly ScanTitlePathCache $titlePaths,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly NfoStorage $storage,
        private readonly InstallationId $installation,
    ) {}

    /**
     * Reads what the scope owes, then joins the files of the changed titles that were read
     * before. No folder and no file is every library.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @param list<string> $changedTitlePaths the scan's changed-title ledger
     * @param list<string> $unread folders and files the scan could not read, whose NFO files wait
     * @param string|null $owedSince when given, the pass reads only the files owed at or after it,
     *        which are those a walk that began then found new or changed. The walk of the folders
     *        that changed during a scan passes it, because the scan's own pass has tried every
     *        file owed before, and a file that cannot be read is opened once per scan.
     * @return Result<int> The files read.
     */
    public function run(array $directories, array $files, array $changedTitlePaths, array $unread, WorkProgressListener $progress, ?string $owedSince = null): Result
    {
        $paths = $this->walks->paths();
        if (!$paths->anyNoted()) {
            return Result::successWithInt(0, 'No library path reads its NFO files.', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
        }

        $this->joinTitles($changedTitlePaths);
        $beside = [];
        foreach ($files as $file) {
            foreach ([$file, ...NfoRole::pathsBeside($file, $this->titlePaths->resolve($file), $paths->notedKindOf(dirname($file)))] as $path) {
                $beside[$path] = $path;
            }
        }
        foreach ($directories as $directory) {
            $titlePath = $paths->kindOf($directory) === MediaKind::Music ? $this->titlePaths->resolve($directory . '/artist.nfo') : '';
            if ($titlePath !== '' && $titlePath !== $directory . '/artist.nfo') {
                $above = NfoRole::artistPathAbove($titlePath);
                $beside[$above] = $above;
            }
        }
        $files = array_values($beside);
        $count = $this->files->countOwed($directories, $files, $owedSince);
        if ($count->isFailure() || $count->getValue() === 0) {
            return $count;
        }

        // Without its own name the pass cannot tell its files from another installation's, so it reads none.
        $installation = $this->installation->value();
        $place = $this->installation->place();
        if ($installation->isFailure()) {
            return $installation;
        }
        // The files Tabularr filled tags into are judged again where their bytes changed or moved.
        $filled = $this->files->filledHashes();
        if ($filled->isFailure()) {
            return $filled;
        }
        $filledIds = $filled->getValue();
        $filledByHash = array_flip(array_filter($filledIds, static fn(?string $hash): bool => $hash !== null));
        $total = $count->getValue();
        $progress->advance(0, $total);
        $shares = null;
        $links = $this->walks->links();
        $done = 0;
        $read = 0;
        $failed = 0;
        $waiting = 0;
        $after = '';
        do {
            $batch = $this->files->owedAfter($directories, $files, $after, SettingsRegistry::NFO_READ_BATCH, $owedSince);
            if ($batch->isFailure()) {
                return $batch;
            }
            $readings = [];
            $leadOut = [];
            $bytes = 0;
            foreach ($batch->getValue() as $row) {
                $after = $row->path;
                $progress->advance(min(++$done, $total), $total, basename($row->path));
                // A path turned off since the walk is read no more, and one on storage that is away
                // or stopped answering waits for the next scan.
                if (!$paths->notes($row->path) || self::isBeneathAny($row->path, $unread)) {
                    continue;
                }
                if ($shares?->holderOf($row->path) !== null) {
                    $waiting++;
                    continue;
                }
                $startedAt = $this->clock->now();
                $outcome = $this->reader->read($row->path, $links->target(...), $installation->getValue(), $filledIds !== [], $place);
                if ($outcome->isFailure() && $outcome->getFailureReason() === NfoReadRefusal::LinkLeadsOut) {
                    $leadOut[] = $row->id;
                    continue;
                }
                if ($outcome->isFailure()) {
                    $named = ++$failed <= SettingsRegistry::NFO_READ_FAILURES_LOGGED;
                    $outcome->withLogLevel($named ? $outcome->getLogLevel() : LogLevel::Debug)->log($this->resultHandler, __METHOD__);
                    $shares ??= new SilentShareBudget();
                    $this->spend($shares, $row->path, $this->clock->now() - $startedAt);
                    continue;
                }
                $reading = $outcome->log($this->resultHandler, __METHOD__)->getValue();
                $refilled = $this->refilled($row, $reading, $filledIds, $filledByHash);
                $reading = $reading->withoutBytes();
                $readings[] = [$row, $paths->reads($row->path) || $reading->byTabularr ? $reading : $reading->withoutValues(), $refilled];
                $bytes += $reading->hash === null ? 0 : $reading->size;
                if ($bytes >= NfoLimits::FILE_BYTES) {
                    $read += $this->write($readings);
                    $readings = [];
                    $bytes = 0;
                }
            }
            $read += $this->write($readings);
            $this->dropLinks($leadOut);
        } while (count($batch->getValue()) === SettingsRegistry::NFO_READ_BATCH);

        $this->reportUnread($failed, $waiting);
        $this->logger->verbose(
            sprintf('Read %s.', CountFormatter::withNoun($read, 'NFO file', 'NFO files')),
            LogChannel::LIBRARY_SCAN,
        );

        return Result::successWithInt($read, '', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
    }

    /**
     * Reads every file of the scope a walk has no reason to read, because its size and
     * modification time are the ones stored, and writes again only a file whose content differs
     * from what was read before, which Deep Scan & Update runs. A file whose content is the same
     * writes nothing, its read time included, so a recheck of an unchanged library writes no row.
     *
     * A file that cannot be read is left as it is for the next scan, and storage that stops
     * answering is given up for the rest of the pass, as a read of owed files does.
     *
     * @param array<array-key, string> $directories
     * @param array<array-key, string> $files
     * @param list<string> $unread folders and files the scan could not read, whose NFO files wait
     * @return Result<array{checked: int, corrected: int}> The files read and compared, and those written again.
     */
    public function recheck(array $directories, array $files, array $unread, WorkProgressListener $progress): Result
    {
        $none = ['checked' => 0, 'corrected' => 0];
        $paths = $this->walks->paths();
        if (!$paths->anyNoted()) {
            return Result::successWithArray($none, 'No library path reads its NFO files.', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
        }
        $count = $this->files->countSettled($directories, $files);
        if ($count->isFailure() || $count->getValue() === 0) {
            return $count->isFailure() ? $count : Result::successWithArray($none, '', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
        }
        $installation = $this->installation->value();
        if ($installation->isFailure()) {
            return $installation;
        }
        $filled = $this->files->filledHashes();
        if ($filled->isFailure()) {
            return $filled;
        }
        $place = $this->installation->place();
        $filledIds = $filled->getValue();
        $filledByHash = array_flip(array_filter($filledIds, static fn(?string $hash): bool => $hash !== null));
        $total = $count->getValue();
        $progress->advance(0, $total);
        $links = $this->walks->links();
        $shares = null;
        $done = 0;
        $checked = 0;
        $corrected = 0;
        $failed = 0;
        $waiting = 0;
        $after = '';
        do {
            $batch = $this->files->settledAfter($directories, $files, $after, SettingsRegistry::NFO_READ_BATCH);
            if ($batch->isFailure()) {
                return $batch;
            }
            $readings = [];
            foreach ($batch->getValue() as $row) {
                $after = $row->path;
                $progress->advance(min(++$done, $total), $total, basename($row->path));
                if (!$paths->notes($row->path) || self::isBeneathAny($row->path, $unread)) {
                    continue;
                }
                if ($shares?->holderOf($row->path) !== null) {
                    $waiting++;
                    continue;
                }
                $startedAt = $this->clock->now();
                $outcome = $this->reader->read($row->path, $links->target(...), $installation->getValue(), $filledIds !== [], $place);
                if ($outcome->isFailure()) {
                    // A link that leads out of the libraries now is the walk's to settle.
                    if ($outcome->getFailureReason() !== NfoReadRefusal::LinkLeadsOut) {
                        $failed++;
                        $shares ??= new SilentShareBudget();
                        $this->spend($shares, $row->path, $this->clock->now() - $startedAt);
                    }
                    continue;
                }
                $checked++;
                $reading = $outcome->getValue();
                // A file whose values this path does not read is stored without them, under the
                // unread hash of its bytes, so it is compared in that form.
                $kept = $paths->reads($row->path) || $reading->byTabularr ? $reading : $reading->withoutValues();
                if ($reading->hash === null || $kept->hash === $row->contentHash) {
                    continue;
                }
                $refilled = $this->refilled($row, $reading, $filledIds, $filledByHash);
                $readings[] = [$row, $kept->withoutBytes(), $refilled];
            }
            $corrected += $this->write($readings);
        } while (count($batch->getValue()) === SettingsRegistry::NFO_READ_BATCH);

        $this->reportUnread($failed, $waiting);
        $this->logger->verbose(sprintf(
            'Rechecked %s and read %s again whose content had changed.',
            CountFormatter::withNoun($checked, 'NFO file', 'NFO files'),
            CountFormatter::withNoun($corrected, 'file', 'files'),
        ), LogChannel::LIBRARY_SCAN);

        return Result::successWithArray(['checked' => $checked, 'corrected' => $corrected], '', LogLevel::Debug)->withCategory(LogChannel::LIBRARY_SCAN);
    }

    /**
     * The tags Fill Missing Tags added that stand in the file now, as stored, null where none do, or false
     * where the record stays as it is. A file that moved takes the record of the file its bytes were.
     *
     * @param array<int, string|null> $filledIds the hash of each filled file, by its id
     * @param array<string, int> $filledByHash the id of a filled file, by its hash
     */
    private function refilled(NfoFileRow $row, NfoReading $reading, array $filledIds, array $filledByHash): string|false|null
    {
        if ($reading->bytes === null || $reading->hash === null || $reading->byTabularr || $row->role === null || $reading->hash === $row->contentHash) {
            return false;
        }
        $from = array_key_exists($row->id, $filledIds) ? $row->id : ($filledByHash[$reading->hash] ?? null);
        $json = $from === null ? null : $this->files->filledOf($from)->log($this->resultHandler, __METHOD__);
        if ($json === null || $json->isFailure() || $json->getValue() === '') {
            return false;
        }
        $standing = NfoFiller::standing($reading->bytes, $row->role->root(), NfoFiller::records($json->getValue()));

        return match (true) {
            $standing === null => false,
            $standing === []   => null,
            default            => Json::encodeStored($standing),
        };
    }

    /**
     * Settles the reads of links that lead out of the libraries since the walk, and drops what was
     * read of them. The walk counts them in the log.
     *
     * @param list<int> $ids
     */
    private function dropLinks(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $dropped = $this->transaction->run(fn(): Result => $this->idChanges->around($ids, function () use ($ids): Result {
            $lost = $this->files->markGone($ids, DbClock::now());

            return $lost->isFailure() ? $lost : $this->join->chooseWinnersAfter($lost->getValue());
        }));
        if ($dropped instanceof Result) {
            $dropped->log($this->resultHandler, __METHOD__);
        }
    }

    /** Counts what the pass left unread, because the files past the first few are not named. */
    private function reportUnread(int $failed, int $waiting): void
    {
        if ($failed > 0) {
            $this->logger->notice(sprintf(
                '%s could not be read. The next scan tries %s again.',
                CountFormatter::withNoun($failed, 'NFO file', 'NFO files'),
                $failed === 1 ? 'it' : 'them',
            ), LogChannel::LIBRARY_SCAN);
        }
        if ($waiting > 0) {
            $this->logger->notice(sprintf(
                '%s on storage that stopped answering %s for the next scan.',
                CountFormatter::withNoun($waiting, 'NFO file', 'NFO files'),
                $waiting === 1 ? 'waits' : 'wait',
            ), LogChannel::LIBRARY_SCAN);
        }
    }

    /** @param list<string> $folders */
    public static function isBeneathAny(string $path, array $folders): bool
    {
        foreach ($folders as $folder) {
            if ($path === $folder || str_starts_with($path, rtrim($folder, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes a batch, and file by file when the batch fails, so one file the database refuses holds
     * up no other.
     *
     * @param list<array{NfoFileRow, NfoReading, string|false|null}> $readings
     * @return int the files written
     */
    private function write(array $readings): int
    {
        return $readings === [] || $this->writeTogether($readings) ? count($readings) : $this->writeApart($readings);
    }

    /**
     * @param list<array{NfoFileRow, NfoReading, string|false|null}> $readings
     * @return int the files written
     */
    private function writeApart(array $readings): int
    {
        $written = 0;
        foreach (count($readings) === 1 ? [] : $readings as $reading) {
            $written += $this->writeTogether([$reading]) ? 1 : 0;
        }

        return $written;
    }

    /** @param list<array{NfoFileRow, NfoReading, string|false|null}> $readings */
    private function writeTogether(array $readings): bool
    {
        $ids = self::titleFileIds(array_column($readings, 0));
        $written = $this->transaction->run(fn(): Result => $this->idChanges->around($ids, function () use ($readings): Result {
            foreach ($readings as [$row, $reading, $refilled]) {
                $result = $this->writeReading($row, $reading, $refilled);
                if ($result->isFailure()) {
                    return $result;
                }
            }

            return Result::success('', LogLevel::Debug);
        }));

        return $written instanceof Result && $written->log($this->resultHandler, __METHOD__)->isSuccess();
    }

    /**
     * @param string|false|null $refilled What {@see refilled()} answered.
     * @return Result<int>|Result<null>
     */
    private function writeReading(NfoFileRow $row, NfoReading $reading, string|false|null $refilled): Result
    {
        $now = DbClock::now();
        if ($row->role === null || ($reading->hash !== null && $reading->hash === $row->contentHash)) {
            return $this->files->markUnchanged($row->id, $reading, $now);
        }

        $document = $reading->document;
        $root = $document->blocks[0]->root ?? $document->addressRoot;
        $fits = $root === null || $root === $row->role->root();
        // A file of addresses alone names no album and no artist.
        $saysNothing = $document->state === NfoState::Read && $document->blocks === [] && $row->role->root()->isMusic();
        $state = match (true) {
            !$fits => NfoState::WrongRoot,
            $saysNothing => NfoState::NotNfo,
            default => $document->state,
        };
        $usable = $state === NfoState::Read ? $document : null;
        $locked = array_filter($usable->blocks ?? [], static fn(NfoBlock $block): bool => $block->locked) !== [];
        $marked = $this->files->markRead(
            $row->id,
            $reading,
            $state->value,
            $fits ? $document->rootName : $root->value,
            self::skippedTags($usable),
            $locked,
            $now,
        );
        if ($marked->isFailure()) {
            return $marked;
        }
        $kept = $refilled === false ? $marked : $this->files->setFilled($row->id, $refilled);
        if ($kept->isFailure()) {
            return $kept;
        }
        $had = $this->join->entriesWonBy($row->id);
        if ($had->isFailure()) {
            return $had;
        }
        // A file read for the first time held nothing.
        $held = $row->wasRead ? $this->values->held($row->id) : Result::successWithObject(NfoHeldValues::none(), '', LogLevel::Debug);
        if ($held->isFailure()) {
            return $held;
        }
        // An album whose file named the same release counts its own again once this one names another.
        $shared = $row->role === NfoRole::Album ? $this->join->oweReleaseSharers($row->id) : Result::success('', LogLevel::Debug);
        if ($shared->isFailure()) {
            return $shared;
        }
        $values = $this->values->replace($row->id, $row->role->root(), $usable, $now);
        if ($values->isFailure()) {
            return $values;
        }
        $holds = $row->wasRead ? $this->values->held($row->id) : $held;
        if ($holds->isFailure()) {
            return $holds;
        }
        $change = $row->wasRead ? $held->getValue()->changeTo($holds->getValue()) : NfoValueChange::Gained;

        return $this->join->join($row->id, $row->path, $row->role, $this->titlePaths->resolve($row->path), $had->getValue(), $change);
    }

    /**
     * Joins the files of titles whose files changed, such as a video that came after its NFO file.
     * It opens no file. A chunk that fails is logged, and the next change of its titles joins it.
     *
     * @param list<string> $titlePaths
     */
    private function joinTitles(array $titlePaths): void
    {
        foreach (array_chunk($titlePaths, SettingsRegistry::NFO_READ_BATCH) as $chunk) {
            // A loose movie's title is its file, whose NFO file lies beside it.
            $beside = array_map(NfoRole::pathNamedAfter(...), $chunk);
            $rows = $this->files->rowsInScope($chunk, $beside)->log($this->resultHandler, __METHOD__);
            if ($rows->isFailure()) {
                return;
            }
            // A file that owes a read is joined when it is read.
            $held = array_filter($rows->getValue(), static fn(NfoFileRow $row): bool => !$row->deleted && !$row->owed && $row->role !== null);
            if ($held === []) {
                continue;
            }
            $ids = self::titleFileIds(array_values($held));
            $joined = $this->transaction->run(fn(): Result => $this->idChanges->around($ids, function () use ($held): Result {
                foreach ($held as $row) {
                    \assert($row->role !== null);
                    $result = $this->join->join($row->id, $row->path, $row->role, $this->titlePaths->resolve($row->path));
                    if ($result->isFailure()) {
                        return $result;
                    }
                }

                return Result::success('', LogLevel::Debug);
            }));
            if ($joined instanceof Result) {
                $joined->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * The files that may name a title's ids.
     *
     * @param list<NfoFileRow> $rows
     * @return list<int>
     */
    private static function titleFileIds(array $rows): array
    {
        return array_values(array_map(
            static fn(NfoFileRow $row): int => $row->id,
            array_filter($rows, static fn(NfoFileRow $row): bool => $row->role === NfoRole::Movie || $row->role === NfoRole::Series),
        ));
    }

    /**
     * Counts a failed read against its share: whole when the share did not answer, and by the
     * time it took when it was slow to. A file that fails alone holds up no other.
     */
    private function spend(SilentShareBudget $shares, string $path, float $seconds): void
    {
        $share = $shares->shareOf($path);
        if ($seconds >= SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) {
            $shares->spend($share, $seconds);
        }
        if ($shares->remainingSeconds($share) <= 0.0) {
            $shares->giveUp($share);
        } elseif ($this->storage->failed($path)) {
            $this->storage->giveUpFailed($shares, $path);
        }
    }

    private static function skippedTags(?NfoDocument $document): ?string
    {
        return $document === null || $document->skippedTags === [] ? null : Json::encodeValue($document->skippedTags);
    }
}
