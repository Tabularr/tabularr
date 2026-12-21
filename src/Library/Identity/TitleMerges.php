<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Cli\RunEnvironment;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\TitleHistory\TitleChangeCause;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerTitleListings;

/**
 * Finds the titles whose folder moved by a copy then a delete, and merges each into the title
 * that holds its files now, once a scan has marked its files gone. See docs/MEDIA_IDENTITY.md
 * "A title whose folder moved merges by itself".
 *
 * A title merges into another when it holds no live file, the video or audio files that left at
 * most {@see TitleMergeRepository::SUCCESSOR_DAYS} days before the last of them left as missing,
 * moved, or with their library or library path, and each of them has a successor in that one other
 * title. An episode whose file was gone before that says nothing, because no copy could hold it,
 * and the copy is made in that window. A successor is a live file of the same edge hash and size first found at most
 * {@see TitleMergeRepository::SUCCESSOR_DAYS} days before it left, or the file a scan matched to
 * it while its storage listed nothing. When the files do not show it, because they changed on the
 * way, Sonarr, Radarr, or Lidarr listing the title's item at a title first found in that window
 * shows it. When the title lost at least as many files before that window as show the move, a few
 * files are weak evidence, because two series can share one, so the two titles must then also share
 * an id or a folder name. The two must be of one kind with no id that differs, a person must not have kept them
 * apart, and the old folder must still open or be gone from a parent folder that answers, because
 * a drive or a share that went away reads as empty. Files whose lines are in the other title
 * already were moved there, so the old folder is not asked about them. A title whose files went to
 * two titles, or left with no copy, merges with nothing.
 *
 * Every scan looks at the titles that emptied in the window, so one that could not be decided,
 * because its media manager did not answer or a copy was in two titles, is decided by a later
 * scan, and after the window nothing merges any more. A merged title that holds a live file again
 * is split apart, because the evidence that merged it is gone.
 */
class TitleMerges
{
    public function __construct(
        private readonly TitleMergeRepository      $merges,
        private readonly TitleMerge                $merge,
        private readonly LeftTitleRepository       $leftTitles,
        private readonly MediaIdentityRepository   $identity,
        private readonly AudioVideoExtensions      $audioVideoExtensions,
        private readonly TitleFolderName           $folderName,
        private readonly MediaManagerPathRouter    $router,
        private readonly MediaManagerTitleListings $listings,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
    ) {}

    /**
     * Splits the merged titles that hold a file again, marks the files this scan found gone as
     * moved when they have a successor, and merges each title that moved. It returns the folders
     * of the titles kept, which the scan reads again.
     *
     * @param list<int> $missingFileIds The files this scan marked missing.
     * @param array<int, string> $awayMatches Each indexed file this scan matched while its storage listed nothing, with the title folder of the file that matched it.
     * @param (\Closure(string): bool)|null $isLeft Whether the scan leaves a title folder to a running run that moves its files.
     * @return Result<list<string>>
     */
    public function settle(array $missingFileIds, array $awayMatches, string $now, ?\Closure $isLeft = null): Result
    {
        $split = $this->splitReturned($now, $isLeft);
        if ($split->isFailure()) {
            return $split;
        }
        foreach (array_chunk($missingFileIds, 500) as $chunk) {
            $relabeled = $this->merges->relabelMovedCopies($chunk);
            if ($relabeled->isFailure()) {
                return $relabeled;
            }
        }
        $since = self::windowBefore($now);
        $emptied = $this->merges->findEmptiedSince($since);
        $left = $emptied->isFailure() ? $emptied : $this->leftTitles->findEmptiedSince($since);
        $forgotten = $left->isFailure() ? $left : $this->leftTitles->forgetBefore($since);
        if ($forgotten->isFailure()) {
            return $forgotten;
        }
        $titleIds = array_values(array_unique([...$emptied->getValue(), ...$left->getValue()]));
        sort($titleIds);
        $awayTitles = $this->awayTitles($awayMatches);
        if ($awayTitles->isFailure()) {
            return $awayTitles;
        }

        $kept = $split->getValue();
        $pairs = [];
        $keptPaths = [];
        foreach ($titleIds as $titleId) {
            $target = $this->targetOf($titleId, $awayTitles->getValue());
            if ($target === null) {
                continue;
            }
            [$keptId, $evidence, $keptPath] = $target;
            // A running run moves files of one of the two, so the scan after it decides.
            if ($isLeft !== null && $this->leavesOneOf([$titleId, $keptId], $isLeft)) {
                continue;
            }
            $pairs[] = [$titleId, $keptId, $evidence];
            $keptPaths[] = $keptPath;
        }
        // The files were moved by another app or a person, so each merge reads as found by the scan
        // that found them, with that scan's log. A title that merges is never the title another merges
        // into, because only a title that holds a live file is kept, so each was decided as it would be
        // one at a time, and they merge many to a transaction with other writers let in between.
        foreach ($this->merge->mergeAll($pairs, TitleChangeCause::found(RunEnvironment::jobId()), $now) as $index => $merged) {
            if ($merged->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $kept[] = $keptPaths[$index];
            }
        }

        return Result::successWithArray(array_values(array_unique($kept)), '', LogLevel::Debug);
    }

