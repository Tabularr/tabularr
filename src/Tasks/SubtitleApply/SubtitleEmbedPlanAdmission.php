<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Files\TempDirectoryNames;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\Tasks\Plans\SubtitleEmbedEntry;
use App\Tasks\Plans\SubtitleEmbedPlan;
use App\Tasks\Plans\TaskPlanRegistry;

/**
 * Decides whether Embed Subtitles embeds into a video of the current job, and which files.
 *
 * A job without a {@see SubtitleEmbedPlan} embeds the files the task finds beside the video,
 * so a Task Picker run behaves as it always has. A plan run admits only a video the plan
 * names while the video and every planned file keep the size and time step 2 read, and it
 * embeds those files and no other.
 */
final readonly class SubtitleEmbedPlanAdmission
{
    public function __construct(
        private TaskPlanRegistry       $registry,
        private ExternalSubtitleReader $reader,
    ) {}

    /** Whether the current job carries a subtitle embed plan. */
    public function isPlanRun(): bool
    {
        return $this->registry->getPlan() instanceof SubtitleEmbedPlan;
    }

    /**
     * Why the task may not embed into this video, or null when it may go on. The video and
     * each planned file are compared with their fingerprints before anything reads them.
     */
    public function refusal(string $realPath): ?PlanRefusal
    {
        if (!$this->isPlanRun()) {
            return null;
        }
        $entry = $this->entry($realPath);
        if ($entry === null) {
            return PlanRefusal::NotPlanned;
        }

        $checks = [[$realPath, $entry->fingerprint()]];
        foreach ($entry->files as $file) {
            $checks[] = [$file->path, $file->fingerprint()];
        }
        foreach ($checks as [$path, $approved]) {
            clearstatcache(true, $path);
            $live = $this->reader->fingerprint($path);
            if ($live->isFailure()) {
                return PlanRefusal::Unreadable;
            }
            if (!$live->getValue()->equals($approved)) {
                return PlanRefusal::Changed;
            }
        }

        return null;
    }

    /** Whether the plan keeps this video's container in a run that converts other videos to MKV. */
    public function keepsContainer(string $realPath): bool
    {
        return $this->isPlanRun() && $this->entry($realPath)?->keepsContainer === true;
    }

    /**
     * The files the plan embeds into this video, in the shape the task's sidecar scan
     * returns, or null outside a plan run.
     *
     * @return list<array{path: string, extension: string, language: string, forced: bool, hearing: bool}>|null
     */
    public function sidecars(string $realPath): ?array
    {
        $entry = $this->isPlanRun() ? $this->entry($realPath) : null;
        if ($entry === null) {
            return null;
        }

        $sidecars = [];
        foreach ($entry->files as $file) {
            $sidecars[] = [
                'path' => $file->path,
                'extension' => strtolower(TempDirectoryNames::extensionOf($file->path)),
                'language' => $file->language,
                'forced' => $file->forced,
                'hearing' => $file->hearingImpaired,
            ];
        }

        return $sidecars;
    }

    private function entry(string $realPath): ?SubtitleEmbedEntry
    {
        $entry = $this->registry->entryForPath($realPath);

        return $entry instanceof SubtitleEmbedEntry ? $entry : null;
    }
}
