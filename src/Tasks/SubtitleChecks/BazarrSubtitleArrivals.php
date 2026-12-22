<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Paths\TitlePathResolver;
use App\Library\RecentChanges\ChangeScanQueue;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\VobSubPair;

/**
 * Reports the subtitle Bazarr wrote to the New Subtitles page from the Bazarr hook, as soon as
 * Bazarr calls, so its row and the toast of the download come at once whatever task the
 * trigger runs.
 *
 * A subtitle at a path no scan has read yet is registered here through
 * {@see LiveFileRegistrar}, because a trigger whose task runs on the video, such as Clean
 * Embedded Subtitles, registers only the video, and the page would otherwise learn of the
 * subtitle at the next scan. A trigger whose task runs on the subtitle then finds it registered,
 * so its run does not report it a second time through
 * {@see TaskSubtitleCheckFollower::inputRegistered()}. A subtitle Bazarr writes over a file that
 * already has its `media_files` row, as an upgrade to a better subtitle does, is registered by
 * no run either. New content at the path of a checked subtitle replaced it from outside
 * Tabularr, so it waits again, and a subtitle that waits raises the toast of the download on
 * every open page, once, because a second call for a row it did not change raises nothing. The work is one registration and one read of the subtitle's bytes, so
 * Bazarr's call is still answered at once, and a failure is logged and never changes the answer.
 *
 * Bazarr can call before any scan has registered the subtitle's video, because a media manager
 * imported the video a moment before. The subtitle then joins the item of its title, and its row
 * says Episode not matched. Registering a video is a scan's work, as docs/LIBRARY_SCAN_CONTRACT.md
 * says, so the arrival asks {@see ChangeScanQueue} for a plain scan of the title's folder, as the
 * folder watcher asks for one. That scan registers the video and moves the subtitle to its
 * episode, and the row follows its file there.
 *
 * The path comes from a request, so it is read as a task launch reads a target: `..`, `.`, and
 * doubled slashes are taken out of it first, which gives one file one spelling, and a path
 * that then lies outside every library is refused by {@see LibraryPathGuard}. Only a file with
 * a subtitle's extension is registered, because the hook reports the subtitle Bazarr wrote and
 * nothing else. See docs/SECURITY.md "Triggers".
 */
class BazarrSubtitleArrivals
{
    public function __construct(
        private readonly LiveFileRegistrar $registrar,
        private readonly TitlePathResolver $titlePaths,
        private readonly SubtitleChecks $checks,
        private readonly NewSubtitlesNotifier $notifier,
        private readonly ResultHandler $resultHandler,
        private readonly LibraryPathGuard $libraryGuard,
        private readonly LoggerInterface $logger,
        private readonly ChangeScanQueue $scans,
    ) {}

    /**
     * Reports the subtitle at this server path, registering it first when Tabularr does not
     * hold it yet. A path where no file is gets no row, because the row would name a file no
     * scan can find, and neither does a path outside every library or a file that is no subtitle.
     *
     * @return bool whether the subtitle now waits on the page
     */
    public function written(string $subtitlePath): bool
    {
        return $this->waitingFile($subtitlePath) !== null;
    }

    /**
     * Reports the subtitle at this server path as {@see written()} does, and answers its media
     * file when it now waits on the page, which the Bazarr hook asks a check against the speech for.
     */
    public function waitingFile(string $subtitlePath): ?int
    {
        $subtitlePath = PathNormalizer::collapseTraversal($subtitlePath);
        $extension = strtolower(FileExtension::of($subtitlePath));
        if (!in_array($extension, SubtitleChecks::subtitleExtensions(), true) || !$this->libraryGuard->isInsideLibrary($subtitlePath)) {
            $this->logger->notice(NameMark::fromStars('A Bazarr hook named a subtitle that is no subtitle file inside a library, so *New Subtitles* does not list it.'), LogCategory::forClass(self::class));

            return null;
        }
        if (!is_file(WindowsLongPath::forPhp($subtitlePath))) {
            return null;
        }
        // A VobSub download is one subtitle, which the page lists by its index.
        $subtitlePath = VobSubPair::indexOf($subtitlePath) ?? $subtitlePath;
        $titlePath = $this->titlePaths->getTitlePath($subtitlePath);
        $row = $this->registrar->register($subtitlePath, $titlePath);
        $id = Cast::toInt($row['media_file_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $arrival = $this->checks->subtitleArrived($id, NewSubtitleSource::Bazarr)->log($this->resultHandler, __METHOD__);
        if ($arrival->isFailure() || !$arrival->getValue()->waits()) {
            return null;
        }
        $this->askForScanOfUnregisteredVideo($id, $titlePath);
        // A download Bazarr reports a second time changed nothing, and the pages and the toast
        // heard of it at the first call.
        if (!$arrival->getValue()->raisesToast()) {
            return $id;
        }
        $this->notifier->changed();
        $row = $arrival->getValue()->newSubtitleId;
        if ($row !== null) {
            $this->notifier->bazarrDownloaded($row);
        }

        return $id;
    }

    /**
     * Asks for a plain scan of the title's folder when Tabularr holds no video for the subtitle,
     * so the scan registers the video and the subtitle finds its episode. A scan already queued
     * takes the folder in, and a library whose first scan has not started reads the folder then.
     */
    private function askForScanOfUnregisteredVideo(int $subtitleFileId, string $titlePath): void
    {
        if ($titlePath === '') {
            return;
        }
        $held = $this->checks->holdsVideoOf($subtitleFileId)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure() || $held->getValue()) {
            return;
        }
        $folders = $this->scans->foldersToScan([$titlePath]);
        if ($folders === []) {
            return;
        }
        $this->scans->queue($folders)->log($this->resultHandler, __METHOD__);
        $this->logger->verbose('Bazarr reported a subtitle whose video no scan has registered, so a scan of ' . LogText::path($titlePath) . ' is queued.', LogCategory::forClass(self::class));
    }
}
