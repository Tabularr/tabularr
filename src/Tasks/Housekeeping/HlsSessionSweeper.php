<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DirectoryTools;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsRoot;
use App\Streaming\HlsSessionManager;

/**
 * Deletes HLS session directories nobody is streaming any more.
 *
 * A session's folder is removed when its player closes, through
 * {@see \App\Web\Controllers\FileStreamController::hlsStop()}, and five minutes after a
 * player last asked for it, through {@see \App\Streaming\HlsIdleSessionDuty}. This sweep is
 * the backstop for a folder neither reached, such as one left while the background runner was
 * down.
 *
 * This is the safest sweep in the task, because HLS segments are derived. Deleting a live
 * library file is unrecoverable, and deleting these costs a re-transcode the next time
 * someone presses play on that title. That asymmetry is why this step can be enabled by
 * default while trash retention cannot.
 *
 * It still refuses to touch a session whose ffmpeg is alive. `.hls.lock` holds the PID, and
 * {@see HlsProcessSupervisor} owns reading and testing it. Reusing that rather than
 * re-deriving PID liveness is deliberate, because a second implementation is how the two
 * end up disagreeing about a cross-user process.
 *
 * A paused stream is the case that must not break. A viewer who pauses for two hours has a
 * live ffmpeg only until it finishes filling its segment buffer, after which the process
 * exits and the directory looks abandoned by both tests. That is why the age threshold is a
 * full day rather than the hour a segment's lifetime would suggest, and why being wrong is
 * survivable, since pressing play re-transcodes.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class HlsSessionSweeper
{
    public function __construct(
        private readonly Config               $config,
        private readonly HlsProcessSupervisor $processSupervisor,
        private readonly DirectoryTools       $directoryTools,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * @return Result<int> session directories removed
     */
    public function run(): Result
    {
        $root = HlsRoot::path($this->config);
        if ($root === '' || !is_dir($root)) {
            return Result::successWithInt(0, 'No HLS root to sweep: ' . $root, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $entries = @FolderListing::scan($root);
        if ($entries === false) {
            return Result::successWithInt(0, 'Could not read the HLS root: ' . $root, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $cutoff = time() - SettingsRegistry::HLS_SESSION_SWEEP_MIN_AGE_SECONDS;
        $removed = 0;
        $files = 0;
        $liveSkipped = 0;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $root . DIRECTORY_SEPARATOR . $entry;
            // The folder can be one people use too, so only a name the app gives a session is one.
            if (!HlsSessionManager::isSessionName($entry) || !is_dir($path) || FilesystemLink::isLink($path)) {
                continue;
            }

            if ($this->hasLiveTranscode($path)) {
                $liveSkipped++;
                continue;
            }

            // This takes the deepest mtime rather than the directory's own. A directory's
            // mtime moves only when an entry is added or removed, so a session still having
            // segments rewritten in place can look untouched from the top.
            $newest = $this->directoryTools->newestMtime($path);
            if ($newest === null || $newest >= $cutoff) {
                continue;
            }

            $files += $this->directoryTools->deleteTree($path)['files'];
            $removed++;
            $this->logger->debug('Removed abandoned HLS session: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($removed, sprintf(
            'Removed %s totaling %s; '
            . '%s still %s a live transcode.',
            CountFormatter::withNoun($removed, 'abandoned HLS session', 'abandoned HLS sessions'),
            CountFormatter::withNoun($files, 'file', 'files'),
            CountFormatter::withNoun($liveSkipped, 'session', 'sessions'),
            $liveSkipped === 1 ? 'has' : 'have',
        ), $removed + $files > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether this session's lock names a process that is still running. */
    private function hasLiveTranscode(string $sessionDir): bool
    {
        $lockPath = $sessionDir . DIRECTORY_SEPARATOR . '.hls.lock';
        if (!is_file($lockPath)) {
            return false;
        }

        $pid = $this->processSupervisor->readPidFromLock($lockPath);

        return $pid !== null && $this->processSupervisor->isPidRunning($pid);
    }
}
