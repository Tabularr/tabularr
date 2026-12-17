<?php

declare(strict_types=1);

namespace App\Library\FileUse;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;

/**
 * The per-run record of the files an external writer has announced it is finished with, the
 * second custody exception to {@see Probes\MtimeRecencyProbe}'s recency rule alongside the
 * app's own finished writes.
 *
 * A Sonarr or Radarr import fires the app's webhook, which launches a task against the file
 * that was imported. Without this the mtime probe reads that import as a writer that may still
 * have the file open and defers it for the whole 120 s hot window, against the one file whose
 * writer said it had finished. docs/FILE_USE.md "Self-write custody" is the same fix applied
 * to the app's own output.
 *
 * A path is handed over when the launch declared that its caller had finished writing the
 * paths it named, the path is one of those, and the file's mtime is not later than the moment
 * the app recorded the launch. Every fact is on the `jobs` row, in `writer_handover`,
 * `target_paths_json` and `queued_at`, so the worker seeds this from the row it already
 * loaded.
 *
 * The declaration is stamped at launch rather than inferred from the trigger label.
 * Prefix-matching `trigger_source` against a list of Servarr labels makes enrolling a writer a
 * per-integration chore: Bazarr's post-processing hook launches through `POST /api/v1/jobs`
 * with a `trigger_source` of `bazarr`, so every Bazarr-triggered subtitle clean deferred its
 * own target file every time, because Bazarr fires the moment it finishes writing and the file
 * is always about 0 s old. The label was never the safety mechanism either, because
 * `POST /api/v1/jobs` accepts a caller-supplied `triggerSource` and anyone holding a
 * `tasks:run` token could claim `sonarr`. The declaration therefore comes from the endpoint
 * that knows its own contract, a media manager trigger always, and a script trigger and
 * `POST /api/v1/jobs` when the caller named explicit `targetPaths`, and `trigger_source` is
 * a display and filter label.
 *
 * Provenance alone is never enough, which is the discipline the self-write custody applies with
 * its size and mtime fingerprint. There is no fingerprint to compare here, and the ordering of
 * events gives as sharp a test: the writer finishes, setting mtime, and then announces it,
 * setting `queued_at` a moment later. A job may wait minutes in the queue, and anything that
 * writes the file in that time moves mtime past `queued_at`, which revokes the handover and
 * re-engages recency. The declaration covers the bytes that were handed over rather than the
 * path forever, and a file that is still being written moves its mtime continuously and
 * revokes itself.
 *
 * A declaration reaches exactly the paths it names. A launch naming a directory vouches for
 * that directory string and never for the files discovered inside it, such as a sidecar
 * TaskTargetExpander pulled in.
 *
 * It is a DI singleton seeded once per job by {@see \App\Tasks\Execution\TaskWorkerService},
 * the shape {@see \App\Tasks\Execution\TaskRunOptions} and
 * {@see \App\Tasks\Plans\TaskPlanRegistry} use. {@see initializeFromJob()} replaces prior
 * state in full, because one worker drains job after job for hours and a declaration leaking
 * into the next job would exempt a file nobody vouched for.
 *
 * The same record holds the files a run from Edit Subtitles names, when its task writes such a
 * file only while its size and modified time are what the dialog read. That comparison is
 * sharper than the recency rule, because it fails for any write since the person looked at the
 * file, so the probe leaves a planned file to the task, which saves a person's second edit a
 * moment after the first. {@see admitPlannedFiles()} names them once the plan is read, and the
 * next job's {@see initializeFromJob()} forgets them.
 *
 * Never being seeded, on a CLI run, in the web process or in a unit test, means no handover for
 * anything, which is the behavior without this class. So is a job whose row carries no
 * declaration, a path the job did not name, and a `queued_at` that will not parse. Every
 * failure direction defers the file rather than exempting it.
 */
final class WriterHandoverRegistry
{
    /** @var array<string, true> declared paths keyed by {@see PathNormalizer::onDiskKey()} */
    private array $paths = [];

    /** The Unix time the launch was recorded, and 0 when nothing is declared. */
    private int $declaredAt = 0;

    /** @var array<string, true> the files a plan from Edit Subtitles names, keyed by {@see PathNormalizer::onDiskKey()} */
    private array $planned = [];

    /**
     * Seeds the declaration for one job from the facts its `jobs` row carries. It replaces any
     * prior state in full, including with nothing declared, which is what a job without a
     * declaration leaves behind.
     *
     * @param bool         $writerHandover `jobs.writer_handover`, meaning the launch
     *                                     recorded that its caller had finished writing
     *                                     these paths
     * @param list<string> $targetPaths    `jobs.target_paths_json`, as launched
     * @param string       $queuedAt       `jobs.queued_at` (canonical naive UTC)
     */
    public function initializeFromJob(bool $writerHandover, array $targetPaths, string $queuedAt): void
    {
        $this->paths = [];
        $this->declaredAt = 0;
        $this->planned = [];

        if (!$writerHandover) {
            return;
        }

        $declaredAt = DbClock::parse($queuedAt);
        if ($declaredAt === null) {
            return;
        }

        foreach ($targetPaths as $path) {
            if (trim($path) === '') {
                continue;
            }
            $this->paths[PathNormalizer::onDiskKey($path)] = true;
        }

        if ($this->paths === []) {
            return;
        }

        $this->declaredAt = $declaredAt;
    }

    /** Drops the declaration. It is called with the rest of the run environment. */
    public function clear(): void
    {
        $this->paths = [];
        $this->declaredAt = 0;
        $this->planned = [];
    }

    /**
     * Names the files of this run's plan from Edit Subtitles, whose task writes each one only while
     * its size and modified time are what the dialog read.
     *
     * @param list<string> $paths
     */
    public function admitPlannedFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (trim($path) !== '') {
                $this->planned[PathNormalizer::onDiskKey($path)] = true;
            }
        }
    }

    /** Whether this run's plan from Edit Subtitles names `$path`, see {@see admitPlannedFiles()}. */
    public function isPlannedFile(string $path): bool
    {
        return isset($this->planned[PathNormalizer::onDiskKey($path)]);
    }

    /**
     * Whether this run's launch named `$path`, whether or not the bytes still match, which is
     * the question {@see isHandedOver()} answers only after the mtime check.
     *
     * It lets a caller tell the two skip reasons apart: nobody vouched for the file, and
     * someone vouched for it and then something wrote it again. They mean opposite things when
     * a handover appears not to be working, and from outside both look like the same generic
     * mtime skip.
     */
    public function isDeclared(string $path): bool
    {
        if ($this->declaredAt === 0) {
            return false;
        }

        return isset($this->paths[PathNormalizer::onDiskKey($path)]);
    }

    /**
     * Whether `$path`'s recent modification is the handover this run was launched for, meaning
     * a declared path whose bytes no writer has touched since the caller announced it was
     * done.
     *
     * @param int $mtime The file's current mtime, as the caller already stat'ed it.
     */
    public function isHandedOver(string $path, int $mtime): bool
    {
        if (!$this->isDeclared($path)) {
            return false;
        }

        // The write the declaration vouches for happened before the launch was recorded, so
        // a later mtime is a writer the app did not account for and the recency rule goes back
        // in force. The grace absorbs clock skew between the media filesystem's host and this
        // one, which would otherwise reject every handover on a NAS running a second or two
        // ahead, and which is far below any interval in which a competing writer is
        // distinguishable.
        return $mtime <= $this->declaredAt + SettingsRegistry::FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS;
    }
}