    /**
     * Whether the scan leaves the folder of one of the titles to a running run.
     *
     * @param list<int> $titleIds
     * @param \Closure(string): bool $isLeft
     */
    private function leavesOneOf(array $titleIds, \Closure $isLeft): bool
    {
        $facts = $this->merges->findFacts($titleIds)->log($this->resultHandler, __METHOD__);
        // Both are asked, because each folder the scan leaves is owed a scan of its own.
        $left = array_filter($facts->isSuccess() ? $facts->getValue() : [], static fn(array $fact): bool => $isLeft($fact['path']));

        return $left !== [];
    }

    /**
     * Splits each merged title that holds a live file again from the title it is merged into.
     *
     * @param (\Closure(string): bool)|null $isLeft
     * @return Result<list<string>> The folders of the titles split.
     */
    private function splitReturned(string $now, ?\Closure $isLeft): Result
    {
        $returned = $this->merges->findMergedHoldingFiles();
        if ($returned->isFailure()) {
            return $returned;
        }
        $folders = [];
        foreach ($returned->getValue() as [$titleId, $keptId]) {
            if ($isLeft !== null && $this->leavesOneOf([$titleId, $keptId], $isLeft)) {
                continue;
            }
            $split = $this->merge->split($titleId, TitleChangeCause::tabularr(), false, $now)->log($this->resultHandler, __METHOD__);
            if (!$split->isSuccess()) {
                continue;
            }
            $facts = $this->merges->findFacts([$titleId, $keptId])->log($this->resultHandler, __METHOD__);
            foreach ($facts->isSuccess() ? $facts->getValue() : [] as $fact) {
                $folders[] = $fact['path'];
            }
            $this->logger->info(sprintf('Title %d was split apart from title %d, because a file is back in its folder.', $titleId, $keptId), LogCategory::forClass(self::class));
        }

        return Result::successWithArray($folders);
    }

    /**
     * The title of each folder the scan's away matches name, by the file they matched.
     *
     * @param array<int, string> $awayMatches
     * @return Result<array<int, int>>
     */
    private function awayTitles(array $awayMatches): Result
    {
        if ($awayMatches === []) {
            return Result::successWithArray([]);
        }
        $titles = $this->identity->findTitleIdentitiesByPaths(array_values(array_unique($awayMatches)));
        if ($titles->isFailure()) {
            return $titles;
        }
        $byFile = [];
        foreach ($awayMatches as $fileId => $folder) {
            $title = $titles->getValue()[$folder] ?? null;
            if ($title !== null) {
                $byFile[$fileId] = $title['id'];
            }
        }

        return Result::successWithArray($byFile);
    }

    /**
     * The title `$titleId` moved to, with what showed it and its folder, or null when it moved
     * nowhere one can tell.
     *
     * @param array<int, int> $awayTitles
     * @return array{0: int, 1: string, 2: string}|null
     */
    private function targetOf(int $titleId, array $awayTitles): ?array
    {
        $files = $this->merges->findLastFiles($titleId)->log($this->resultHandler, __METHOD__);
        $left = $this->leftTitles->findFilesThatLeft($titleId)->log($this->resultHandler, __METHOD__);
        if (!$files->isSuccess() || !$left->isSuccess()) {
            return null;
        }
        $media = array_values(array_filter([...$files->getValue(), ...$left->getValue()], fn(array $file): bool => $this->audioVideoExtensions->contains($file['extension'])));
        if ($media === []) {
            return null;
        }
        $emptiedAt = max(array_column($media, 'deleted_at'));
        $leftWithTheMove = self::windowBefore($emptiedAt);
        $targets = [];
        $earlier = [];
        $unsettled = false;
        $evidence = 'files';
        $gone = array_column($files->getValue(), 'id');
        $tookLines = true;
        foreach ($media as $file) {
            if ($file['deleted_at'] < $leftWithTheMove) {
                $earlier[] = $file['successors'];
                continue;
            }
            if (!in_array($file['reason'], TitleMergeRepository::GONE_REASONS, true)) {
                return null;
            }
            $tookLines = $tookLines && !in_array($file['id'], $gone, true);
            $successors = $file['successors'];
            if (isset($awayTitles[$file['id']]) && $awayTitles[$file['id']] !== $titleId) {
                $successors[] = $awayTitles[$file['id']];
                $evidence = 'away';
            }
            $unsettled = $unsettled || $successors === [];
            foreach ($successors as $successor) {
                $targets[$successor] = true;
            }
        }
        if (count($targets) > 1) {
            return null;
        }
        $targetId = array_key_first($targets);
        if ($unsettled) {
            $targetId = $this->listedTarget($titleId, $targetId, $emptiedAt);
            $evidence = 'manager';
        }
        if ($targetId === null) {
            return null;
        }
        $unexplained = count(array_filter($earlier, static fn(array $successors): bool => !in_array($targetId, $successors, true)));
        $fewFiles = $evidence !== 'manager' && $unexplained >= count($media) - $unexplained;

        return $this->guarded($titleId, $targetId, $evidence, $fewFiles, $tookLines);
    }

