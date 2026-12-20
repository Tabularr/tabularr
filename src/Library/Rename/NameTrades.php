<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Has the files of a ring trade names, where each file takes the name the next one has and the last
 * takes the name of the first, such as two files that swap names.
 *
 * No order of renames frees the first name, so the first file waits in a hidden folder beside it, see
 * {@see TempDirectoryNames::TRADING_NAMES_SUFFIX}, while the others are renamed, the last one first. A
 * media manager renames only a file that is at the path it knows, so when one renames the first file
 * too, the last file then waits while the first is back at its old path for its own rename. Every
 * rename a media manager makes therefore moves the bytes its record is about, and no file of the
 * ring is renamed twice by it. The subtitles, the other files, and the folders beside a file wait with
 * it, because another file's would otherwise take their names or become its own.
 *
 * The trade is written down before anything moves, and each file before it is put aside, see
 * {@see OwedNameTradeRepository}. {@see finish()} reads from the disk how far a trade came and gives
 * every file a name: the old ones while no file was renamed, and otherwise the new ones. A trade that
 * fails uses it at once, and the next run of a task that writes files uses it for a run that was
 * stopped, see {@see \App\Tasks\Batch\Processors\StoppedNameTrades}.
 *
 * {@see hold()} puts only the files beside videos aside, until {@see release()} gives them the name their
 * video has in the end. Sonarr's Manual Import deletes the subtitles and other files it knows of beside a
 * file it moves to another episode, and Sonarr's next library scan counts each one it finds as a file of
 * the video that has the episode in its name now, so Sonarr would rename it with that other video.
 */
class NameTrades
{
    public function __construct(
        private readonly FileTransfer            $fileTransfer,
        private readonly SidecarFiles            $sidecarFiles,
        private readonly OwedNameTradeRepository $owedTrades,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
    ) {}

