<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FileTransfer;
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
 * No order of renames frees the first name, so the first file waits under a name that ends in
 * {@see TempDirectoryNames::TRADING_NAMES_SUFFIX} while the others are renamed, the last one first. A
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
 * {@see without()} puts only the files beside the videos aside while something else runs, because
 * Sonarr's Manual Import deletes the subtitles and other files it knows of beside a file it moves to
 * another episode.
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
     * @return Result<NameTradeEnd>
     */
    public function carryOut(array $members, \Closure $rename): Result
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

        return $back->isSuccess() ? null : $back;
    }

    /**
     * Runs `$during` while the subtitles, the other files, and the folders beside the videos wait under
     * names no other app reads, and gives each its name back afterwards. When `$keeps` says that
     * what ran may still go on, they wait for the next run of a task that writes files instead.
     *
     * @template T
     * @param list<string> $videoPaths
     * @param \Closure(): Result<T> $during
     * @param \Closure(Result<T>): bool $keeps
     * @return Result<T> What `$during` gave, or a failure when the files could not be put aside and it did not run.
     */
    public function without(array $videoPaths, \Closure $during, \Closure $keeps): Result
    {
        $members = [];
        foreach ($videoPaths as $path) {
            if ($this->beside($path) !== []) {
                $members[] = new NameTradeMember($path, $path, true);
            }
        }
        if ($members === []) {
            return $during();
        }
        $written = $this->owedTrades->write($members, ProcessIdentity::current(), time())->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::databaseFailure('The files beside the videos could not be written down, so nothing was changed')->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }
        $trade = new OwedNameTrade($written->getValue(), $members, [], [], ProcessIdentity::none(), 0);
        $result = null;
        try {
            foreach (array_keys($members) as $place) {
                $aside = $this->putAside($trade, $place, $members[$place]->oldPath, withVideo: false);
                if ($aside->isFailure()) {
                    return Result::fileSystemFailure('The files beside the videos could not be put aside, so nothing was changed')->withCause($aside)->withCategory(LogCategory::forClass(self::class));
                }
            }

            return $result = $during();
        } finally {
            $this->end($trade, hold: $result !== null && $keeps($result));
        }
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
            'These files wait under names that end in %s, because %s, and the next run of a task that changes files gives them their names back: %s.',
            TempDirectoryNames::TRADING_NAMES_SUFFIX,
            $end->why ?? 'they could not be renamed now',
            implode(', ', array_map(static fn(NameTradeAside $aside): string => LogText::path($aside->home), self::waiting($trade))),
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
        foreach (self::waiting($trade) as $aside) {
            if ($aside->isVideo()) {
                $waits[$aside->member] = $aside;
            }
        }
        $isTaken = static fn(int $slot): bool => self::isThere($members[$slot]->oldPath) || self::isThere($members[$slot === 0 ? $last : $slot - 1]->newPath);
        $forward = [];
        if ($waits === []) {
            // Nothing waits but files beside the videos, so every video is where the trade left it.
            if (isset($trade->back[$last]) || ($members[0]->byApp && isset($trade->back[0]))) {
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
        foreach (self::waiting($trade) as $aside) {
            if ($aside->isVideo() || isset($waits[$aside->member]) && !self::isThere($at[$aside->member])) {
                continue;
            }
            $target = $this->freeName(self::besideOf($aside, $at[$aside->member]), $aside->isFolder);
            if ($this->move($aside->aside, $target, $aside->isFolder)->log($this->resultHandler, __METHOD__)->isFailure()) {
                $finished = false;
                continue;
            }
            $sidecars[$aside->member][] = new SidecarMove($aside->home, $target, $aside->isFolder);
        }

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
            $asides[] = new NameTradeAside($place, $file->oldPath, PathNormalizer::join(dirname($file->oldPath), TempDirectoryNames::tradingName(basename($file->oldPath), $mark)), $videoPath, $file->isFolder);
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
    private static function waiting(OwedNameTrade $trade): array
    {
        return array_values(array_filter($trade->asides, static fn(NameTradeAside $aside): bool => self::isThere($aside->aside)));
    }

    private static function isThere(string $path): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));

        return file_exists(WindowsLongPath::forPhp($path)) || is_link(WindowsLongPath::forPhp($path));
    }

    /**
     * The path, or the first free one with a number before its extension when another file took it
     * meanwhile, because a file that waits gets a name a person sees rather than none.
     */
    private function freeName(string $path, bool $isFolder): string
    {
        $free = $path;
        for ($number = 2; self::isThere($free); $number++) {
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $free = PathNormalizer::join(dirname($path), $isFolder || $extension === '' ? basename($path) . '.' . $number : SidecarFiles::stem(basename($path)) . '.' . $number . '.' . $extension);
        }
        if ($free !== $path) {
            $this->logger->warning('Another file has the name ' . LogText::path($path) . ' now, so the file that waited for it is at ' . LogText::path($free) . '.', LogCategory::forClass(self::class));
        }

        return $free;
    }

    /** @return Result<mixed> */
    private function move(string $from, string $to, bool $isFolder): Result
    {
        if (!is_dir(WindowsLongPath::forPhp(dirname($to)))) {
            $created = $this->fileTransfer->createDirectory(dirname($to));
            if ($created->isFailure()) {
                return $created;
            }
        }

        return $isFolder ? $this->fileTransfer->renameFolder($from, $to) : $this->fileTransfer->rename($from, $to);
    }

    private static function summary(NameTradeEnd $end): string
    {
        return implode(', ', array_map(LogText::path(...), $end->at));
    }
}
