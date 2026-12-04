<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\ConvertSubtitles;

/**
 * Step 2's Convert panel for one request: the target format, the run options, the focused
 * subtitle's preview and the result the left column shows for it.
 *
 * The subtitles the panel steps through are those the routing sends to a task, in the left
 * column's order. The focus stays on the posted subtitle while it is one of them, and moves
 * to the first otherwise. The target format is drawn apart from the other options, and it
 * decides which of them show: the ASS style for SRT to ASS, and the video tasks' options for
 * a conversion to SRT, because no embedded track converts to ASS.
 *
 * @phpstan-import-type ConvertPanel from SubtitleConvertPanelPresenter
 * @phpstan-import-type RowResult from SubtitleConvertPanelPresenter
 */
final readonly class SubtitleConvertStep
{
    /** The video tasks' language list, which a plan naming its tracks replaces. */
    private const array HIDDEN_OPTIONS = ['languages'];

    /** The option the panel draws as its own control. */
    public const string TARGET_OPTION = 'target_format';

    /** The heading Convert Subtitle Files gives its ASS style options. */
    private const string STYLE_HEADING = 'ASS Style';

    /** The embedded formats a video task converts. */
    private const array CONVERTIBLE_TRACKS = [SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt];

    public function __construct(
        private SubtitleStepOptions $options,
        private SubtitleConvertPreviewer $previewer,
        private SubtitleConvertPanelPresenter $presenter,
    ) {}

    /**
     * @param list<string> $excluded the subtitles unchecked on the left
     * @return array{panel: ConvertPanel, results: array<string, RowResult>, focus: string}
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
        $target = self::target($request->options);

        $keys = [];
        $external = [];
        $embedded = [];
        foreach ($request->selections as $selection) {
            $source = $inventory->find($selection->key);
            if ($source === null) {
                continue;
            }
            $taskClass = SubtitleApplyAction::Convert->taskClass($source->origin, $source->format);
            if ($source->isExternal()) {
                $external[$taskClass] = SubtitleOrigin::External;
            } elseif ($target === 'srt' && in_array($source->format, self::CONVERTIBLE_TRACKS, true)) {
                $embedded[$taskClass] = SubtitleOrigin::Embedded;
            }
            if (isset($routed[$selection->key]) && !in_array($selection->key, $excluded, true)) {
                $keys[] = $selection->key;
            }
        }
        $options = $this->options->describe([...$external, ...$embedded], $request->options, self::HIDDEN_OPTIONS, $preset);
        $options['fields'] = array_values(array_filter(
            $options['fields'],
            static fn(array $field): bool => Cast::toString($field['key'] ?? '') !== self::TARGET_OPTION
                && ($target === 'ass' || Cast::toString($field['heading'] ?? '') !== self::STYLE_HEADING),
        ));

        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = null;
        foreach ($inventory->videos as $candidate) {
            if ($source !== null && $candidate->videoId === $source->videoId) {
                $video = $candidate;
            }
        }
        $preview = $source === null || $video === null ? null : $this->previewer->preview($video, $source, $request->options);

        $panel = $this->presenter->present($inventory, $keys, $focus, $preview, $options, $target);

        return [
            'panel' => $panel,
            'results' => $panel['result'] === null ? [] : [$focus => $panel['result']],
            'focus' => $focus,
        ];
    }

    /**
     * The run's target format, as the gates and Convert Subtitle Files read it.
     *
     * @param array<string, mixed> $options
     */
    public static function target(array $options): string
    {
        return strtolower(Cast::toString($options[self::TARGET_OPTION] ?? ConvertSubtitles::DEFAULT_TARGET_FORMAT));
    }
}
