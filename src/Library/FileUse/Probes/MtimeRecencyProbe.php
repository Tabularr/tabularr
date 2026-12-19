<?php

declare(strict_types=1);

namespace App\Library\FileUse\Probes;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\FileUse\CompletenessVerdict;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Library\FileUse\WriterHandoverRegistry;

/**
 * Treats a file whose mtime moved within the hot window as still being written, unless the app
 * can account for that write.
 *
 * Recency costs nothing, because every caller has already run `file_exists()` on the path, so
 * the inode is in PHP's stat cache and `filemtime()` costs no syscall. It also sees writers
 * the app cannot enumerate: a Servarr import copying in, a download client flushing, Tdarr
 * copying a transcode back, rsync from another machine and a manual ffmpeg all bump mtime on
 * every write, with no API, privilege or PID namespace needed, and it holds when the writer is
 * on a different host.
 *
 * Recency is evidence of a live writer only when the writer is unaccounted for, and the app
 * can account for two. Each gets a veto scoped to the hot branch. The handover check runs
 * first, because it is a hash lookup against run-scoped state where self-write custody is a
 * database read.
 *
 * The self-write exception inverts the inference for the app's own output, where mtime is
 * recent because the task finished writing. Without it a webhook chain of several tasks
 * against one file, serialized by the queue's per-path lock, dies the moment any step mutates
 * the file, because every later step reads the fresh install as busy and skips for the whole
 * hot window. A file was skipped 165 ms after the app installed it. On the hot branch the
 * probe asks {@see MediaFileRepository::findProducedFingerprintByPath()} whether the newest
 * live row at this path was produced by the app, and compares the recorded size and mtime
 * against the file on disk. An exact match means the bytes are the ones the terminated writer
 * left, so the file is Free.
 *
 * That match is equality rather than provenance. Having produced the file once would exempt a
 * file an external writer has since appended to, so the pair must still match, which is the
 * guarantee the scanner's fast path relies on in
 * {@see MediaFileRepository::hasLiveExactPathSizeMtime()}. As soon as anything else writes,
 * size or mtime diverges and recency re-engages. The query runs only on the hot branch, so a
 * settled file returns Free without touching the database, and the read happens for files
 * modified in the last {@see SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS} seconds.
 *
 * The writer-handover exception is the mirror image, for the writer that is not the app. A
 * Sonarr or Radarr import webhook, a Bazarr post-processing command or an operator's script
 * fires after that writer has finished, so a task launched by one is looking at a finished
 * file. Whether recency defers it depends on the lag: a Servarr import-to-launch lag measured
 * at 102 s and 117 s against a 120 s window sits at the edge, and a hook that fires the
 * instant it finishes writing, as Bazarr's does, is 0 s old every time.
 * {@see WriterHandoverRegistry} holds the declaration for the current run, stamped on the
 * `jobs` row by the launching endpoint rather than guessed from a trigger label, and applies
 * the same equality discipline: the path must be one the launch named, and the file's mtime
 * must not have moved past the moment the launch was recorded, because a write after the
 * writer said it was done is the writer this probe exists to catch.
 *
 * Both outcomes of that belt are logged, because neither is visible from outside. An admitted
 * file leaves a debug breadcrumb, which otherwise looks like a file outside the window, and a
 * revoked handover gets its own skip reason, which otherwise reads as a handover that never
 * fired and sends the next reader after a wiring bug. The reason for a file nobody vouched
 * for is unchanged.
 *
 * Custody covers only writers the app knows about. For an rsync from another host, a download
 * client's move or a person with an editor, recency cannot separate a copy in flight from an
 * edit that finished 30 seconds ago, and no timestamp carries that difference. The file does:
 * a copy still arriving announces a duration whose bytes are not there yet. So the hot
 * branch's last step is {@see MediaCompletenessInspector}, which decodes the last second.
 * `Incomplete` is proof and says so in the reason, `Complete` releases the file, and `Unknown`
 * falls through to the recency answer. `Unknown` covers a file that is not a media container,
 * a missing ffmpeg, a timeout and a spent probe budget. The inspector is blind to a live
 * encode, which the other two probes cover.
 *
 * A file a run from Edit Subtitles names is the third exception. Its task writes the file only
 * while its size and modified time are what the dialog read, and refuses it otherwise, so the
 * comparison takes the place of the wait, and a person who saves twice within a minute has the
 * second edit written. {@see WriterHandoverRegistry::isPlannedFile()} holds those files.
 *
 * Each exception vetoes this probe's recency inference and nothing more. {@see DotSiblingProbe}
 * and {@see \App\Connections\Tdarr\TdarrQueueProbe} still run and can still report InUse on fresh output, whether the
 * app or an arr produced it.
 *
 * The remaining trade-off is over-caution. A file whose copy finished 30 s ago, which the app
 * neither produced nor was handed, reads hot and is deferred to the next run. A batch task
 * recurs, so a deferred file costs a cycle where a half-written file costs a corruption.
 * {@see SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS} is the knob.
 */
final class MtimeRecencyProbe implements FileUseProbe
{
    /** The source a verdict of this probe names, which a deferral's report ends with in brackets. */
    public const string SOURCE = 'mtime';

