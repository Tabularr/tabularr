<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;

/**
 * Step 2's Clean panel for one request: the run options, the focused subtitle's preview and
 * the result the left column shows for it.
 *
 * The subtitles the panel steps through are those the routing sends to a task, in the left
 * column's order. The focus stays on the posted subtitle while it is one of them, and moves
 * to the first otherwise.
 *
 * @phpstan-import-type CleanPanel from SubtitleCleanPanelPresenter
 * @phpstan-import-type RowResult from SubtitleCleanPanelPresenter
 */
final readonly class SubtitleCleanStep
{
    /** Clean Embedded Subtitles' language list, which a plan naming its tracks replaces. */
    private const array HIDDEN_OPTIONS = ['subtitle_languages'];

    public function __construct(
        private SubtitleStepOptions $options,
        private SubtitleCleanPreviewer $previewer,
        private SubtitleCleanPanelPresenter $presenter,
    ) {}

    /**
     * @param list<string> $excluded the subtitles unchecked on the left
     * @return array{panel: CleanPanel, results: array<string, RowResult>, focus: string}
     */
    public function panel(
        SubtitleApplyRequest $request,
        SubtitleApplyRouting $routing,
        SubtitleInventory    $inventory,
        array                $excluded,
        string               $focus,
        string               $preset,
    ): array {
        $routed = [];
        foreach ($routing->routes as $route) {
            foreach ($route->sourceKeys as $key) {
                $routed[$key] = true;
            }
        }

        $keys = [];
        $kinds = [];
        $choices = [];
        $edits = [];
        foreach ($request->selections as $selection) {
            $source = $inventory->find($selection->key);
            if ($source === null) {
                continue;
            }
            $kinds[$source->origin->value] = $source->origin;
            if (isset($routed[$selection->key]) && !in_array($selection->key, $excluded, true)) {
                $keys[] = $selection->key;
                $choices[$selection->key] = $selection->lineOverrides;
                $edits[$selection->key] = $selection->cueEdits;
            }
        }

        $tasks = [];
        foreach ([SubtitleOrigin::External, SubtitleOrigin::Embedded] as $kind) {
            if (isset($kinds[$kind->value])) {
                $tasks[SubtitleApplyAction::Clean->taskClass($kind)] = $kind;
            }
        }
        $options = $this->options->describe($tasks, $request->options, self::HIDDEN_OPTIONS, $preset);

        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = null;
        foreach ($inventory->videos as $candidate) {
            if ($source !== null && $candidate->videoId === $source->videoId) {
                $video = $candidate;
            }
        }
        $preview = $source === null || $video === null
            ? null
            : $this->previewer->preview($video, $source, $request->options, $choices[$focus] ?? [], $edits[$focus] ?? []);

        $panel = $this->presenter->present($inventory, $keys, $focus, $preview, $options, $choices[$focus] ?? [], $edits[$focus] ?? []);

        return [
            'panel' => $panel,
            'results' => $panel['result'] === null ? [] : [$focus => $panel['result']],
            'focus' => $focus,
        ];
    }
}
