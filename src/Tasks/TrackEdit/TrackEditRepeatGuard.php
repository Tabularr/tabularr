<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditRepeatCheck;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;

/**
 * Keeps a schedule or a trigger from changing a file at every run with presets whose second run
 * would change it again, which {@see TrackEditLaunchPlanner} asks of each file it plans.
 *
 * A plan that changes the file is compiled again on the file as the plan leaves it, through
 * {@see TrackEditSecondRun}. When that second plan still changes the file, the presets never settle
 * on it, so the guard remembers the tracks the first plan leaves in
 * {@see TrackEditLeftStateRepository}, and a later run of the same presets that finds a file with
 * those tracks skips it. So such presets change a file once, which is also what keeps a rule that
 * removes tracks by a value the presets give to a track by its position from taking one more track
 * at each run.
 *
 * Two launches a moment apart are both planned before either runs, so the plan of each file the
 * presets change once carries a {@see TrackEditRepeatCheck}, and the worker asks
 * {@see leftSincePlan()} just before it edits the file.
 */
final readonly class TrackEditRepeatGuard
{
    public function __construct(
        private TrackRecipeV2Compiler $recipeCompiler,
        private LanguageUtils $languageUtils,
        private TrackEditLeftStateRepository $leftStates,
        private TrackSnapshotService $snapshotService,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Whether the presets settle on the file, change it once, or find it as an earlier run of them
     * left it while a second run would change it again, so this run is to skip it. A plan that
     * settles after one run, and one that changes nothing, remembers nothing, and a plan that
     * changes the file once remembers the tracks it leaves.
     *
     * One run ahead is the whole look, so a preset that stops changing a file only after several
     * runs is checked as one that never settles: a rule that removes the second subtitle track
     * changes the file once, and once more only at a run whose next plan finds nothing to change.
     *
     * A read of what was remembered that fails counts as nothing remembered, so the file is changed
     * as it was before Edit Tracks remembered anything.
     *
     * @param string $presetKey The key of the chain of presets, which their recipes make.
     * @param list<TrackRecipeV2> $recipes
     */
    public function look(string $presetKey, array $recipes, TrackFileSnapshot $file, TrackCompilationPreview $preview, int $now, bool $converts = false): TrackEditRepeatLook
    {
        if (!TrackEditSecondRun::changesFile($preview)) {
            return TrackEditRepeatLook::Settles;
        }
        $after = TrackEditSecondRun::fileAfter($file, $preview);
        $second = $this->recipeCompiler->compile($after, $recipes, $this->languageUtils->trackTitleNameMap());
        if (!TrackEditSecondRun::changesFile($second)) {
            return TrackEditRepeatLook::Settles;
        }
        if ($this->wasLeft($presetKey, $file, $now)) {
            return TrackEditRepeatLook::Left;
        }
        $this->leftStates->remember($presetKey, TrackEditSecondRun::stateKeyAsRead($file, $preview, $converts), $now)->log($this->resultHandler, __METHOD__);

        return TrackEditRepeatLook::ChangesOnce;
    }

    /**
     * Whether a run of the presets since the plan left the file's tracks as MediaInfo reads them
     * now, which the worker asks just before it edits a file whose presets never settle. Two
     * launches a moment apart are both planned before either runs, so the second finds the file as
     * the first left it only here. A file whose MediaInfo gives no tracks, and a read that fails,
     * count as not left, so the worker edits the file as its plan says.
     */
    public function leftSincePlan(TrackEditRepeatCheck $check, MediaInfoRecord $record, TrackEditEntry $entry, int $now): bool
    {
        $file = $this->snapshotService->fromMediaInfo($record, $entry->mediaFileId, $entry->path, $entry->container, $check->originalLanguage)->log($this->resultHandler, __METHOD__);

        return $file->isSuccess() && $this->wasLeft($check->presetKey, $file->getValue(), $now);
    }

    private function wasLeft(string $presetKey, TrackFileSnapshot $file, int $now): bool
    {
        $left = $this->leftStates->wasLeft($presetKey, TrackEditSecondRun::stateKey($file), $now)->log($this->resultHandler, __METHOD__);

        return $left->isSuccess() && $left->getValue() === true;
    }
}
