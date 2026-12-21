<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Files\FileTransfer;
use App\Core\Files\WaitingFolders;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\OwedNameTradeRepository;
use App\MediaServer\Notify\MediaServerNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use Override;

/**
 * Writes the empty `.ignore` file into each folder a file waits in that has none, once each time
 * the background runner starts, so a file that an older version staged, or put aside while files
 * traded names, is kept out of Emby on Windows after an update as well.
 *
 * The folders are the `.tmp/` folders of the files that wait in Staged Files and the folders that
 * end in `.trading-names` of the trades of names that are not finished. Each costs one look at the
 * disk and, where the file is missing, one empty file, and a folder that is gone is passed by.
 * {@see WaitingFolders} says why the file is there.
 *
 * Emby on Windows lists a file of such a folder that had no `.ignore` file yet, and goes on listing
 * it until its next library scan of the title's folder. So each title whose folder gets its first
 * `.ignore` file here is sent one library scan of its folder, never a metadata refresh, through
 * {@see MediaServerNotifier::afterWaitingFoldersMarked()}, which sends it to Emby on Windows alone.
 * The scans wait {@see self::SCAN_AFTER_SECONDS} after the files are written, because Windows keeps
 * the listing of a Samba share's folder it holds a directory lease on, which a change made on the
 * server's own disk does not end, so a scan in the first minutes read the folder without its new
 * file. A runner that stops within that wait sends none, and a later start, where every folder holds
 * its file, sends nothing.
 */
final class WaitingFolderIgnoreDuty implements BackgroundDuty
{
    /**
     * How long the library scans wait after the `.ignore` files are written. Emby for Windows 4.10.3.0
     * reading a Samba 4.22 share went on listing a copy for a scan 91 s and 212 s after its file was
     * written, and dropped it for every scan 271 s to 6 minutes after, so the wait is twice the
     * longest that failed and more.
     */
    private const int SCAN_AFTER_SECONDS = 600;

    private bool $done = false;

    /** When the library scans are sent, or null when none waits. */
    private ?float $scanAt = null;

    /** @var list<string> The title folders whose waiting folders got their first `.ignore` file. */
    private array $titlesToScan = [];

    public function __construct(
        private readonly StagedOutputRepository  $stagedOutputs,
        private readonly OwedNameTradeRepository $trades,
        private readonly FileTransfer            $fileTransfer,
        private readonly ResultHandler           $resultHandler,
        private readonly TitlePathResolver       $titlePaths,
        private readonly MediaServerNotifier     $notifier,
        private readonly MonotonicClock          $clock,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'waiting-folder-ignore';
    }

    /**
     * Due as the runner starts, due again when the library scans it holds are to be sent, and dormant
     * for the rest of the runner's life.
     */
    #[Override]
    public function secondsUntilNextTick(): int
    {
        if (!$this->done) {
            return 0;
        }

        return $this->scanAt === null ? 86_400 : max(0, (int) ceil($this->scanAt - $this->clock->now()));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->done) {
            return $this->sendScans();
        }
        $this->done = true;
        $folders = [];
        $staged = $this->stagedOutputs->listWaiting()->log($this->resultHandler, __METHOD__);
        foreach ($staged->isSuccess() ? $staged->getValue() : [] as $output) {
            foreach ($output->files as $file) {
                if ($file->role->holdsTemp()) {
                    $folders[dirname($file->tempPath)] = true;
                }
            }
        }
        $trades = $this->trades->all()->log($this->resultHandler, __METHOD__);
        foreach ($trades->isSuccess() ? $trades->getValue() : [] as $trade) {
            foreach ($trade->asides as $aside) {
                $folders[dirname($aside->aside)] = true;
            }
        }
        $marked = 0;
        $titles = [];
        foreach (array_keys($folders) as $folder) {
            if (!WaitingFolders::isWaitingFolder($folder)) {
                continue;
            }
            $first = !$this->fileTransfer->waitingFolderIsMarked($folder);
            if (!$this->fileTransfer->markWaitingFolder($folder)) {
                continue;
            }
            $marked++;
            $title = $first ? $this->titlePaths->getTitlePath($folder) : '';
            if ($title !== '') {
                $titles[$title] = true;
            }
        }
        if ($titles !== []) {
            $this->titlesToScan = array_map(strval(...), array_keys($titles));
            $this->scanAt = $this->clock->now() + self::SCAN_AFTER_SECONDS;
        }

        return Result::success(
            'Each of the ' . $marked . ' folders files wait in has its .ignore file. ' . count($titles) . ' titles got their first one'
            . ($titles === [] ? '.' : ', and each is sent a library scan of its folder in ' . DurationFormatter::words(self::SCAN_AFTER_SECONDS) . '.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sends the library scans of the titles whose waiting folders got their first `.ignore` file, once
     * their wait is over, and nothing before it or after.
     *
     * @return Result<null>
     */
    private function sendScans(): Result
    {
        if ($this->scanAt === null || $this->clock->now() < $this->scanAt) {
            return Result::noOp();
        }
        $titles = $this->titlesToScan;
        $this->scanAt = null;
        $this->titlesToScan = [];
        $told = $this->notifier->afterWaitingFoldersMarked($titles);

        return Result::success(
            count($titles) . ' titles got the first .ignore file in a waiting folder'
            . ($told === [] ? ', and no media server is sent a library scan of them.' : ', and ' . implode(', ', $told) . ' were sent a library scan of each title\'s folder.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
