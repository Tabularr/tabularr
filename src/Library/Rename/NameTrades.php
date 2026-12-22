<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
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
 * fails uses it at once, and {@see \App\Tasks\Batch\Processors\StoppedNameTrades} uses it for a run
 * that was stopped. The row stays until the caller has the library list every file where it ended, so
 * a stop before that leaves the library's part to the process that finishes the trade.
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
     * path to its new one, and is called when its file is at the old path and the new path is free. The
     * files beside a member that names them in {@see NameTradeMember::$beside} are moved here, and
     * `$rename` takes those beside any other member along. A member Tabularr writes itself is renamed
     * here when it is the one that waits.
     *
     * `$landed` is given where every file ended, also when a rename failed or threw, before the trade is
     * struck off, and has the library list each file there. It is not called while a file still waits.
     *
     * A failure means that the trade could not begin and every file is where it was. Otherwise the
     * value says where each file is now, also when a rename failed, see {@see NameTradeEnd::$failure}.
     *
     * @param non-empty-list<NameTradeMember> $members Each takes the name of the next, and the last that of the first.
     * @param \Closure(int): Result<mixed> $rename
     * @param HeldSidecars|null $held What waits beside the members already, which the trade gives their new names.
     * @param (\Closure(NameTradeEnd): void)|null $landed
     * @param bool $restores Whether the trade gives the files back the names they had, as an undo does.
     * @return Result<NameTradeEnd>
     */
    public function carryOut(array $members, \Closure $rename, ?HeldSidecars $held = null, ?\Closure $landed = null, bool $restores = false): Result
    {
        $count = count($members);
        $offset = array_find_key($members, static fn(NameTradeMember $member): bool => $member->byApp) ?? 0;
        $turned = [...array_slice($members, $offset), ...array_slice($members, 0, $offset)];
        $written = $this->owedTrades->write($turned, ProcessIdentity::current(), time(), $restores)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure('The trade of names could not be written down, so no file was renamed')->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $id = $written->getValue();
        $trade = new OwedNameTrade($id, $turned, [], [], ProcessIdentity::none(), 0);
        $taken = $held === null ? null : $this->takeOver($trade, $held)->log($this->resultHandler, __METHOD__);
        if ($taken?->isFailure() === true) {
            $this->owedTrades->rows->delete($id)->log($this->resultHandler, __METHOD__);

            return Result::databaseFailure('The trade of names could not be written down, so no file was renamed')->withCause($taken)->withCategory(LogCategory::forClass(self::class));
        }
        $sidecars = [];
        $failure = null;
        $end = null;
        $unchanged = false;
        $done = false;
        $isTold = false;
        $placed = static fn(int $place): int => ($offset + $place) % $count;
        try {
            try {
                $failure = $this->steps($trade, $sidecars, static fn(int $place): Result => $rename($placed($place)));
                $done = true;
            } finally {
                // Every file has its new name when each step was made and nothing waits, so only a trade that
                // was stopped reads the folders again.
                $end = $done && $failure === null && $this->waiting($trade) === []
                    ? new NameTradeEnd(array_map(static fn(NameTradeMember $member): string => $member->newPath, $turned))
                    : $this->finish($trade);
                $end = $this->withSidecars($end, $sidecars);
                $unchanged = array_all($turned, static fn(NameTradeMember $member, int $place): bool => $end->at[$place] === $member->oldPath);
                if ($end->finished) {
                    $this->owedTrades->ended($id, $end)->log($this->resultHandler, __METHOD__);
                }
                if (!$done) {
                    $this->logger->warning('A trade of names ended in an error, so every file was given a name of its own: ' . self::summary($end), LogCategory::forClass(self::class));
                }
                $end = self::turnedBack($end, $placed, $failure);
                if ($end->finished && $landed !== null) {
                    $landed($end);
                    $isTold = true;
                }
            }
        } finally {
            // A trade that ended in an error before the caller heard of it stays written down, so its files
            // still reach the library, unless each of them is where it was.
            $isDone = $end !== null && $end->finished && ($landed === null ? $done || $unchanged : $isTold);
            $isDone ? $this->owedTrades->rows->delete($id)->log($this->resultHandler, __METHOD__) : $this->leaveToNextRun($trade, $end);
        }

        return Result::successWithObject($end, 'A trade of ' . $count . ' names ended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The end with the files that went along with each member before it, without one named twice.
     *
     * @param array<int, list<SidecarMove>> $sidecars
     */
    private function withSidecars(NameTradeEnd $end, array $sidecars): NameTradeEnd
    {
        $all = [];
        foreach (array_keys($end->at) as $place) {
            $byOldPath = [];
            foreach ([...$sidecars[$place] ?? [], ...$end->sidecars[$place] ?? []] as $move) {
                $byOldPath[$move->oldPath] ??= $move;
            }
            $all[$place] = array_values($byOldPath);
        }

        return new NameTradeEnd($end->at, $all, $end->movedByApp, $end->failure, $end->finished, $end->why);
    }

    /**
     * The end by the members' places as the caller gave them.
     *
     * @param \Closure(int): int $placed
     * @param Result<mixed>|null $failure
     */
    private static function turnedBack(NameTradeEnd $end, \Closure $placed, ?Result $failure): NameTradeEnd
    {
        $at = [];
        $sidecars = [];
        foreach ($end->at as $place => $path) {
            $at[$placed($place)] = $path;
            $sidecars[$placed($place)] = $end->sidecars[$place] ?? [];
        }

        return new NameTradeEnd($at, $sidecars, array_map($placed, $end->movedByApp), $failure, $end->finished, $end->why);
    }

    /**
     * Renames the member at `$place` through `$rename`. The files it names wait in the hidden folder
     * meanwhile, so one that cannot be moved stops the step before its video leaves it behind at a name
     * the next video takes.
     *
     * @param array<int, list<SidecarMove>> $sidecars
     * @param \Closure(int): Result<mixed> $rename
     * @return Result<mixed>
     */
    private function renameMember(OwedNameTrade &$trade, array &$sidecars, \Closure $rename, int $place): Result
    {
        $member = $trade->members[$place];
        $isAside = array_any($trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place);
        $goesAside = !$isAside && $member->beside !== null && $member->beside !== [];
        $ready = $goesAside ? $this->putAside($trade, $place, $member->oldPath, withVideo: false) : null;
        if ($ready === null || $ready->isSuccess()) {
            $ready = $this->noteMoving($trade, $place);
        }
        if ($ready->isFailure()) {
            return $ready;
        }
        $renamed = $rename($place);
        if ($renamed->isFailureOrNoOp()) {
            return $renamed;
        }
        $this->noteMoved($trade);
        if ($goesAside) {
            $back = $this->bringBesideBack($trade, $place, $member->newPath);
            if ($back->isFailure()) {
                return $back;
            }
            $sidecars[$place] = $back->getValue();
        }

        return $renamed;
    }

    /**
     * Writes down that a member goes to another folder, where a stop can leave a copy at both ends.
     *
     * @return Result<null>
     */
    private function noteMoving(OwedNameTrade &$trade, int $place): Result
    {
        if (dirname($trade->members[$place]->oldPath) === dirname($trade->members[$place]->newPath)) {
            return Result::success('The file keeps its folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $trade = $trade->with($trade->asides, $trade->back, $place);

        return $this->owedTrades->moving($trade->id, $place);
    }

    /**
     * Strikes the member off that was on its way to another folder, before the next file takes the name
     * it left, because that one can hold the same bytes and is no source of a copy.
     */
    private function noteMoved(OwedNameTrade &$trade): void
    {
        if ($trade->moving >= 0) {
            $trade = $trade->with($trade->asides, $trade->back, -1);
            $this->owedTrades->moving($trade->id, -1)->log($this->resultHandler, __METHOD__);
        }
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
            $renamed = $this->renameMember($trade, $sidecars, $rename, $place);
            if ($renamed->isFailureOrNoOp()) {
                return $renamed;
            }
        }
        if ($members[0]->byApp) {
            $back = $this->bringBack($trade, 0, $members[0]->newPath);

            return $back->isSuccess() ? $this->bringAllBesideBack($trade, $sidecars) : $back;
        }
        $aside = $this->putAside($trade, $last, $members[$last]->newPath);
        if ($aside->isFailure()) {
            return $aside;
        }
        $back = $this->bringBack($trade, 0, $members[0]->oldPath);
        if ($back->isFailure()) {
            return $back;
        }
        $renamed = $this->renameMember($trade, $sidecars, $rename, 0);
        if ($renamed->isFailureOrNoOp()) {
            return $renamed;
        }
        $back = $this->bringBack($trade, $last, $members[$last]->newPath);

        return $back->isSuccess() ? $this->bringAllBesideBack($trade, $sidecars) : $back;
    }

    /**
     * Gives the files that wait beside the members their names once every video has its own, because each
     * rename Sonarr makes renames every file it knows of in the series after the video that has the episode
     * in the file's name, which in a trade is another file's video.
     *
     * @param array<int, list<SidecarMove>> $sidecars
     * @return Result<mixed>|null
     */
    private function bringAllBesideBack(OwedNameTrade &$trade, array &$sidecars): ?Result
    {
        foreach ($trade->members as $place => $member) {
            $waits = array_any($trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place && !$aside->isVideo());
            // What renameMember() put aside for one member is beside it again already.
            if (!$waits || isset($sidecars[$place])) {
                continue;
            }
            $back = $this->bringBesideBack($trade, $place, $member->newPath);
            if ($back->isFailure()) {
                return $back;
            }
            $sidecars[$place] = $back->getValue();
        }

        return null;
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
        $held->trade = $trade->with($trade->asides, [$place => $newPath] + $trade->back);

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
        $held->trade = $trade->with($left, $trade->back);
        $this->keepOrDrop($held);

        return $moves;
    }

    /** Gives every file that still waits the name it had, or leaves them all to Finish Stopped Renames. */
    public function releaseRest(HeldSidecars $held, bool $toTheNextRun = false): void
    {
        if ($held->trade->asides !== []) {
            $this->end($held->trade, $toTheNextRun);
            $held->trade = $held->trade->with([], []);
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
        $trade = $trade->with($asides, $trade->back);
        $written = $this->owedTrades->update($trade->id, $trade->asides, $trade->back);
        if ($written->isFailure()) {
            return $written;
        }
        $held->trade = $held->trade->with($left, $held->trade->back);
        $this->keepOrDrop($held);

        return $written;
    }

    /** Writes down what still waits, or deletes the row when nothing does. */
    private function keepOrDrop(HeldSidecars $held): void
    {
        $trade = $held->trade;
        ($trade->asides === [] ? $this->owedTrades->rows->delete($trade->id) : $this->owedTrades->update($trade->id, $trade->asides, $trade->back))->log($this->resultHandler, __METHOD__);
    }

    /** Gives every file that waits beside a video a name and ends its row, or leaves it to the next run. */
    private function end(OwedNameTrade $trade, bool $hold): void
    {
        $end = $hold
            ? new NameTradeEnd(array_map(static fn(NameTradeMember $member): string => $member->oldPath, $trade->members), finished: false, why: 'the media manager may still move the files')
            : $this->finish($trade);
        $end->finished ? $this->owedTrades->rows->delete($trade->id)->log($this->resultHandler, __METHOD__) : $this->leaveToNextRun($trade, $end);
    }

    /** Leaves the row to the process that finishes the trades of stopped runs, and names what waits. */
    private function leaveToNextRun(OwedNameTrade $trade, ?NameTradeEnd $end): void
    {
        if ($end?->why !== null) {
            $this->owedTrades->rows->waits($trade->id, $trade->note, $end->why, time())->log($this->resultHandler, __METHOD__);
        }
        $this->owedTrades->rows->takeOver($trade->id, ProcessIdentity::current(), ProcessIdentity::none())->log($this->resultHandler, __METHOD__);
        $waiting = $this->waiting($trade);
        if ($waiting !== []) {
            $this->logger->info(sprintf(
                'These files wait in a hidden folder beside their video whose name ends in %s, because %s, and Tabularr puts them back by itself: %s.',
                TempDirectoryNames::TRADING_NAMES_SUFFIX,
                $end->why ?? 'they could not be renamed now',
                implode(', ', array_map(static fn(NameTradeAside $aside): string => LogText::path($aside->home), $waiting)),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Reads from the disk how far a trade came, gives every file that waits a name of its own, and says
     * where each member is. While no file was renamed, each gets its old name back. Once one was, its
     * old name belongs to another file, so the trade goes on to the end, and Tabularr gives the files
     * that are left their new names itself. The files beside a video it moves wait in the hidden folder,
     * written down, before the video moves, so a finish that is stopped in between leaves them to the
     * next one rather than at names the files of another video take.
     */
    public function finish(OwedNameTrade $trade): NameTradeEnd
    {
        $members = $trade->members;
        $last = count($members) - 1;
        $at = array_map(static fn(NameTradeMember $member): string => $member->oldPath, $members);
        if ($members === []) {
            return new NameTradeEnd([]);
        }
        if ($trade->ended !== null) {
            return $trade->ended;
        }
        // A folder that a file left can be gone, as a season folder Sonarr empties is, but with none of
        // them there the disk is away, and it does not say where any file is.
        $folders = array_unique(array_merge(...array_map(static fn(NameTradeMember $member): array => [dirname($member->oldPath), dirname($member->newPath)], $members)));
        if (!array_any($folders, static fn(string $folder): bool => is_dir(WindowsLongPath::forPhp($folder)))) {
            return new NameTradeEnd($at, finished: false, why: 'the folder ' . LogText::path($folders[0]) . ' cannot be read now');
        }
        $half = $this->settleCopies($trade);
        if ($half !== null) {
            return new NameTradeEnd($at, finished: false, why: $half);
        }
        $waits = [];
        foreach ($this->waiting($trade) as $aside) {
            if ($aside->isVideo()) {
                $waits[$aside->member] = $aside;
            }
        }
        $isTaken = fn(int $slot): bool => $this->fileTransfer->isThere($members[$slot]->oldPath) || $this->fileTransfer->isThere($members[$slot === 0 ? $last : $slot - 1]->newPath);
        $forward = [];
        $sidecars = [];
        if ($trade->planned !== []) {
            // An earlier attempt renamed every file but those that wait.
            $at = $trade->planned + $at;
        } elseif ($waits === []) {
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
        $movedByApp = [];
        foreach ($forward as $place) {
            // What is beside the video waits in the hidden folder, written down, before the video moves and
            // follows it below, so a finish stopped in between leaves it to the next one rather than at the
            // names the files of the video that waits take.
            $ready = $this->putAside($trade, $place, $members[$place]->oldPath, withVideo: false)->log($this->resultHandler, __METHOD__);
            $ready = $ready->isFailure() ? $ready : $this->noteMoving($trade, $place)->log($this->resultHandler, __METHOD__);
            $moved = $ready->isFailure() ? $ready : $this->move($members[$place]->oldPath, $members[$place]->newPath, false)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                return new NameTradeEnd($at, $sidecars, $movedByApp, finished: false, why: WhyNotRenamed::of($members[$place]->oldPath, $moved));
            }
            $this->noteMoved($trade);
            $movedByApp[] = $place;
        }
        foreach (array_keys($waits) as $place) {
            $at[$place] = $this->freeName($at[$place], false);
        }
        if ($waits !== []) {
            $planned = $this->owedTrades->planned($trade->id, $at)->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return new NameTradeEnd($at, $sidecars, $movedByApp, finished: false, why: 'the database did not answer');
            }
        }
        $why = null;
        foreach ($waits as $place => $aside) {
            $target = $at[$place];
            $moved = $this->move($aside->aside, $target, false)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                $why ??= WhyNotRenamed::of($aside->home, $moved);
                continue;
            }
            if ($target !== $members[$place]->oldPath) {
                $movedByApp[] = $place;
            }
        }
        foreach ($this->waiting($trade) as $aside) {
            if ($aside->isVideo() || isset($waits[$aside->member]) && !$this->fileTransfer->isThere($at[$aside->member])) {
                continue;
            }
            $target = $this->freeName(self::targetOf($trade, $aside, $at[$aside->member]), $aside->isFolder);
            $moved = $this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                $why ??= WhyNotRenamed::of($aside->home, $moved);
                continue;
            }
            $sidecars[$aside->member][] = new SidecarMove($aside->home, $target, $aside->isFolder);
        }
        // What went along before the run stopped is at its new path already, so the library hears of it here.
        foreach ($trade->asides as $aside) {
            $target = self::targetOf($trade, $aside, $at[$aside->member]);
            if (!$aside->isVideo() && $target !== $aside->home && !$this->fileTransfer->isThere($aside->aside)
                && !array_any($sidecars[$aside->member] ?? [], static fn(SidecarMove $made): bool => $made->oldPath === $aside->home) && $this->fileTransfer->isThere($target)) {
                $sidecars[$aside->member][] = new SidecarMove($aside->home, $target, $aside->isFolder);
            }
        }
        foreach ($members as $place => $member) {
            foreach ($at[$place] === $member->newPath ? $member->beside ?? [] : [] as $move) {
                if (!array_any($sidecars[$place] ?? [], static fn(SidecarMove $made): bool => $made->oldPath === $move->oldPath) && $this->fileTransfer->isThere($move->newPath)) {
                    $sidecars[$place][] = $move;
                }
            }
        }

        // A run stopped between its last move and the removal of the folder leaves that folder empty.
        $this->fileTransfer->removeCreatedFolders(array_values(array_filter(
            array_map(static fn(NameTradeAside $aside): string => dirname($aside->aside), $trade->asides),
            static fn(string $folder): bool => is_dir(WindowsLongPath::forPhp($folder)),
        )));

        return new NameTradeEnd($at, $sidecars, array_values(array_unique($movedByApp)), finished: $why === null, why: $why);
    }

    /** Whether a file or folder that was to go along with its video is at the path it was to get. */
    public function isMade(SidecarMove $move): bool
    {
        return $this->fileTransfer->isThere($move->newPath);
    }

    /** Whether something else took the file away from the path the trade gave it, while the folder is there. */
    public function isGoneFrom(string $path): bool
    {
        return is_dir(WindowsLongPath::forPhp(dirname($path))) && !$this->fileTransfer->isThere($path);
    }

    /**
     * Ends each move to another folder that a stopped run had copied and whose source it had not
     * removed yet, so the same file is not counted at both names. Only the file the row names as on
     * its way is asked about, because two files of a ring can hold the same bytes. Gives why one is
     * still at both names, or null.
     */
    private function settleCopies(OwedNameTrade $trade): ?string
    {
        $member = $trade->members[$trade->moving] ?? null;
        $ends = $member === null ? [] : [[$member->oldPath, $member->newPath]];
        foreach ($trade->asides as $aside) {
            $videoPath = $trade->planned[$aside->member] ?? $trade->back[$aside->member] ?? null;
            if ($videoPath !== null && !$aside->isFolder) {
                $ends[] = [$aside->aside, self::targetOf($trade, $aside, $videoPath)];
            }
        }
        foreach ($ends as [$from, $to]) {
            if (self::changesFolder($from, $to)) {
                $this->fileTransfer->putBackSetAsideSource($from, self::transferOptions())->log($this->resultHandler, __METHOD__);
                $finished = $this->fileTransfer->isStoppedMove($from, $to)
                    ? $this->fileTransfer->finishStoppedMove($from, $to, self::transferOptions())->log($this->resultHandler, __METHOD__)
                    : null;
                if ($finished?->isFailure() === true) {
                    return WhyNotRenamed::of($from, $finished);
                }
            }
        }

        return null;
    }

    /**
     * Puts a member's files aside, those beside the video first, so a video that waits has nothing
     * left behind under the name another file takes. They are written down before the first one moves.
     * A file that an earlier attempt wrote down for the member keeps the place it was given, and moves
     * there only while it is still at its own name.
     *
     * @return Result<null>
     */
    private function putAside(OwedNameTrade &$trade, int $place, string $videoPath, bool $withVideo = true): Result
    {
        $mark = TempDirectoryNames::uniqueSegment();
        $asides = [];
        $added = [];
        foreach ([...$this->beside($videoPath, $trade->members[$place]), ...($withVideo ? [new SidecarMove($videoPath, $videoPath)] : [])] as $file) {
            $earlier = array_find($trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place && $aside->home === $file->oldPath);
            if ($earlier === null) {
                $added[] = $asides[] = new NameTradeAside($place, $file->oldPath, PathNormalizer::join(TempDirectoryNames::tradingNamesFolder(dirname($file->oldPath), $mark), TempDirectoryNames::waitingNameOf($file->oldPath)), $videoPath, $file->isFolder);
            } elseif ($this->fileTransfer->isThere($earlier->home) && !$this->fileTransfer->isThere($earlier->aside)) {
                $asides[] = $earlier;
            }
        }
        // The row is written again before any file moves, also when each one was written down earlier, and
        // the trade in hand takes the files only once the row holds them, so no file moves that the row
        // does not name.
        if ($asides !== []) {
            $next = $trade->with([...$trade->asides, ...$added], $trade->back);
            $written = $this->owedTrades->update($next->id, $next->asides, $next->back);
            if ($written->isFailure()) {
                return $written;
            }
            $trade = $next;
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
     * Gives the video of a member that waits the path `$videoPath`. The files beside it go on waiting.
     *
     * @return Result<mixed>
     */
    private function bringBack(OwedNameTrade &$trade, int $place, string $videoPath): Result
    {
        $written = $this->noteBack($trade, $place, $videoPath);
        if ($written->isFailure()) {
            return $written;
        }
        $video = array_find($trade->asides, static fn(NameTradeAside $aside): bool => $aside->member === $place && $aside->isVideo());

        return $video === null
            ? Result::runtimeFailure('The file that waits is not written down.')->withCategory(LogCategory::forClass(self::class))
            : $this->move($video->aside, $videoPath, false);
    }

    /**
     * Gives the files beside a member that wait the names they have beside its video at `$videoPath`, and
     * returns their moves from the names they had. One that cannot follow now stays in the trade's row.
     *
     * @return Result<list<SidecarMove>>
     */
    private function bringBesideBack(OwedNameTrade &$trade, int $place, string $videoPath): Result
    {
        $written = $this->noteBack($trade, $place, $videoPath);
        if ($written->isFailure()) {
            return $written;
        }
        $sidecars = [];
        foreach ($trade->asides as $aside) {
            if ($aside->member !== $place || $aside->isVideo()) {
                continue;
            }
            $target = self::targetOf($trade, $aside, $videoPath);
            if ($this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $sidecars[] = new SidecarMove($aside->home, $target, $aside->isFolder);
            }
        }

        return Result::successWithArray($sidecars, count($sidecars) . ' files beside the video have names of their own again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes down the path a member's files that wait are about to get.
     *
     * @return Result<null>
     */
    private function noteBack(OwedNameTrade &$trade, int $place, string $videoPath): Result
    {
        if (($trade->back[$place] ?? null) === $videoPath) {
            return Result::success('The path is written down.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $trade = $trade->with($trade->asides, [$place => $videoPath] + $trade->back);

        return $this->owedTrades->update($trade->id, $trade->asides, $trade->back);
    }

    /**
     * The files and folders that go with a video, each with the name it has: those the member names,
     * and otherwise those beside the video that go by its name.
     *
     * @return list<SidecarMove>
     */
    private function beside(string $videoPath, ?NameTradeMember $member = null): array
    {
        if ($member?->beside !== null) {
            return $member->beside;
        }
        $other = PathNormalizer::join(dirname($videoPath), 'trading-names.' . pathinfo($videoPath, PATHINFO_EXTENSION));
        $planned = $this->sidecarFiles->planTo($videoPath, $other)->log($this->resultHandler, __METHOD__);

        return [...$planned->isSuccess() ? $planned->getValue() : [], ...$this->sidecarFiles->folderMoves($videoPath, $other)];
    }

    /**
     * The path a file that waits takes when its video is at `$videoPath`: the one the member names for
     * it when the video has its new name, the one it had when the video has its old one, and otherwise
     * one after the video's name.
     */
    private static function targetOf(OwedNameTrade $trade, NameTradeAside $aside, string $videoPath): string
    {
        $member = $trade->members[$aside->member];
        if ($videoPath === $aside->videoHome) {
            return $aside->home;
        }
        if ($aside->isVideo()) {
            return $videoPath;
        }
        $named = $videoPath === $member->newPath ? array_find($member->beside ?? [], static fn(SidecarMove $move): bool => $move->oldPath === $aside->home) : null;

        return $named->newPath ?? self::besideOf($aside, $videoPath);
    }

    /** The path a file beside a video takes after the name of the video at `$videoPath`. */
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

        // Another season folder can be on another disk, where only a copy takes the file, while the
        // hidden folder is in the folder the file is in, so a file only ever waits by a rename.
        $moved = match (true) {
            $isFolder                     => $this->fileTransfer->renameFolder($from, $to),
            self::changesFolder($from, $to) => $this->fileTransfer->move($from, $to, self::transferOptions()),
            default                       => $this->fileTransfer->rename($from, $to),
        };
        if ($moved->isSuccess() && TempDirectoryNames::isInTradingNamesFolder(dirname($from))) {
            $this->fileTransfer->removeCreatedFolders([dirname($from)]);
        }

        return $moved;
    }

    /** Whether the two paths are in two folders, where the hidden folder a file waits in counts as the folder it is in. */
    private static function changesFolder(string $from, string $to): bool
    {
        $folder = static fn(string $path): string => TempDirectoryNames::isInTradingNamesFolder(dirname($path)) ? dirname($path, 2) : dirname($path);

        return $folder($from) !== $folder($to);
    }

    private static function transferOptions(): TransferOptions
    {
        return new TransferOptions(preserveMtime: true, label: 'trade-names');
    }

    private static function summary(NameTradeEnd $end): string
    {
        return implode(', ', array_map(LogText::path(...), $end->at));
    }
}
