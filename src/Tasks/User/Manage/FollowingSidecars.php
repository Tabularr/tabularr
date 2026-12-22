<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Plans\PlanInterface;

/**
 * Takes a video's subtitles and other sidecars along when Move Files or Copy Files puts the
 * video in another folder, as Sonarr and Radarr do.
 *
 * A sidecar the plan moves or copies on its own stays out, so no file is handled twice. One
 * whose new name is taken stays where it is, because nothing is overwritten, and so does one
 * whose new name {@see LongNamePolicy} refuses, because a sidecar's stem is never cut.
 */
final class FollowingSidecars
{
    /** The plan {@see $heldKeys} was built for. */
    private ?PlanInterface $heldPlan = null;

    /** @var array<string, true> */
    private array $heldKeys = [];

    public function __construct(
        private readonly SidecarFiles $sidecarFiles,
        private readonly FileTransfer $fileTransfer,
        private readonly ResultHandler $resultHandler,
        private readonly LongNamePolicy $longNamePolicy,
    ) {}

    /**
     * The sidecars that follow the video at `$videoPath` to `$newVideoPath` and are free to. A move
     * takes the video's `.trickplay` folder and its folder in `Subs` too, when the folder they go to
     * is on the same drive, because a folder is only ever renamed. A copy takes no folder.
     *
     * @return list<SidecarMove>
     */
    public function plan(string $videoPath, string $newVideoPath, PlanInterface $plan, bool $withFolders = false): array
    {
        if ($this->heldPlan !== $plan) {
            $this->heldPlan = $plan;
            $this->heldKeys = SidecarFiles::heldKeys($plan->targetPaths());
        }

        return $this->planHolding($videoPath, $newVideoPath, $this->heldKeys, $withFolders);
    }

    /**
     * The sidecars that follow the video at `$videoPath`, as {@see plan()} finds them, where
     * `$heldPaths` are the plan's files in the video's folder, which the plan moves itself. A run that
     * reads its plan in pages names them, so it never holds every path of its plan.
     *
     * @param list<string> $heldPaths
     * @return list<SidecarMove>
     */
    public function planHeld(string $videoPath, string $newVideoPath, array $heldPaths, bool $withFolders = false): array
    {
        return $this->planHolding($videoPath, $newVideoPath, SidecarFiles::heldKeys($heldPaths), $withFolders);
    }

    /**
     * The sidecars that follow a video that no plan names, as {@see plan()} finds them, so a task
     * that moves each video it is given on its own, as Move Episodes into Season Folders does, takes
     * the video's subtitles, pictures, and its folders in `Subs` and `.trickplay` along.
     *
     * @return list<SidecarMove>
     */
    public function planAlone(string $videoPath, string $newVideoPath): array
    {
        return $this->planHolding($videoPath, $newVideoPath, [], true);
    }

    /**
     * @param array<string, true> $heldKeys The files a plan moves itself, which no video takes along.
     * @return list<SidecarMove>
     */
    private function planHolding(string $videoPath, string $newVideoPath, array $heldKeys, bool $withFolders): array
    {
        $planned = $this->sidecarFiles->planTo($videoPath, $newVideoPath, $heldKeys)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return [];
        }
        $folders = [];
        foreach ($withFolders ? $this->sidecarFiles->folderMoves($videoPath, $newVideoPath) : [] as $folder) {
            if ($this->fileTransfer->mayRenameFolderInto($folder->oldPath, dirname($folder->newPath))) {
                $folders[] = $folder;
                continue;
            }
            $this->resultHandler->log(
                Result::success('The folder ' . LogText::path($folder->oldPath) . ' stays, because ' . LogText::path(dirname($folder->newPath)) . ' is on another drive, and a folder is only ever renamed, never copied.', LogLevel::Info)
                    ->withCategory(LogCategory::forClass(self::class)),
                __METHOD__,
            );
        }