    /**
     * How long a file whose end decodes must have been quiet to count as written. A copy writes
     * more often than this, so a file last written sooner is looked at again once this long has
     * passed since its last write, which costs no wait for a file quiet for longer.
     */
    public const int QUIET_SECONDS = 2;

    /**
     * How far ahead of this server's clock a modified time may lie and still count as a share's
     * clock that runs ahead, an hour. A share's clock runs seconds or minutes ahead, so a time
     * farther ahead is a wrong time, such as one a tool set by hand, and the file reads as
     * settled rather than wait for it.
     */
    public const int FARTHEST_AHEAD_SECONDS = 3600;

    /** @var \Closure(float): void waits the given seconds, which a test replaces */
    private readonly \Closure $pause;

    public function __construct(
        private readonly MediaFileRepository     $mediaFileRepository,
        private readonly ResultHandler           $resultHandler,
        private readonly WriterHandoverRegistry  $writerHandoverRegistry,
        private readonly LoggerInterface         $logger,
        private readonly MediaCompletenessInspector $completenessInspector,
        private readonly ?Config                 $config = null,
        ?\Closure                                $pause = null,
    ) {
        $this->pause = $pause ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        if (!($this->config?->settingBool('tasks.file_use.mtime_enabled')
            ?? SettingsRegistry::defaultBool('tasks.file_use.mtime_enabled'))
        ) {
            return FileUseVerdict::free(self::SOURCE);
        }

        $mtime = @filemtime(WindowsLongPath::forPhp($path));
        if ($mtime === false) {
            // The file vanished or became unreadable between the caller's existence check
            // and here. The caller's own missing-file handling is the authority, so this
            // claims no knowledge rather than inventing a skip reason.
            return FileUseVerdict::unknown(self::SOURCE, 'could not read the modification time');
        }

        $age = time() - $mtime;

        // A modified time ahead of this server's clock comes from a share whose clock runs ahead,
        // which stamps a copy in flight with its own time, so the file counts as still being
        // written until the server's clock passes that time, and its end is not read. Tabularr's
        // own finished write is the one exception, because its time is the share's too. A time
        // farther ahead than FARTHEST_AHEAD_SECONDS is a wrong time and reads as settled, so no
        // file waits for a time years away.
        if ($age < 0) {
            if (-$age > self::FARTHEST_AHEAD_SECONDS || $this->isOwnFinishedWrite($path, $mtime)) {
                return FileUseVerdict::free(self::SOURCE);
            }

            return FileUseVerdict::inUse(
                self::SOURCE,
                sprintf("modified %s ahead of this server's clock, so it is taken as still being written", self::seconds(-$age)),
                FileUseCause::RecentModification,
            );
        }

        if ($age < SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS) {
            if ($this->writerHandoverRegistry->isPlannedFile($path)) {
                $this->logger->debug(sprintf(
                    NameMark::fromStars('*Edit Subtitles* read %s, modified %d s ago, so its task compares it with that read in place of the wait.'),
                    LogText::path($path),
                    $age,
                ), LogCategory::forClass(self::class));

                return FileUseVerdict::free(self::SOURCE);
            }

            // Handover first, because it is a hash lookup against this run's declaration
            // where self-write custody is a database read. A webhook-launched run hits this
            // on its own target file, so the common fresh-file case never reaches the
            // query.
            if ($this->writerHandoverRegistry->isHandedOver($path, $mtime)) {
                // The breadcrumb that proves this exception fired. Without it an admitted
                // file is indistinguishable from a file outside the window, so a handover
                // that stopped working, through a re-labeled webhook or two DI instances,
                // would look like a quiet afternoon.
                $this->logger->debug(sprintf(
                    'Handover admits %s: modified %d s ago, before the launch that vouched for it.',
                    LogText::path($path),
                    $age,
                ), LogCategory::forClass(self::class));

                return FileUseVerdict::free(self::SOURCE);
            }

            if ($this->isOwnFinishedWrite($path, $mtime)) {
                return FileUseVerdict::free(self::SOURCE);
            }

            // Neither writer could be accounted for, so ask the file. It is the only
            // evidence in the stack drawn from the artifact rather than its metadata, and it
            // is decisive in both directions when it ran. Unknown falls through to the
            // inference.
            // Read before the decode, from the stat the modification time came from.
            $size = @filesize(WindowsLongPath::forPhp($path));
            $completenessEnabled = $this->config?->settingBool('tasks.file_use.completeness_enabled')
                ?? SettingsRegistry::defaultBool('tasks.file_use.completeness_enabled');
            $completeness = $completenessEnabled
                ? $this->completenessInspector->inspect($path)
                : CompletenessVerdict::Unknown;
            if ($completeness === CompletenessVerdict::Incomplete) {
                return FileUseVerdict::inUse(
                    self::SOURCE,
                    sprintf(
                        'modified %s ago and the end of the file will not decode, so it is still being written',
                        self::seconds($age),
                    ),
                    FileUseCause::IncompleteTail,
                );
            }

            // The end of a file whose header names no length, as a transport stream's does,
            // decodes while the file is still being copied, because its end is whatever is there.
            // A copy in flight grows while ffmpeg reads that end, or within a moment of its last
            // write, which stillGrows() looks at.
            if ($completeness === CompletenessVerdict::Complete && $this->stillGrows($path, $mtime, $size)) {
                return FileUseVerdict::inUse(
                    self::SOURCE,
                    sprintf('modified %s ago, and the file grew while it was read, so it is still being written', self::seconds($age)),
                    FileUseCause::IncompleteTail,
                );
            }

            if ($completeness === CompletenessVerdict::Complete) {
                $this->logger->debug(sprintf(
                    '%s was modified %d s ago but decodes to its declared end, so it is complete.',
                    LogText::path($path),
                    $age,
                ), LogCategory::forClass(self::class));

                return FileUseVerdict::free(self::SOURCE);
            }

            // A file the launch named whose bytes then moved is the belt doing its job, and
            // it says so, because the generic reason would read as a handover that never
            // fired and send the next reader hunting for a wiring bug rather than for the
            // writer that touched the file.
            if ($this->writerHandoverRegistry->isDeclared($path)) {
                return FileUseVerdict::inUse(
                    self::SOURCE,
                    sprintf(
                        'modified %s ago, after the launch that vouched for it, so a newer writer is assumed',
                        self::seconds($age),
                    ),
                    FileUseCause::RecentModification,
                );
            }

            return FileUseVerdict::inUse(
                self::SOURCE,
                sprintf('modified %s ago, so it may still be open for writing', self::seconds($age)),
                FileUseCause::RecentModification,
            );
        }

        return FileUseVerdict::free(self::SOURCE);
    }