    /**
     * Has the files trade names. `$rename` renames one member, by its place in `$members`, from its old
     * path to its new one with the files beside it, and is called when its file is at the old path and
     * the new path is free. A member Tabularr writes itself is renamed here when it is the one that waits.
     *
     * A failure means that the trade could not begin and every file is where it was. Otherwise the
     * value says where each file is now, also when a rename failed, see {@see NameTradeEnd::$failure}.
     *
     * @param non-empty-list<NameTradeMember> $members Each takes the name of the next, and the last that of the first.
     * @param \Closure(int): Result<mixed> $rename
     * @param HeldSidecars|null $held What waits beside the members already, which the trade gives their new names.
     * @return Result<NameTradeEnd>
     */
    public function carryOut(array $members, \Closure $rename, ?HeldSidecars $held = null): Result
    {
        $count = count($members);
        $offset = array_find_key($members, static fn(NameTradeMember $member): bool => $member->byApp) ?? 0;
        $turned = [...array_slice($members, $offset), ...array_slice($members, 0, $offset)];
        $written = $this->owedTrades->write($turned, ProcessIdentity::current(), time())->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure('The trade of names could not be written down, so no file was renamed')->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $id = $written->getValue();
        $trade = new OwedNameTrade($id, $turned, [], [], ProcessIdentity::none(), 0);
        $taken = $held === null ? null : $this->takeOver($trade, $held)->log($this->resultHandler, __METHOD__);
        if ($taken?->isFailure() === true) {
            $this->owedTrades->delete($id)->log($this->resultHandler, __METHOD__);

            return Result::databaseFailure('The trade of names could not be written down, so no file was renamed')->withCause($taken)->withCategory(LogCategory::forClass(self::class));
        }
        $sidecars = [];
        $failure = null;
        $ended = false;
        try {
            $failure = $this->steps($trade, $sidecars, static fn(int $place): Result => $rename(($offset + $place) % $count));
            $ended = true;
        } finally {
            $end = $this->end($trade, hold: false);
            if (!$ended) {
                $this->logger->warning('A trade of names ended in an error, so every file was given a name of its own: ' . self::summary($end), LogCategory::forClass(self::class));
            }
        }
        $at = [];
        $beside = [];
        for ($place = 0; $place < $count; $place++) {
            $at[($offset + $place) % $count] = $end->at[$place] ?? $turned[$place]->oldPath;
            $beside[($offset + $place) % $count] = [...$sidecars[$place] ?? [], ...$end->sidecars[$place] ?? []];
        }

        return Result::successWithObject(new NameTradeEnd(
            $at,
            $beside,
            array_map(static fn(int $place): int => ($offset + $place) % $count, $end->movedByApp),
            $failure,
            $end->finished,
            $end->why,
        ), 'A trade of ' . $count . ' names ended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The steps of a trade, which end at the first that fails with its failure, or null when every
     * file has its new name.
     *
     * @param array<int, list<SidecarMove>> $sidecars The files beside each member that moved with it here.
     * @param \Closure(int): Result<mixed> $rename
     * @return Result<mixed>|null
     */
    private function steps(OwedNameTrade &$trade, array &$sidecars, \Closure $rename): ?Result
    {
        $members = $trade->members;
        $last = count($members) - 1;
        $aside = $this->putAside($trade, 0, $members[0]->oldPath);
        if ($aside->isFailure()) {
            return $aside;
        }
        for ($place = $last; $place > 0; $place--) {
            $renamed = $rename($place);
            if ($renamed->isFailureOrNoOp()) {
                return $renamed;
            }
        }
        if ($members[0]->byApp) {
            $back = $this->bringBack($trade, 0, $members[0]->newPath);
            $sidecars[0] = $back->isSuccess() ? $back->getValue() : [];

            return $back->isSuccess() ? null : $back;
        }
        $aside = $this->putAside($trade, $last, $members[$last]->newPath);
        if ($aside->isFailure()) {
            return $aside;
        }
        $back = $this->bringBack($trade, 0, $members[0]->oldPath);
        if ($back->isFailure()) {
            return $back;
        }
        $renamed = $rename(0);
        if ($renamed->isFailureOrNoOp()) {
            return $renamed;
        }
        $back = $this->bringBack($trade, $last, $members[$last]->newPath);
        $sidecars[$last] = $back->isSuccess() ? $back->getValue() : [];

        return $back->isSuccess() ? null : $back;
    }

    /**
     * Puts the subtitles, the other files, and the folders beside the videos aside, or gives null when
     * there are none. A failure means that each one is where it was.
     *
     * @param list<string> $videoPaths
     * @return Result<HeldSidecars|null>
     */
    public function hold(array $videoPaths): Result
    {
        $category = LogCategory::forClass(self::class);
        $members = [];
        foreach ($videoPaths as $path) {
            if ($this->beside($path) !== []) {
                $members[] = new NameTradeMember($path, $path, true);
            }
        }
        if ($members === []) {
            return Result::successWithNullableObject(null, HeldSidecars::class, 'No file is beside these videos.', LogLevel::Debug)->withCategory($category);
        }
        $written = $this->owedTrades->write($members, ProcessIdentity::current(), time());
        if ($written->isFailure()) {
            return Result::databaseFailure('The files beside the videos could not be written down, so nothing was changed')->withCause($written)->withCategory($category);
        }
        $trade = new OwedNameTrade($written->getValue(), $members, [], [], ProcessIdentity::none(), 0);
        $failure = null;
        $done = false;
        try {
            foreach (array_keys($members) as $place) {
                $aside = $this->putAside($trade, $place, $members[$place]->oldPath, withVideo: false);
                if ($aside->isFailure()) {
                    $failure = $aside;
                    break;
                }
            }
            $done = $failure === null;
        } finally {
            if (!$done) {
                $this->end($trade, hold: false);
            }
        }

        return $failure !== null
            ? Result::fileSystemFailure('The files beside the videos could not be put aside, so nothing was changed')->withCause($failure)->withCategory($category)
            : Result::successWithNullableObject(new HeldSidecars($trade), HeldSidecars::class, count($trade->asides) . ' files beside the videos put aside.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Writes down the path a video with held files is about to get, so a run stopped after its rename
     * leaves the next run the name they take. A failure means that the caller does not rename it.
     *
     * @return Result<null>
     */
    public function aim(HeldSidecars $held, string $videoPath, string $newPath): Result
    {
        $place = $held->placeOf($videoPath);
        if ($place === null) {
            return Result::success('Nothing beside the video waits.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $trade = $held->trade;
        $held->trade = new OwedNameTrade($trade->id, $trade->members, $trade->asides, [$place => $newPath] + $trade->back, $trade->writer, $trade->writtenAt);

        return $this->owedTrades->update($trade->id, $held->trade->asides, $held->trade->back);
    }

    /**
     * Gives the files that wait beside the video that had the path `$videoPath` the name it has now, and
     * returns their moves from the names they had. The row goes with the last of them, and one that cannot
     * be renamed now stays in it for the next run.
     *
     * @return list<SidecarMove>
     */
    public function release(HeldSidecars $held, string $videoPath, string $at): array
    {
        $place = $held->placeOf($videoPath);
        $trade = $held->trade;
        if ($place === null) {
            return [];
        }
        $moves = [];
        $left = [];
        foreach ($trade->asides as $aside) {
            if ($aside->member !== $place) {
                $left[] = $aside;
                continue;
            }
            $target = $this->freeName(self::besideOf($aside, $at), $aside->isFolder);
            if (!$this->fileTransfer->isThere($aside->aside)) {
                continue;
            }
            if ($this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__)->isFailure()) {
                $left[] = $aside;
                continue;
            }
            $moves[] = new SidecarMove($aside->home, $target, $aside->isFolder);
        }
        $held->trade = new OwedNameTrade($trade->id, $trade->members, $left, $trade->back, $trade->writer, $trade->writtenAt);
        $this->keepOrDrop($held);

        return $moves;
    }

    /** Gives every file that still waits the name it had, or leaves them all to the next run of a task that writes files. */
    public function releaseRest(HeldSidecars $held, bool $toTheNextRun = false): void
    {
        if ($held->trade->asides !== []) {
            $this->end($held->trade, $toTheNextRun);
            $held->trade = new OwedNameTrade($held->trade->id, $held->trade->members, [], [], $held->trade->writer, $held->trade->writtenAt);
        }
    }

    /**
     * Has a trade of names hold what waits beside its members, and the row it waited in hold it no more.
     * The trade's row is written first, so a stop between the two leaves both naming the same files, and
     * the one that is finished first gives them their names.
     *
     * @return Result<null>
     */
    private function takeOver(OwedNameTrade &$trade, HeldSidecars $held): Result
    {
        $asides = [];
        $left = [];
        foreach ($held->trade->asides as $aside) {
            $path = $held->trade->members[$aside->member]->oldPath ?? '';
            $place = array_find_key($trade->members, static fn(NameTradeMember $member): bool => $member->oldPath === $path);
            if ($place === null) {
                $left[] = $aside;
            } else {
                $asides[] = new NameTradeAside($place, $aside->home, $aside->aside, $aside->videoHome, $aside->isFolder);
            }
        }
        if ($asides === []) {
            return Result::success('Nothing beside the members waits.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $trade = new OwedNameTrade($trade->id, $trade->members, $asides, $trade->back, $trade->writer, $trade->writtenAt);
        $written = $this->owedTrades->update($trade->id, $trade->asides, $trade->back);
        if ($written->isFailure()) {
            return $written;
        }
        $held->trade = new OwedNameTrade($held->trade->id, $held->trade->members, $left, $held->trade->back, $held->trade->writer, $held->trade->writtenAt);
        $this->keepOrDrop($held);

        return $written;
    }

    /** Writes down what still waits, or deletes the row when nothing does. */
    private function keepOrDrop(HeldSidecars $held): void
    {
        $trade = $held->trade;
        ($trade->asides === [] ? $this->owedTrades->delete($trade->id) : $this->owedTrades->update($trade->id, $trade->asides, $trade->back))->log($this->resultHandler, __METHOD__);
    }

    /** Gives every file of a trade of this process a name and ends its row, or leaves it to the next run. */
    private function end(OwedNameTrade $trade, bool $hold): NameTradeEnd
    {
        $end = $hold
            ? new NameTradeEnd(array_map(static fn(NameTradeMember $member): string => $member->oldPath, $trade->members), finished: false, why: 'the media manager may still move the files')
            : $this->finish($trade);
        if ($end->finished) {
            $this->owedTrades->delete($trade->id)->log($this->resultHandler, __METHOD__);

            return $end;
        }
        $this->owedTrades->takeOver($trade->id, ProcessIdentity::current(), ProcessIdentity::none())->log($this->resultHandler, __METHOD__);
        $this->logger->info(sprintf(
            'These files wait in a hidden folder beside their video whose name ends in %s, because %s, and the next run of a task that changes files puts them back: %s.',
            TempDirectoryNames::TRADING_NAMES_SUFFIX,
            $end->why ?? 'they could not be renamed now',
            implode(', ', array_map(static fn(NameTradeAside $aside): string => LogText::path($aside->home), $this->waiting($trade))),
        ), LogCategory::forClass(self::class));

        return $end;
    }

    /**
     * Reads from the disk how far a trade came, gives every file that waits a name of its own, and says
     * where each member is. While no file was renamed, each gets its old name back. Once one was, its
     * old name belongs to another file, so the trade goes on to the end, and Tabularr gives the files
     * that are left their new names itself.
     */
    public function finish(OwedNameTrade $trade): NameTradeEnd
    {
        $members = $trade->members;
        $last = count($members) - 1;
        $at = array_map(static fn(NameTradeMember $member): string => $member->oldPath, $members);
        if ($members === []) {
            return new NameTradeEnd([]);
        }
        // A folder that a file left can be gone, as a season folder Sonarr empties is, but with none of
        // them there the disk is away, and it does not say where any file is.
        $folders = array_unique(array_merge(...array_map(static fn(NameTradeMember $member): array => [dirname($member->oldPath), dirname($member->newPath)], $members)));
        if (!array_any($folders, static fn(string $folder): bool => is_dir(WindowsLongPath::forPhp($folder)))) {
            return new NameTradeEnd($at, finished: false, why: 'the folder ' . LogText::path($folders[0]) . ' cannot be read now');
        }
        $waits = [];
        foreach ($this->waiting($trade) as $aside) {
            if ($aside->isVideo()) {
                $waits[$aside->member] = $aside;
            }
        }
        $isTaken = fn(int $slot): bool => $this->fileTransfer->isThere($members[$slot]->oldPath) || $this->fileTransfer->isThere($members[$slot === 0 ? $last : $slot - 1]->newPath);
        $forward = [];
        if ($waits === []) {
            // Nothing waits but files beside the videos, so every video is where the trade left it, or, for
            // files that only waited for their videos, at the name it was about to get when one is there.
            if ($trade->isHoldAlone()) {
                foreach ($trade->back as $place => $path) {
                    $at[$place] = $this->fileTransfer->isThere($path) ? $path : $at[$place];
                }
            } elseif (isset($trade->back[$last]) || ($members[0]->byApp && isset($trade->back[0]))) {
                $at = array_map(static fn(NameTradeMember $member): string => $member->newPath, $members);
            }
        } elseif (isset($waits[0]) && !isset($waits[$last]) && !$isTaken(0)) {
            // No file was renamed, because the last one would have the first one's name.
            $at[0] = $members[0]->oldPath;
        } else {
            $at = array_map(static fn(NameTradeMember $member): string => $member->newPath, $members);
            if (isset($waits[0]) && !isset($waits[$last])) {
                $hole = array_find(range(1, $last), static fn(int $slot): bool => !$isTaken($slot)) ?? 1;
                $forward = $hole > 1 ? range($hole - 1, 1, -1) : [];
            } elseif (!isset($waits[0]) && $isTaken(0) && !$isTaken(1)) {
                $forward = [0];
            }
        }
        $sidecars = [];
        $movedByApp = [];
        foreach ($forward as $place) {
            $moved = $this->move($members[$place]->oldPath, $members[$place]->newPath, false)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                return new NameTradeEnd($at, $sidecars, $movedByApp, finished: false, why: 'a file could not be renamed now');
            }
            $movedByApp[] = $place;
            $followed = $this->sidecarFiles->renameWith($members[$place]->oldPath, $members[$place]->newPath)->log($this->resultHandler, __METHOD__);
            $sidecars[$place] = $followed->isSuccess() ? $followed->getValue() : [];
        }
        $finished = true;
        foreach ($waits as $place => $aside) {
            $target = $this->freeName($at[$place], false);
            $moved = $this->move($aside->aside, $target, false)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                $finished = false;
                continue;
            }
            $at[$place] = $target;
            if ($target !== $members[$place]->oldPath) {
                $movedByApp[] = $place;
            }
        }
        foreach ($this->waiting($trade) as $aside) {
            if ($aside->isVideo() || isset($waits[$aside->member]) && !$this->fileTransfer->isThere($at[$aside->member])) {
                continue;
            }
            $target = $this->freeName(self::besideOf($aside, $at[$aside->member]), $aside->isFolder);
            if ($this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__)->isFailure()) {
                $finished = false;
                continue;
            }
            $sidecars[$aside->member][] = new SidecarMove($aside->home, $target, $aside->isFolder);
        }

        // A run stopped between its last move and the removal of the folder leaves that folder empty.
        $this->fileTransfer->removeCreatedFolders(array_values(array_filter(
            array_map(static fn(NameTradeAside $aside): string => dirname($aside->aside), $trade->asides),
            static fn(string $folder): bool => is_dir(WindowsLongPath::forPhp($folder)),
        )));

        return new NameTradeEnd($at, $sidecars, array_values(array_unique($movedByApp)), finished: $finished, why: $finished ? null : 'a file could not be renamed now');
    }

    /**
     * Puts a member's files aside, those beside the video first, so a video that waits has nothing
     * left behind under the name another file takes. They are written down before the first one moves.
     *
     * @return Result<null>
     */
    private function putAside(OwedNameTrade &$trade, int $place, string $videoPath, bool $withVideo = true): Result
    {
        $mark = TempDirectoryNames::uniqueSegment();
        $asides = [];
        foreach ([...$this->beside($videoPath), ...($withVideo ? [new SidecarMove($videoPath, $videoPath)] : [])] as $file) {
            $asides[] = new NameTradeAside($place, $file->oldPath, PathNormalizer::join(TempDirectoryNames::tradingNamesFolder(dirname($file->oldPath), $mark), TempDirectoryNames::waitingNameOf($file->oldPath)), $videoPath, $file->isFolder);
        }
        $trade = new OwedNameTrade($trade->id, $trade->members, [...$trade->asides, ...$asides], $trade->back, $trade->writer, $trade->writtenAt);
        $written = $this->owedTrades->update($trade->id, $trade->asides, $trade->back);
        if ($written->isFailure()) {
            return $written;
        }
        foreach ($asides as $aside) {
            $moved = $this->move($aside->home, $aside->aside, $aside->isFolder);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        return Result::success(count($asides) . ' files put aside.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a member that waits the path `$videoPath`, then the files beside it, and returns their
     * moves from the names they had. One that cannot follow now stays in the trade's row.
     *
     * @return Result<list<SidecarMove>>
     */
    private function bringBack(OwedNameTrade &$trade, int $place, string $videoPath): Result
    {
        $trade = new OwedNameTrade($trade->id, $trade->members, $trade->asides, [$place => $videoPath] + $trade->back, $trade->writer, $trade->writtenAt);
        $written = $this->owedTrades->update($trade->id, $trade->asides, $trade->back);
        if ($written->isFailure()) {
            return $written;
        }
        $mine = array_filter($trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place);
        $video = array_find($mine, static fn(NameTradeAside $aside): bool => $aside->isVideo());
        if ($video === null) {
            return Result::runtimeFailure('The file that waits is not written down.')->withCategory(LogCategory::forClass(self::class));
        }
        $moved = $this->move($video->aside, $videoPath, false);
        if ($moved->isFailure()) {
            return $moved;
        }
        $sidecars = [];
        foreach ($mine as $aside) {
            if ($aside->isVideo()) {
                continue;
            }
            $target = self::besideOf($aside, $videoPath);
            if ($this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $sidecars[] = new SidecarMove($aside->home, $target, $aside->isFolder);
            }
        }

        return Result::successWithArray($sidecars, 'The file has a name of its own again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files and folders beside a video that go by its name, each with the name it has.
     *
     * @return list<SidecarMove>
     */
    private function beside(string $videoPath): array
    {
        $other = PathNormalizer::join(dirname($videoPath), 'trading-names.' . pathinfo($videoPath, PATHINFO_EXTENSION));
        $planned = $this->sidecarFiles->planTo($videoPath, $other)->log($this->resultHandler, __METHOD__);

        return [...$planned->isSuccess() ? $planned->getValue() : [], ...$this->sidecarFiles->folderMoves($videoPath, $other)];
    }

    /** The path a file beside a video takes when the video is at `$videoPath`. */
    private static function besideOf(NameTradeAside $aside, string $videoPath): string
    {
        $folder = dirname($aside->home) === dirname($aside->videoHome)
            ? dirname($videoPath)
            : PathNormalizer::join(dirname($videoPath), basename(dirname($aside->home)));

        return PathNormalizer::join($folder, SidecarFiles::targetName(basename($aside->home), basename($aside->videoHome), basename($videoPath)));
    }

    /**
     * What the trade put aside that still waits.
     *
     * @return list<NameTradeAside>
     */
    private function waiting(OwedNameTrade $trade): array
    {
        return array_values(array_filter($trade->asides, fn(NameTradeAside $aside): bool => $this->fileTransfer->isThere($aside->aside)));
    }

    /**
     * The path, or the first free one with a number before its extension when another file took it
     * meanwhile, because a file that waits gets a name a person sees rather than none.
     */
    private function freeName(string $path, bool $isFolder): string
    {
        $free = $path;
        for ($number = 2; $this->fileTransfer->isThere($free); $number++) {
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $free = PathNormalizer::join(dirname($path), $isFolder || $extension === ''
                ? FittedFileName::fit('', basename($path), '.' . $number)
                : FittedFileName::fit('', SidecarFiles::stem(basename($path)), '.' . $number . '.' . $extension));
        }
        if ($free !== $path) {
            $this->logger->warning('Another file has the name ' . LogText::path($path) . ' now, so the file that waited for it is at ' . LogText::path($free) . '.', LogCategory::forClass(self::class));
        }

        return $free;
    }

    /**
     * Moves a file or folder aside or back, and removes the folder it waited in once that holds nothing.
     *
     * @return Result<mixed>
     */
    private function move(string $from, string $to, bool $isFolder): Result
    {
        if (!is_dir(WindowsLongPath::forPhp(dirname($to)))) {
            $created = $this->fileTransfer->createDirectory(dirname($to));
            if ($created->isFailure()) {
                return $created;
            }
        }

        $moved = $isFolder ? $this->fileTransfer->renameFolder($from, $to) : $this->fileTransfer->rename($from, $to);
        if ($moved->isSuccess() && TempDirectoryNames::isInTradingNamesFolder(dirname($from))) {
            $this->fileTransfer->removeCreatedFolders([dirname($from)]);
        }

        return $moved;
    }

    private static function summary(NameTradeEnd $end): string
    {
        return implode(', ', array_map(LogText::path(...), $end->at));
    }
}