        $free = [];
        foreach ([...$planned->getValue(), ...$folders] as $move) {
            if ($this->sidecarFiles->isTaken($move)) {
                $this->resultHandler->log(
                    Result::fileSystemFailure('The sidecar ' . LogText::path($move->oldPath) . ' stays, because ' . LogText::path($move->newPath) . ' is taken.', LogLevel::Warning)
                        ->withCategory(LogCategory::forClass(self::class)),
                    __METHOD__,
                );
                continue;
            }
            $fits = $this->longNamePolicy->fit($move->newPath, pairedSidecar: true);
            if ($fits->isFailure()) {
                $this->resultHandler->log(
                    Result::fileSystemFailure('The sidecar ' . LogText::path($move->oldPath) . ' stays. ' . $fits->getMessage(), LogLevel::Warning)
                        ->withCategory(LogCategory::forClass(self::class)),
                    __METHOD__,
                );
                continue;
            }
            $free[] = $move;
        }

        return $free;
    }

    /**
     * Writes `$moves` down before the video moves from `$videoPath` to `$newVideoPath`, as
     * {@see SidecarFiles::writeDownMoves()} does, so a run stopped after the video moved leaves
     * the sidecars for the next run to move. The id goes to {@see settle()} once they moved.
     *
     * @param list<SidecarMove> $moves
     * @return Result<int>
     */
    public function writeDown(string $videoPath, string $newVideoPath, array $moves): Result
    {
        return $this->sidecarFiles->writeDownMoves($videoPath, $newVideoPath, $moves);
    }

    /** Deletes what {@see writeDown()} wrote, once the video stayed. */
    public function settle(int $owed): void
    {
        $this->sidecarFiles->settle($owed);
    }

    /**
     * Deletes what {@see writeDown()} wrote once the video moved and its sidecars after it, or
     * leaves a sidecar that could not move to the next run, as {@see SidecarFiles::followed()} does.
     */
    public function followed(int $owed): void
    {
        $this->sidecarFiles->followed($owed);
    }

    /** Settles or hands over what {@see writeDown()} wrote, in a `finally`, as {@see SidecarFiles::release()} does. */
    public function release(int $owed): void
    {
        $this->sidecarFiles->release($owed);
    }

    /**
     * Moves each sidecar and returns the moves that landed. A move that fails is logged with
     * its cause and the rest continue.
     *
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    public function move(array $moves): array
    {
        return $this->transfer($moves, false);
    }

    /**
     * Copies each sidecar and returns the copies that landed. The source stays.
     *
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    public function copy(array $moves): array
    {
        return $this->transfer($moves, true);
    }

    /**
     * The report with a row naming the sidecars that went along, under `$label`.
     *
     * @param list<SidecarMove> $moves
     */
    public static function reported(FileReport $report, string $label, array $moves): FileReport
    {
        if ($moves === []) {
            return $report;
        }

        return $report->withDetail(FileReportDetail::tags(
            $label,
            array_map(static fn(SidecarMove $move): array => ['text' => SidecarFiles::shownName($move), 'title' => $move->newPath], $moves),
            FileReportTagTone::Changed,
        ));
    }

    /**
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    private function transfer(array $moves, bool $copy): array
    {
        $landed = [];
        foreach ($moves as $move) {
            $folder = $this->fileTransfer->createDirectory(dirname($move->newPath))->log($this->resultHandler, __METHOD__);
            if ($folder->isFailure()) {
                continue;
            }
            if ($move->isFolder) {
                // A folder is renamed whole or stays, and no task copies one.
                if (!$copy && $this->fileTransfer->renameFolder($move->oldPath, $move->newPath)->log($this->resultHandler, __METHOD__)->isSuccess()) {
                    // Empty, it would keep the season folder the video left.
                    $this->fileTransfer->removeCreatedFolders(array_filter([SidecarFiles::subsFolderOf($move)]));
                    $landed[] = $move;
                }
                continue;
            }
            $options = new TransferOptions(preserveMtime: true, label: $copy ? 'copy-sidecar' : 'move-sidecar');
            $done = $copy
                ? $this->fileTransfer->copy($move->oldPath, $move->newPath, $options)
                : $this->fileTransfer->move($move->oldPath, $move->newPath, $options);
            if ($done->log($this->resultHandler, __METHOD__)->isSuccess()) {
                $landed[] = $move;
            }
        }

        return $landed;
    }
}
