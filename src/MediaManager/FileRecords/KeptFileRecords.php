<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Notify\MediaServerNotifier;

/**
 * Keeps what Sonarr, Radarr, or Lidarr records for a file that Tabularr renames itself: the episode, the
 * movie, or the tracks it is for, and its quality, revision, languages, release group, and edition.
 *
 * A media manager knows a file by its path. After a rename on the disk, its next library scan drops the
 * record of the old path and makes a new one from the new file name, and a path that another file took
 * keeps the record of the file that was there. So {@see keep()} reads the records of the title and writes
 * them down before the first file is renamed, {@see settle()} gives them back once the media manager has
 * scanned the title, and {@see endRun()} does so for a title it was not asked to scan. What could not be
 * given back then is left to Finish Stopped Renames, as what a stopped run wrote down is.
 *
 * The records of a title are read once for all the files of it that a run renames.
 */
class KeptFileRecords
{
    /** @var array<string, Result<TitleFileRecords>> What each title's media manager answered before its files were renamed. */
    private array $read = [];

    /** @var array<string, true> The title folders with records this process has written down and not given back. */
    private array $open = [];

    /** @var array<string, string> Why the records of a title folder could not be given back. */
    private array $whyNot = [];

    /** @var array<string, string> The new path of each file whose record this run wrote down, by its old path, which a batch writes for its files before the first of them moves. */
    private array $written = [];

    private ?ProcessIdentity $self = null;

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs.
     * @param ?RenamedFileRecordJournal $journal Keeps each file's earlier record with the run, for Undo Rename. Optional for the tests that need none, and the container names it.
     */
    public function __construct(
        private readonly OwedFileRecordRepository $owed,
        private readonly MediaManagerFileRecordPorts $ports,
        private readonly MediaManagerPathContexts $contexts,
        private readonly TitlePathResolver $titlePaths,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly OwedNameTradeRepository $trades,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $presenceOf = null,
        private readonly ?RenamedFileRecordJournal $journal = null,
        private readonly ?MediaServerNotifier $notifier = null,
    ) {}

    /**
     * Writes down what the media manager records for each file that is about to be renamed, by its path
     * and the one it gets. A file that no media manager records, and one in a title that none holds, is
     * left out, and a media manager that does not answer is asked again once the files are renamed.
     *
     * A failure means that nothing was written down, so the caller renames none of the files.
     *
     * @param array<array-key, string> $moves
     * @param int $undoes The run whose renames these moves take back, or 0. Each file then gets back the record it
     *     had before that run, while its record is still the one that run gave it.
     * @return Result<null>
     */
    public function keep(array $moves, RenamedFilePlace $place, int $undoes = 0): Result
    {
        return $this->keepAll($moves, $place, $undoes, false);
    }

    /**
     * Does the same as {@see keep()} for a file that a task replaced with its output at another path, once the
     * output is in place: Convert to MKV installs an MP4 as an MKV, a version tag gives a remuxed file a new file
     * name, and Join Video Parts installs the joined parts as one file. The media manager still records the old
     * path, and its next library scan would make the new file a record of its own from its name and its picture,
     * so the new file gets the details and the episode, the movie, or the tracks of the file it replaced.
     *
     * A join replaces several parts, and Sonarr and Radarr list at most one file for an episode or a movie, which
     * need not be the first part, so the joined file takes the record of the first part in their order that the
     * media manager lists on its episode, movie, or tracks, or that Tabularr last read for a media manager that
     * does not answer.
     *
     * @param list<string> $laterParts The paths of the other parts the output replaced, in their order.
     * @return Result<null>
     */
    public function keepReplaced(string $oldPath, string $newPath, array $laterParts = []): Result
    {
        $oldPath = $this->listedPartOf([$oldPath, ...$laterParts]) ?? $oldPath;
        if (PathNormalizer::onDiskKey($oldPath) === PathNormalizer::onDiskKey($newPath)) {
            return Result::noOp('A file replaced at its own path keeps its record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->keepAll([$oldPath => $newPath], RenamedFilePlace::Held, 0, true);
    }

    /**
     * The first of the parts whose record the media manager of its title lists on an episode, a movie, or tracks,
     * else the first it holds any record of, or that Tabularr last read for a media manager that does not answer,
     * or null when it records none of them. Sonarr keeps the record of a part it took off its episode, as when a
     * person imported a later part for the episode, and that record is on nothing, so the part the person set
     * comes first.
     *
     * @param non-empty-list<string> $parts
     */
    private function listedPartOf(array $parts): ?string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }
        $recorded = null;
        foreach ($parts as $part) {
            $titlePath = $this->titlePaths->getTitlePath($part);
            $records = $titlePath === '' ? null : $this->recordsOf($titlePath);
            $record = $records?->isSuccess() === true ? $records->getValue()->at($part) : null;
            if ($record !== null && $record->on !== []) {
                return $part;
            }
            if ($record !== null || ($records?->isFailure() === true && $this->knownOf($part) !== null)) {
                $recorded ??= $part;
            }
        }

        return $recorded;
    }