    /** The time {@see TitleMergeRepository::SUCCESSOR_DAYS} days before `$time`. */
    private static function windowBefore(string $time): string
    {
        return DbClock::fromTimestamp((DbClock::parse($time) ?? time()) - TitleMergeRepository::SUCCESSOR_DAYS * 86400);
    }

    /**
     * The one title first found in the window before `$emptiedAt` at whose folder the media
     * manager lists the item of `$titleId`, asked about the title some files went to, else about
     * the young titles that share its ids. Null when none or several answer, or the service does
     * not.
     */
    private function listedTarget(int $titleId, ?int $fileTarget, string $emptiedAt): ?int
    {
        $since = self::windowBefore($emptiedAt);
        $candidates = $this->merges->findYoungTitlesSharingAnId($titleId, $since)->log($this->resultHandler, __METHOD__);
        $ids = $fileTarget !== null ? [$fileTarget] : ($candidates->isSuccess() ? $candidates->getValue() : []);
        $facts = $this->merges->findFacts([$titleId, ...$ids])->log($this->resultHandler, __METHOD__);
        $old = $facts->isSuccess() ? ($facts->getValue()[$titleId] ?? null) : null;
        if ($old === null) {
            return null;
        }
        $listed = [];
        foreach ($ids as $id) {
            $fact = $facts->getValue()[$id] ?? null;
            if ($fact === null || $fact['found_at'] < $since) {
                continue;
            }
            $listing = $this->router->serviceFor($this->listings, $fact['path']);
            $answer = $listing?->listsTitleAt($old['path'], $fact['path'])->log($this->resultHandler, __METHOD__);
            if ($answer !== null && $answer->isSuccess() && $answer->getValue() === true) {
                $listed[] = $id;
            }
        }

        return count($listed) === 1 ? $listed[0] : null;
    }

    /**
     * The merge of `$titleId` into `$targetId`, when every guard lets it: one kind, no id that
     * differs, the target merged nowhere and holding a file, the two not kept apart, and the old
     * folder still opening or gone from a parent folder that answers.
     *
     * @param bool $fewFiles Whether the title lost at least as many files before the move as show it, so the two must also share an id or a folder name.
     * @param bool $tookLines Whether every file that shows the move took its line to the target, so it is there and the old folder is not asked.
     * @return array{0: int, 1: string, 2: string}|null
     */
    private function guarded(int $titleId, int $targetId, string $evidence, bool $fewFiles, bool $tookLines): ?array
    {
        $facts = $this->merges->findFacts([$titleId, $targetId])->log($this->resultHandler, __METHOD__);
        $old = $facts->isSuccess() ? ($facts->getValue()[$titleId] ?? null) : null;
        $new = $facts->isSuccess() ? ($facts->getValue()[$targetId] ?? null) : null;
        if ($old === null || $new === null || $old['kind'] !== $new['kind'] || $new['merged_into'] !== null || !$new['live']) {
            return null;
        }
        foreach (array_intersect_key($old['ids'], $new['ids']) as $column => $value) {
            if ($new['ids'][$column] !== $value) {
                return null;
            }
        }
        if ($fewFiles && array_intersect_key($old['ids'], $new['ids']) === [] && !self::sameFolderName($old['path'], $new['path'])) {
            return null;
        }
        $apart = $this->merges->keptApart($titleId, $targetId)->log($this->resultHandler, __METHOD__);
        if (!$apart->isSuccess() || $apart->getValue()) {
            return null;
        }
        if (!$tookLines && !$this->folderAnswers($old['path'])) {
            $this->logger->info(sprintf(
                'Title %d was not merged into title %d, because the folder that held "%s" does not open, so its drive or share may be away.',
                $titleId,
                $targetId,
                LogText::path($old['path']),
            ), LogCategory::forClass(self::class));

            return null;
        }

        return [$targetId, $evidence, $new['path']];
    }

    /** Whether two title folders carry one name, in whatever case. */
    private static function sameFolderName(string $path, string $other): bool
    {
        return mb_strtolower(basename($path)) === mb_strtolower(basename($other));
    }

    /**
     * Whether the old folder still opens, or is gone while the nearest folder above it that is
     * still there, up to its library folder, opens and lists an entry.
     */
    private function folderAnswers(string $path): bool
    {
        $phpPath = WindowsLongPath::forPhp($path);
        if (is_dir($phpPath)) {
            $handle = @opendir($phpPath);
            if ($handle !== false) {
                closedir($handle);

                return true;
            }

            return false;
        }

        return TitleFolderPresence::isGoneFromAnsweringParent($path, max(1, $this->folderName->levels($path)));
    }
}
