<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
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
 */
final readonly class TrackEditRepeatGuard
{
    public function __construct(
        private TrackRecipeV2Compiler $recipeCompiler,
        private LanguageUtils $languageUtils,
        private TrackEditLeftStateRepository $leftStates,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Whether the file has tracks an earlier run of these presets left while a second run would
     * change them again, so this run is to skip it. A plan that settles after one run, and one
     * that changes nothing, remembers nothing.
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
    public function leftUnsettled(string $presetKey, array $recipes, TrackFileSnapshot $file, TrackCompilationPreview $preview, int $now): bool
    {
        if (!TrackEditSecondRun::changesFile($preview)) {
            return false;
        }
        $after = TrackEditSecondRun::fileAfter($file, $preview);
        $second = $this->recipeCompiler->compile($after, $recipes, $this->languageUtils->trackTitleNameMap());
        if (!TrackEditSecondRun::changesFile($second)) {
            return false;
        }
        $left = $this->leftStates->wasLeft($presetKey, TrackEditSecondRun::stateKey($file), $now)->log($this->resultHandler, __METHOD__);
        if ($left->isSuccess() && $left->getValue() === true) {
            return true;
        }
        $this->leftStates->remember($presetKey, TrackEditSecondRun::stateKeyAsRead($file, $preview), $now)->log($this->resultHandler, __METHOD__);

        return false;
    }
}