    /**
     * @param array<array-key, string> $moves
     * @param bool $isInPlace Whether each file is at its new path already, as a task's output that replaced it is, which is then the one written down.
     * @return Result<null>
     */
    private function keepAll(array $moves, RenamedFilePlace $place, int $undoes, bool $isInPlace): Result
    {
        $rows = [];
        $titles = [];
        foreach ($moves as $oldPath => $newPath) {
            $oldPath = (string) $oldPath;
            if ($oldPath === $newPath) {
                continue;
            }
            // A batch wrote the record of this move down before its first file moved, and it is still there.
            $writtenTo = $isInPlace ? null : $this->written[$oldPath] ?? null;
            if ($writtenTo !== null && $this->stillWritten($oldPath, $writtenTo)) {
                if ($writtenTo === $newPath) {
                    continue;
                }
                // The file gets another name than the one written down ahead, so that record goes.
                $this->owed->rows->delete($this->owed->at($writtenTo)->log($this->resultHandler, __METHOD__)->getValue()->id ?? 0)->log($this->resultHandler, __METHOD__);
            }
            $earlier = $this->owed->at($oldPath)->log($this->resultHandler, __METHOD__);
            if ($earlier->isFailure()) {
                return $earlier;
            }
            $row = $earlier->getValue() ?? $this->rowOf($oldPath, $newPath);
            if ($row === null) {
                continue;
            }
            $titlePath = $this->titlePaths->getTitlePath($newPath);
            $records = $titlePath === '' ? null : $this->recordsOf($titlePath);
            $file = self::fileAt($isInPlace ? $newPath : $oldPath);
            if ($records === null || $records->isNoOp() || $file === null) {
                // A file that goes where no media manager records it needs no earlier record either.
                if ($row->id > 0) {
                    $this->owed->rows->delete($row->id)->log($this->resultHandler, __METHOD__);
                }
                continue;
            }
            $answered = $records->isSuccess() ? $records->getValue() : null;
            // The records of an earlier rename that still wait to be given back go on with the file.
            $rows[$oldPath] = $row->with([
                'titlePath' => $titlePath,
                'oldPath'   => $oldPath,
                'newPath'   => $newPath,
                'place'     => $place,
                'file'      => $file,
                'former'    => $answered?->at($newPath),
                'writer'    => $this->self(),
                'note'      => $this->owed->rows->noteOf([]),
                'undoes'    => $undoes > 0 ? $this->journal?->of($undoes, $oldPath) : null,
            ]);
            if ($answered?->changesTogether === true && !isset($this->open[$titlePath]) && !isset($titles[$titlePath])) {
                $rows += $this->othersOf($titlePath, $answered, array_map(strval(...), array_keys($moves)));
            }
            $titles[$titlePath] = true;
        }
        if ($rows === []) {
            return Result::success('No media manager records these files.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $written = $this->owed->write(array_values($rows))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure('What the media manager records for the files could not be written down, so no file was renamed')->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $this->open += $titles;
        foreach ($rows as $row) {
            $this->written[$row->oldPath] = $row->newPath;
        }
        // A stop of the run leaves each title's rescan to Finish Stopped Renames, which asks for it first.
        foreach (array_keys($titles) as $titlePath) {
            $this->notifier?->recordsKept((string) $titlePath);
        }

        return $written;
    }

    /**
     * Does the same as {@see keep()} for every file in a folder that is about to be moved or renamed whole, as
     * a season folder is. The title folder itself needs none, because the media manager is told of its new
     * path and then finds each file below it under the record it has.
     *
     * @return Result<null>
     */
    public function keepFolder(string $oldFolder, string $newFolder): Result
    {
        $oldFolder = PathNormalizer::normalize($oldFolder);
        $titlePath = $this->titlePaths->getTitlePath($oldFolder . '/file');
        $records = $titlePath === '' || PathNormalizer::onDiskKey($titlePath) === PathNormalizer::onDiskKey($oldFolder) ? null : $this->recordsOf($titlePath);
        if ($records === null || $records->isNoOp()) {
            return Result::success('No media manager records files below this folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $moves = [];
        foreach ($records->isSuccess() ? $records->getValue()->paths : self::filesBelow($oldFolder) as $path) {
            if (PathNormalizer::isDescendantOrSelf($path, $oldFolder)) {
                $moves[$path] = PathNormalizer::normalize($newFolder) . substr($path, strlen($oldFolder));
            }
        }

        return $this->keep($moves, RenamedFilePlace::Held);
    }

    /** @return list<string> */
    private static function filesBelow(string $folder): array
    {
        $files = [];
        foreach (FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [] as $entry) {
            $path = $folder . '/' . $entry;
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir(WindowsLongPath::forPhp($path)) ? array_push($files, ...self::filesBelow($path)) : $files[] = $path;
        }

        return $files;
    }

    /**
     * What the media manager records for the file at the path, or null for a file that it does not record,
     * unless that file takes the path of one that it does, whose record then stays at that path.
     */
    private function rowOf(string $path, string $newPath): ?OwedFileRecord
    {
        $titlePath = $this->titlePaths->getTitlePath($path);
        $records = $titlePath === '' ? null : $this->recordsOf($titlePath);
        $held = $records?->isSuccess() === true ? $records->getValue() : null;
        $own = $held?->at($path);
        $known = $records?->isFailure() === true ? $this->knownOf($path) : null;

        return $own === null && $known === null && $held?->at($newPath) === null ? null : new OwedFileRecord(
            0,
            $titlePath,
            $path,
            $path,
            RenamedFilePlace::Held,
            $held->connectionId ?? 0,
            $held->itemId ?? 0,
            ['size' => 0, 'mtime' => 0, 'inode' => 0],
            $own,
            $known,
        );
    }

    /**
     * A row for each other file of a title whose records change together.
     *
     * @param list<string> $renamed
     * @return array<string, OwedFileRecord>
     */
    private function othersOf(string $titlePath, TitleFileRecords $records, array $renamed): array
    {
        $rows = [];
        $skip = array_map(PathNormalizer::onDiskKey(...), $renamed);
        $writer = $this->self();
        $note = $this->owed->rows->noteOf([]);
        foreach ($records->paths as $key => $path) {
            $file = in_array($key, $skip, true) ? null : self::fileAt($path);
            $own = $records->at($path);
            if ($file !== null && $own !== null) {
                $rows[$path] = new OwedFileRecord(0, $titlePath, $path, $path, RenamedFilePlace::Held, $records->connectionId, $records->itemId, $file, $own, null, $own, $writer, $note);
            }
        }

        return $rows;
    }

    /**
     * What the media manager of the title folder answered before this run renamed a file of it, or null
     * when no media manager that records files covers the folder.
     *
     * @return Result<TitleFileRecords>|null
     */
    private function recordsOf(string $titlePath): ?Result
    {
        $type = $this->contexts->contextFor($titlePath)?->type;
        $port = $type === null ? null : $this->ports->forType($type);
        if ($port === null) {
            return null;
        }

        return $this->read[$titlePath] ??= $port->read($titlePath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * What Tabularr last read of the file's record, for a media manager that did not answer, or null for a
     * file that it never listed.
     *
     * @return array{id: int, release_group: string, edition: string, quality: string, languages: list<string>}|null
     */
    private function knownOf(string $path): ?array
    {
        $found = $this->satellites->findMediaFileIdByPath($path)->log($this->resultHandler, __METHOD__);
        $record = $found->isSuccess() && $found->getValue() > 0 ? $this->satellites->findFileByMediaFileId($found->getValue()) : null;

        return $record === null || (int) $record->remoteFileId < 1 ? null : [
            'id'            => (int) $record->remoteFileId,
            'release_group' => (string) $record->releaseGroup,
            'edition'       => (string) $record->edition,
            'quality'       => (string) $record->qualityName,
            'languages'     => $record->languages,
        ];
    }

    /**
     * Corrects what was written down once a trade of names ended, where a file did not get the name it was
     * to get, by the path each file had and the one it has now.
     *
     * @param array<array-key, string> $at
     */
    public function landed(array $at): void
    {
        $titles = array_unique(array_map($this->titlePaths->getTitlePath(...), [...array_map(strval(...), array_keys($at)), ...array_values($at)]));
        foreach ($titles as $titlePath) {
            $rows = $this->owed->ofTitle($titlePath)->log($this->resultHandler, __METHOD__);
            foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
                $path = $at[$row->oldPath] ?? $row->newPath;
                if ($row->newPath === $path) {
                    continue;
                }
                ($row->oldPath === $path ? $this->owed->rows->delete($row->id) : $this->owed->write([$row->with(['newPath' => $path])]))->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /** Has what is written down for a title follow its folder, which Tabularr moved or renamed. */
    public function folderMoved(string $oldFolder, string $newFolder): void
    {
        $rows = $this->owed->ofTitle(PathNormalizer::normalize($oldFolder))->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure() || $rows->getValue() === []) {
            return;
        }
        $newFolder = PathNormalizer::normalize($newFolder);
        $from = strlen(PathNormalizer::normalize($oldFolder));
        $moved = array_map(static fn(OwedFileRecord $row): OwedFileRecord => $row->with([
            'titlePath' => $newFolder,
            'oldPath'   => $newFolder . substr($row->oldPath, $from),
            'newPath'   => $newFolder . substr($row->newPath, $from),
        ]), $rows->getValue());
        $this->owed->write($moved)->log($this->resultHandler, __METHOD__);
        $this->open[$newFolder] = true;
    }

    /** Whether records of the title's files wait to be given back by this process. */
    public function waitsFor(string $titlePath): bool
    {
        return isset($this->open[$titlePath]);
    }

    /**
     * Gives the files of the title folder that were renamed their records again, and says why that was not
     * possible, as it reads after "because", or null when nothing is left to do. It asks for no library
     * scan, so a caller that has the title scanned calls it afterwards.
     */
    public function settle(string $titlePath): ?string
    {
        unset($this->read[$titlePath]);
        $found = $this->owed->ofTitle($titlePath)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $this->whyNot[$titlePath] = 'the database did not answer';
        }
        $files = [];
        $waits = null;
        foreach ($found->getValue() as $row) {
            if (!$this->isOurs($row)) {
                continue;
            }
            $state = $this->stateOf($row);
            if ($state === 'renamed' || $state === 'changed') {
                $files[] = $state === 'changed' ? $row->with(['isChanged' => true]) : $row;
            } elseif ($state === 'waits') {
                $waits = 'a file of the rename still waits for its name';
            } else {
                $this->owed->rows->delete($row->id)->log($this->resultHandler, __METHOD__);
            }
        }
        $why = $files === [] ? null : $this->putBack($titlePath, $files);
        $why ??= $waits;
        unset($this->open[$titlePath], $this->whyNot[$titlePath]);
        if ($why !== null) {
            $this->open[$titlePath] = true;
            $this->whyNot[$titlePath] = $why;
        }

        return $why;
    }

    /** The connection that covers the title folder as a person knows it, such as Lab Sonarr. */
    public function managerOf(string $titlePath): string
    {
        return $this->contexts->contextFor($titlePath)?->displayName() ?? 'The media manager';
    }

    /** @param non-empty-list<OwedFileRecord> $files */
    private function putBack(string $titlePath, array $files): ?string
    {
        $type = $this->contexts->contextFor($titlePath)?->type;
        $port = $type === null ? null : $this->ports->forType($type);
        // A title folder no media manager covers any more has no record to give back.
        $done = $port?->putBack($titlePath, $files)->log($this->resultHandler, __METHOD__);
        if ($done?->isFailure() === true) {
            return rtrim($done->getMessage(), '.');
        }
        $kept = $done?->isSuccess() === true && is_array($done->getValue()) ? $done->getValue() : [];
        foreach ($files as $file) {
            $record = $kept[$file->newPath] ?? null;
            if ($record instanceof RecordBeforeRename && $file->note->jobId > 0) {
                $this->journal?->keep($file->note->jobId, $file->newPath, $record);
            }
        }
        foreach ($files as $file) {
            $this->owed->rows->delete($file->id)->log($this->resultHandler, __METHOD__);
        }

        return null;
    }

    /** This process, whose start mark costs a program on some systems, so it is read once. */
    private function self(): ProcessIdentity
    {
        return $this->self ??= ProcessIdentity::current();
    }

    /** Whether this process wrote the row, or the one that did has ended. */
    private function isOurs(OwedFileRecord $row): bool
    {
        $self = $this->self();

        return ($row->writer->pid === $self->pid && $row->writer->startMark === $self->startMark) || $this->isLeft($row);
    }

    /** Whether the process that wrote the row has ended or has left the row to Finish Stopped Renames. */
    public function isLeft(OwedFileRecord $row): bool
    {
        $presence = $this->presenceOf !== null ? ($this->presenceOf)($row->writer) : $row->writer->presence();

        return ($presence === ProcessPresence::Unconfirmed ? $row->writer->presenceBySpawning() : $presence) === ProcessPresence::Gone;
    }

    /**
     * Whether the file is `renamed`, `changed` after its rename, as by a task that wrote it anew, or `kept` its
     * old name or is at neither of the two paths, as one that a person moved is. One that `waits` is in the
     * hidden folder of a trade of names that is not finished. A file is known by its size and its modified
     * time, and by its number in the file system where another file can have both.
     *
     * @return 'renamed'|'changed'|'kept'|'waits'
     */
    private function stateOf(OwedFileRecord $row): string
    {
        $isSame = static fn(array $file): bool => $file['size'] === $row->file['size'] && $file['mtime'] === $row->file['mtime'];
        $old = $row->oldPath === $row->newPath ? null : self::fileAt($row->oldPath);
        if ($old !== null && $isSame($old) && $old['inode'] === $row->file['inode']) {
            return 'kept';
        }
        $new = self::fileAt($row->newPath);
        if ($new !== null && ($isSame($new) || $new['inode'] === $row->file['inode'])) {
            return 'renamed';
        }
        $trades = $this->trades->all()->log($this->resultHandler, __METHOD__);
        if (array_any($trades->isSuccess() ? $trades->getValue() : [], static fn(OwedNameTrade $trade): bool => in_array($row->oldPath, $trade->paths(), true))) {
            return 'waits';
        }
        if ($new !== null) {
            return 'changed';
        }
        $this->logger->info('What the media manager recorded for ' . LogText::path($row->oldPath) . ' is not given back, because the file is not at ' . LogText::path($row->newPath) . ' any more.', LogCategory::forClass(self::class));

        return 'kept';
    }

    /** @return array{size: int, mtime: int, inode: int}|null */
    private static function fileAt(string $path): ?array
    {
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        $stat = @stat($native);

        return $stat === false ? null : ['size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime'], 'inode' => (int) $stat['ino']];
    }

    /** Begins a run, which reads each title again before it renames a file of it. */
    public function beginRun(): void
    {
        $this->read = [];
        $this->whyNot = [];
        $this->written = [];
    }

    /** Whether the record of the move this run wrote down is still the one at the new path. */
    private function stillWritten(string $oldPath, string $newPath): bool
    {
        $row = $this->owed->at($newPath)->log($this->resultHandler, __METHOD__);

        return $row->isSuccess() && $row->getValue()?->oldPath === $oldPath;
    }


    /**
     * Gives back what the run has not given back yet, as for a title whose media manager was not asked to
     * scan it, and leaves what still cannot be to Finish Stopped Renames.
     */
    public function endRun(): void
    {
        foreach (array_map(strval(...), array_keys($this->open)) as $titlePath) {
            $why = $this->whyNot[$titlePath] ?? $this->settle($titlePath);
            if ($why !== null) {
                $this->leave($titlePath, $why);
            }
        }
        $this->read = [];
        $this->open = [];
        $this->whyNot = [];
        $this->written = [];
    }

    /** Leaves the title's rows to a later attempt, which says why this one could not give the records back. */
    public function leave(string $titlePath, string $why): void
    {
        unset($this->open[$titlePath], $this->whyNot[$titlePath]);
        $rows = $this->owed->ofTitle($titlePath)->log($this->resultHandler, __METHOD__);
        $count = 0;
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            if (!$this->isOurs($row)) {
                continue;
            }
            $count++;
            $this->owed->rows->waits($row->id, $row->note, $why, time())->log($this->resultHandler, __METHOD__);
            $this->owed->rows->takeOver($row->id, $row->writer, ProcessIdentity::none())->log($this->resultHandler, __METHOD__);
        }
        if ($count > 0) {
            $this->logger->info(sprintf('The details of %d renamed files of %s are not back in their media manager yet, because %s. Tabularr tries again by itself.', $count, LogText::name(basename($titlePath)), $why), LogCategory::forClass(self::class));
        }
    }
}