    /** A count of seconds with its word, as "1 second" or "599 seconds", for a reason a person reads in the task monitor. */
    private static function seconds(int $count): string
    {
        return CountFormatter::withNoun($count, 'second', 'seconds');
    }

    /**
     * Whether a file whose end decodes is still growing: it grew while its end was read, or, last
     * written less than {@see QUIET_SECONDS} ago, it grows before that much time has passed since.
     * The end of a file is read in a fraction of a second on a local disk, between two writes of a
     * copy that comes slowly over a network.
     */
    private function stillGrows(string $path, int $mtime, int|false $size): bool
    {
        if (self::grewSince($path, $mtime, $size)) {
            return true;
        }
        $wait = $mtime + self::QUIET_SECONDS + 1 - microtime(true);
        if ($wait <= 0.0 || $wait > self::QUIET_SECONDS + 1) {
            return false;
        }
        ($this->pause)($wait);

        return self::grewSince($path, $mtime, $size);
    }

    /**
     * Whether the file at `$path` has another size or modified time than `$mtime` and `$size`,
     * which it had before its end was decoded. A file that cannot be read again says nothing.
     */
    private static function grewSince(string $path, int $mtime, int|false $size): bool
    {
        $longPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $longPath);
        $nowMtime = @filemtime($longPath);
        $nowSize = @filesize($longPath);

        return $nowMtime !== false && $nowSize !== false && $size !== false && ($nowMtime !== $mtime || $nowSize !== $size);
    }

    /**
     * How long until a file last modified at `$mtime` leaves the hot window, or 0 when it
     * already has. A time ahead of `$now` leaves it the hot window after the clock passes that
     * time, and a time farther ahead than {@see FARTHEST_AHEAD_SECONDS} counts as settled. A
     * caller that waits for a file to settle waits this long.
     */
    public static function secondsUntilSettled(int $mtime, int $now): int
    {
        if ($mtime > $now) {
            return self::isAhead($mtime, $now) ? $mtime - $now + SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS : 0;
        }

        return max(0, SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS - ($now - $mtime));
    }

    /**
     * Whether a modified time lies ahead of `$now` by no more than {@see FARTHEST_AHEAD_SECONDS},
     * so the file counts as still being written by a share whose clock runs ahead.
     */
    public static function isAhead(int $mtime, int $now): bool
    {
        return $mtime > $now && $mtime - $now <= self::FARTHEST_AHEAD_SECONDS;
    }

    /**
     * Whether the recent modification at `$path` is this app's own completed install, proven
     * by an exact match against the fingerprint recorded when the app produced the file.
     *
     * It fails safe in every direction. A query failure, a path the app never produced, and
     * any divergence in size or mtime all answer false, which defers the file to the next
     * run.
     */
    private function isOwnFinishedWrite(string $path, int $mtime): bool
    {
        $fingerprintResult = $this->mediaFileRepository
            ->findProducedFingerprintByPath($path)
            ->log($this->resultHandler, __METHOD__);
        if ($fingerprintResult->isFailure()) {
            return false;
        }

        $fingerprint = $fingerprintResult->getValue();
        if ($fingerprint === []) {
            return false;
        }

        // Rides the same warm stat cache as the filemtime() above, costing no syscall.
        $size = @filesize(WindowsLongPath::forPhp($path));
        if ($size === false) {
            return false;
        }

        return $fingerprint['file_mtime'] === $mtime && $fingerprint['file_size'] === $size;
    }
}
