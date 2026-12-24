<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\TrackRecipeRemoval;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\TaskPresetMenuOption;
use App\Web\Security\CsrfService;
use App\Web\Services\TrackEditor\TrackHandEdits;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use App\Web\Services\TrackEditor\TrackPresetResultService;
use App\Web\Services\TrackEditor\TrackPresetSampleFiles;
use App\Web\Services\TrackEditor\TrackPresetSuggestions;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackPresetWarnings;
use App\Web\Services\TrackEditor\TrackRecipeSummary;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\Templating\ViewRenderer;

/**
 * The Tracks Preset Builder: its form, the edits that redraw a section, and creating,
 * renaming, duplicating, importing and deleting Edit Tracks presets, its templates among what it
 * imports.
 *
 * The builder posts its form with field names that mirror the recipe, and
 * {@see TrackPresetFormMapper} reads it, so the form and the stored recipe cannot drift.
 *
 * @phpstan-import-type FormState from TrackPresetFormMapper
 * @phpstan-import-type ResultView from \App\Web\Services\TrackEditor\TrackPresetResultPresenter
 */
final class TrackPresetController
{
    private const string VIEW_DIR = 'partials/track-preset-builder/';

    /** The most files of Edit Tracks the result panel lists. */
    private const int MAX_SAMPLE_FILES = 500;

    public function __construct(
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TrackRecipeV2Parser   $trackRecipeParser,
        private readonly TrackPresetSuggestions $suggestions,
        private readonly CsrfService           $csrfService,
        private readonly ResultHandler         $resultHandler,
        private readonly ViewRenderer          $viewRenderer,
        private readonly LoggerInterface       $logger,
        private readonly TrackPresetResultService $resultService,
        private readonly TrackPresetSampleFiles   $sampleFiles,
        private readonly TaskRegistry $taskRegistry,
        private readonly TrackPresetTemplates     $templates,
    ) {}

    /**
     * The builder as a dialog, opened with a GET on its own or a POST from Edit Tracks, which
     * sends the files it lists and its hand edits in the body, because the hand edits of a few
     * hundred files make an address longer than the server reads.
     */
    public function builder(Request $request): Response
    {
        $presetId = $request->getIntInput('preset_id', 0);
        $preset = null;
        if ($presetId > 0) {
            $result = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return Response::html(InlineStatus::error('Preset not found.'), 404);
            }
            $preset = $result->getValue();
            if ($preset->taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
                $this->logger->notice("Preset $presetId is not an Edit Tracks preset.", LogCategory::forClass(self::class));
                return Response::html(InlineStatus::error(NameMark::fromStars('This is not an *Edit Tracks* preset.')), 400);
            }
        }

        $options = $preset instanceof TaskPreset ? $preset->options : [];
        $recipe = TrackRecipeCodec::objectOrNull($options['track_recipe'] ?? null) ?? TrackRecipeCodec::emptyRecipe();

        return Response::html($this->renderBuilder(
            $preset,
            TrackPresetFormMapper::state($recipe),
            $preset instanceof TaskPreset ? $preset->presetName : '',
            $request->getBoolInput('standalone'),
            $request->getStringInput('file_ids'),
            $preset instanceof TaskPreset ? $preset->description ?? '' : '',
            $request->getStringInput('hand_edits'),
            TrackEditConversion::isOn($options),
        ));
    }

    /**
     * Opens the builder on a recipe that is not saved: an exported preset, or one Edit Tracks
     * applies.
     *
     * The body carries the `recipe`, which the parser validates, and the `name` of a new
     * preset or the `preset_id` of the saved one the recipe is an edit of. Each custom rule of
     * a new preset gets a new id, as a duplicate does. A recipe the parser refuses is a 400
     * with the reason.
     */
    public function import(Request $request): Response
    {
        // The body is measured before any field is read, because reading one decodes the whole
        // body, and the preset is then measured alone, as the dialog measured the file, because
        // the body also carries the ids of the files Edit Tracks has open.
        if ($request->bodyBytes() > ImportLimit::MOST_REQUEST_BYTES) {
            return $this->error((string) ImportLimit::refusal($request->bodyBytes(), 'tracks preset'), 413);
        }
        $tooLarge = ImportLimit::refusal(self::presetBytes($request), 'tracks preset');
        if ($tooLarge !== null) {
            return $this->error($tooLarge, 413);
        }
        $recipe = TrackRecipeCodec::objectOrNull($request->getBodyParam('recipe'));
        if ($recipe === null) {
            return $this->error('This file holds no tracks preset.', 400);
        }
        $parsed = $this->trackRecipeParser->parse($recipe)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $this->error(ReaderMessage::of($parsed), 400);
        }

        $presetId = $request->getIntInput('preset_id', 0);
        $stored = $presetId > 0 ? $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__) : null;
        if ($stored !== null && ($stored->isFailure() || $stored->getValue()->taskKey !== $this->taskRegistry->keyFor(EditTracks::class))) {
            return $this->error(NameMark::fromStars('*Edit Tracks* preset not found.'), 404);
        }
        $preset = $stored?->getValue();
        $canonical = $parsed->getValue()->toArray();
        $name = VisibleText::clean($request->getStringInput('name'));
        $sized = TrackRecipeCodec::withinLimits($name, $canonical)->log($this->resultHandler, __METHOD__);
        if ($sized->isFailure()) {
            return $this->error(ReaderMessage::of($sized), 400);
        }
        $description = VisibleText::clean($request->getStringInput('description'));
        $tooLong = PresetLimits::descriptionTooLong($description);
        if ($tooLong !== null) {
            return $this->error($tooLong, 400);
        }

        return Response::html($this->renderBuilder(
            $preset,
            TrackPresetFormMapper::state($preset === null ? TrackRecipeCodec::regenerateRuleIds($canonical) : $canonical),
            $preset === null ? $name : $preset->presetName,
            $request->getBoolInput('standalone'),
            $request->getStringInput('file_ids'),
            $preset === null || $description !== '' ? $description : $preset->description ?? '',
            $request->getStringInput('hand_edits'),
            $preset !== null && TrackEditConversion::isOn($preset->options),
        ));
    }

    /**
     * The builder Edit Tracks had open when its tab was reloaded: the posted form as it stood,
     * with the name and the id of the preset it edits. Nothing is validated, because an
     * unfinished setting comes back unfinished. A preset deleted meanwhile opens as a new one.
     */
    public function reopen(Request $request): Response
    {
        $presetId = $request->getIntInput('_preset_id', 0);
        $stored = $presetId > 0 ? $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__) : null;
        $preset = $stored !== null && $stored->isSuccess() ? $stored->getValue() : null;
        if ($preset instanceof TaskPreset && $preset->taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
            $preset = null;
        }

        return Response::html($this->renderBuilder(
            $preset,
            TrackPresetFormMapper::state($request->getBodyParams()),
            VisibleText::clean($request->getStringInput('_name')),
            false,
            $request->getStringInput('_file_ids'),
            VisibleText::clean($request->getStringInput('_description')),
            $request->getStringInput('_hand_edits'),
            TrackEditConversion::isOn($request->getBodyParams()),
        ));
    }

    /**
     * The builder on a form state, as a dialog. Opened from Edit Tracks, it is not standalone,
     * its result panel lists the files `$fileIds` names, and it shows the hand edits
     * `$handEdits` holds, as TrackHandEdits reads them.
     *
     * @param array<string, mixed> $state
     * @phpstan-param FormState $state
     */
    private function renderBuilder(?TaskPreset $preset, array $state, string $name, bool $standalone, string $fileIds, string $description, string $handEdits = '', bool $convertsToMkv = false): string
    {
        $sampleFiles = $standalone ? [] : $this->sampleFiles->files($this->fileIds($fileIds));
        $sampleFile = $standalone ? $this->sampleFiles->remembered() : ($sampleFiles[0] ?? null);
        $html = $this->viewRenderer->render(self::VIEW_DIR . 'builder.php', [
            'preset'          => $preset,
            'presetName'      => $name,
            'presetDescription' => $description,
            'descriptionLength' => PresetLimits::DESCRIPTION_LENGTH,
            'removesTracks'   => TrackRecipeRemoval::removesTracks(TrackPresetFormMapper::toRecipe($state)),
            'nameLength'      => PresetLimits::NAME_LENGTH,
            'sampleFiles'     => $sampleFiles,
            'sampleFile'      => $sampleFile,
            'state'           => $state,
            'counts'          => TrackPresetFormMapper::changedCounts($state),
            'warnings'        => TrackPresetWarnings::of($state),
            'languageNames'   => $this->suggestions->languageNames(),
            'languageEntries' => $this->suggestions->languageEntries(),
            'suggestions'     => $this->suggestions->library(),
            'presetOptions'   => $this->presetOptions(),
            'csrfToken'       => $this->csrfService->ensureSessionToken(),
            'standalone'      => $standalone,
            'handEdits'       => $standalone ? '' : $handEdits,
            'convertsToMkv'   => $convertsToMkv,
        ] + $this->resultData(TrackPresetFormMapper::toRecipe($state), $sampleFile['id'] ?? 0, $standalone ? '' : $handEdits));

        return '<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>'
            . '<div class="modal-content modal-size--builder modal-size--tall tpb-dialog" role="dialog" aria-modal="true" aria-labelledby="track-preset-builder-title">'
            . $html . '</div></div>';
    }

    /**
     * Redraws what a change to the form changes.
     *
     * Every response carries the menu badges, the warnings, and the result panel's body out of band. A
     * structural edit, such as adding a sort rule or a custom rule condition, names its
     * section in `_section` and gets that section back. A move reads the place it moves the
     * item to from `_to`. A picked sample file in `_pick_sample` is remembered and redraws
     * the file picker. While the Templates view shows, `_template` names the template the
     * result panel compiles in place of the form, in the language `_template_language` names,
     * and its settings come back in words.
     */
    public function form(Request $request): Response
    {
        $body = $request->getBodyParams();
        $state = TrackPresetFormMapper::state($body);
        $edit = $request->getStringInput('_edit');
        if ($edit !== '') {
            $state = TrackPresetFormMapper::applyEdit(
                $state,
                $edit,
                $request->getStringInput('_target'),
                $request->getIntInput('_index', -1),
                $request->getIntInput('_to', -1),
            );
        }
        $data = [
            'state'         => $state,
            'languageNames' => $this->suggestions->languageNames(),
            'counts'        => TrackPresetFormMapper::changedCounts($state),
            'warnings'      => TrackPresetWarnings::of($state),
            'focus'         => $request->getStringInput('_focus'),
            'removesTracks' => TrackRecipeRemoval::removesTracks(TrackPresetFormMapper::toRecipe($state)),
        ];
        $section = $request->getStringInput('_section');
        $html = match (true) {
            in_array($section, TrackPresetFormMapper::KINDS, true) => $this->viewRenderer->render(self::VIEW_DIR . '_section.php', $data + ['kind' => $section]),
            $section === 'custom' => $this->viewRenderer->render(self::VIEW_DIR . '_custom-rules.php', $data),
            default => '',
        };
        $html .= $this->viewRenderer->render(self::VIEW_DIR . '_counts.php', $data);
        $html .= $this->viewRenderer->render(self::VIEW_DIR . '_removal.php', ['removalOob' => true] + $data);
        foreach (array_keys($data['warnings']) as $place) {
            // A section that comes back carries its own.
            if (explode('-', $place)[0] !== $section) {
                $html .= $this->viewRenderer->render(self::VIEW_DIR . '_warnings.php', ['warningsKey' => $place, 'warningsOob' => true] + $data);
            }
        }

        $sampleId = $request->getIntInput('_sample_file_id', 0);
        $pickId = $request->getIntInput('_pick_sample', 0);
        $picked = $pickId > 0 ? $this->sampleFiles->remember($pickId) : null;
        if ($picked !== null) {
            $sampleId = $picked['id'];
            $html .= $this->viewRenderer->render(self::VIEW_DIR . '_result-file.php', [
                'standalone' => true,
                'sampleFile' => $picked,
                'resultOob'  => true,
            ]);
        }
        $recipe = TrackPresetFormMapper::toRecipe($state);
        $template = $this->postedTemplate($request);
        if ($template !== null) {
            $recipe = $template['recipe'];
            $html .= $this->viewRenderer->render(self::VIEW_DIR . '_template-settings.php', [
                'sections'     => TrackRecipeSummary::of(TrackPresetFormMapper::state($recipe), $this->suggestions->languageNames()),
                'templatesOob' => true,
            ]);
        }
        $html .= $this->viewRenderer->render(
            self::VIEW_DIR . '_result-body.php',
            ['resultOob' => true] + $this->resultData($recipe, $sampleId, $request->getStringInput('_hand_edits')),
        );

        return Response::html($html);
    }

    /**
     * The template the Templates view shows, or null outside that view.
     *
     * @return array{recipe: array<string, mixed>, ...}|null
     */
    private function postedTemplate(Request $request): ?array
    {
        $id = trim($request->getStringInput('_template'));
        if ($id === '') {
            return null;
        }
        $found = $this->templates->find($id, $request->getStringInput('_template_language'))->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : null;
    }

    /** The shipped track templates, written for the language `language` names. */
    public function templates(Request $request): Response
    {
        $listed = $this->templates->all($request->getStringQuery('language', TrackTemplateLanguage::CODE))->log($this->resultHandler, __METHOD__);

        return $listed->isFailure()
            ? $this->error(ReaderMessage::of($listed), 500)
            : Response::json(['ok' => true, 'data' => ['templates' => $listed->getValue()]]);
    }

    /**
     * The bytes of the preset an import carries: its name, its description, and its recipe, as
     * compact JSON. The dialog sends the file it read with its whitespace taken out, so a file the
     * dialog took at the limit measures at most that here.
     */
    private static function presetBytes(Request $request): int
    {
        $json = Json::encodeValue([
            'name' => $request->getBodyParam('name'),
            'description' => $request->getBodyParam('description'),
            'recipe' => $request->getBodyParam('recipe'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === null ? $request->bodyBytes() : ImportLimit::bytesOf($json);
    }

    /** Saves the template `template` names as a new preset. */
    public function importTemplate(Request $request): Response
    {
        $imported = $this->templates->import(trim($request->getStringInput('template')), $request->getStringInput('language'))
            ->log($this->resultHandler, __METHOD__);
        if ($imported->isFailure()) {
            return $this->error(ReaderMessage::of($imported), match (true) {
                $imported->isFileNotFoundFailure() => 404,
                $imported->isInvalidArgumentFailure() => 400,
                default => 500,
            });
        }

        return Response::json(['ok' => true, 'data' => $imported->getValue()], 201);
    }

    /** The library search of the result panel's sample file picker. */
    public function sampleFiles(Request $request): Response
    {
        $query = trim($request->getStringQuery('q'));

        return Response::html($this->viewRenderer->render(self::VIEW_DIR . '_sample-hits.php', [
            'hits'  => $this->sampleFiles->search($query),
            'query' => $query,
        ]));
    }

    /**
     * The recipe the posted form describes, validated, for Apply to These Tracks, and whether
     * it equals the saved preset `_preset_id` names. Nothing is saved.
     */
    public function recipe(Request $request): Response
    {
        $parsed = $this->trackRecipeParser
            ->parse(TrackPresetFormMapper::toRecipe(TrackPresetFormMapper::state($request->getBodyParams())))
            ->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $this->error(ReaderMessage::of($parsed), 400);
        }

        $recipe = $parsed->getValue()->toArray();

        return Response::json(['ok' => true, 'data' => [
            'recipe' => $recipe,
            'removes_tracks' => TrackRecipeRemoval::removesTracks($recipe),
            'matches_saved' => $this->savedRecipe($request->getIntInput('_preset_id', 0)) === $recipe,
        ]]);
    }

    /**
     * The saved recipe of an Edit Tracks preset in its canonical form, or null when there is
     * none.
     *
     * @return array<string, mixed>|null
     */
    private function savedRecipe(int $presetId): ?array
    {
        $preset = $presetId > 0 ? $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__) : null;
        if ($preset === null || $preset->isFailure()) {
            return null;
        }
        $recipe = TrackRecipeCodec::objectOrNull($preset->getValue()->options['track_recipe'] ?? null) ?? TrackRecipeCodec::emptyRecipe();
        $parsed = $this->trackRecipeParser->parse($recipe)->log($this->resultHandler, __METHOD__);

        return $parsed->isSuccess() ? $parsed->getValue()->toArray() : null;
    }

    public function create(Request $request): Response
    {
        $name = $this->postedName($request);
        if ($name instanceof Response) {
            return $name;
        }
        $description = $this->postedDescription($request, '');
        if ($description instanceof Response) {
            return $description;
        }
        $validated = $this->validatedOptions($request, $name, []);
        if ($validated instanceof Response) {
            return $validated;
        }
        $created = $this->taskPresetRepository->createPreset($name, $this->taskRegistry->keyFor(EditTracks::class), $description, $validated)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $this->error(ReaderMessage::of($created), $created->isInvalidArgumentFailure() ? 400 : 500);
        }
        return Response::json(['ok' => true, 'data' => ['preset_id' => $created->getValue(), 'preset_name' => $name, 'description' => $description, 'removes_tracks' => self::removes($validated)]], 201);
    }

    /** Saves the posted form over a preset, keeping the options the builder does not show. */
    public function update(Request $request): Response
    {
        $preset = $this->editTracksPreset($request);
        if ($preset instanceof Response) {
            return $preset;
        }
        $name = $this->postedName($request);
        if ($name instanceof Response) {
            return $name;
        }
        $description = $this->postedDescription($request, $preset->description ?? '');
        if ($description instanceof Response) {
            return $description;
        }
        $validated = $this->validatedOptions($request, $name, $preset->options);
        if ($validated instanceof Response) {
            return $validated;
        }
        return $this->save($preset, $name, $validated, $description);
    }

    /** Renames a preset and leaves its settings as they are stored. */
    public function rename(Request $request): Response
    {
        $preset = $this->editTracksPreset($request);
        if ($preset instanceof Response) {
            return $preset;
        }
        $name = $this->postedName($request);
        if ($name instanceof Response) {
            return $name;
        }
        return $this->save($preset, $name, $preset->options, $preset->description ?? '');
    }

    public function delete(Request $request): Response
    {
        $preset = $this->editTracksPreset($request);
        if ($preset instanceof Response) {
            return $preset;
        }
        $deleted = $this->taskPresetRepository->deletePreset($preset->id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailureOrNoOp()) {
            return $this->error(ReaderMessage::of($deleted), 400);
        }
        return Response::json(['ok' => true]);
    }

    public function duplicate(Request $request): Response
    {
        $source = $this->editTracksPreset($request);
        if ($source instanceof Response) {
            return $source;
        }
        $options = $source->options;
        $recipe = TrackRecipeCodec::objectOrNull($options['track_recipe'] ?? null) ?? TrackRecipeCodec::emptyRecipe();
        $options['track_recipe'] = TrackRecipeCodec::regenerateRuleIds($recipe);
        $validated = TrackRecipeCodec::normalizeOptions($options, $this->trackRecipeParser)
            ->log($this->resultHandler, __METHOD__);
        if ($validated->isFailure()) {
            return $this->error(ReaderMessage::of($validated), 400);
        }
        $name = $this->taskPresetRepository->copyName($source->presetName, $source->taskKey)->log($this->resultHandler, __METHOD__);
        if ($name->isFailure()) {
            return $this->error(ReaderMessage::of($name), 500);
        }
        $created = $this->taskPresetRepository->createPreset(
            $name->getValue(),
            $this->taskRegistry->keyFor(EditTracks::class),
            $source->description ?? '',
            $validated->getValue(),
        )->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $this->error(ReaderMessage::of($created), $created->isInvalidArgumentFailure() ? 400 : 500);
        }
        return Response::json(['ok' => true, 'data' => ['preset_id' => $created->getValue(), 'preset_name' => $name->getValue(), 'removes_tracks' => self::removes($validated->getValue())]], 201);
    }

    /** The Edit Tracks preset the route names, or the error response that refuses it. */
    private function editTracksPreset(Request $request): TaskPreset|Response
    {
        $presetId = $request->getRouteId();
        if ($presetId === null) {
            return $this->error('A preset ID is required.', 400);
        }
        $preset = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
        if ($preset->isFailure() || $preset->getValue()->taskKey !== $this->taskRegistry->keyFor(EditTracks::class)) {
            return $this->error(NameMark::fromStars('*Edit Tracks* preset not found.'), 404);
        }
        return $preset->getValue();
    }

    /**
     * The preset options with the posted form's recipe, validated, or the error response.
     *
     * @param array<string, mixed> $existing
     * @return array<string, mixed>|Response
     */
    private function validatedOptions(Request $request, string $name, array $existing): array|Response
    {
        $options = $existing;
        $posted = $request->getBodyParams();
        $options['track_recipe'] = TrackPresetFormMapper::toRecipe(TrackPresetFormMapper::state($posted));
        if (array_key_exists(TrackEditConversion::OPTION, $posted)) {
            $options[TrackEditConversion::OPTION] = TrackEditConversion::isOn($posted);
        }
        $validated = TrackRecipeCodec::normalizeOptions($options, $this->trackRecipeParser)
            ->log($this->resultHandler, __METHOD__);
        if ($validated->isFailure()) {
            return $this->error(ReaderMessage::of($validated), 400);
        }
        $sized = TrackRecipeCodec::withinLimits($name, $validated->getValue())->log($this->resultHandler, __METHOD__);

        return $sized->isFailure() ? $this->error(ReaderMessage::of($sized), 400) : $validated->getValue();
    }

    /** The posted preset name without characters that do not show, or the error response. */
    private function postedName(Request $request): string|Response
    {
        $name = VisibleText::clean($request->getStringInput('preset_name'));
        if ($name === '') {
            return $this->error('Enter a preset name.', 400);
        }
        $sized = TrackRecipeCodec::withinLimits($name, [])->log($this->resultHandler, __METHOD__);

        return $sized->isFailure() ? $this->error(ReaderMessage::of($sized), 400) : $name;
    }

    /**
     * The posted description without characters that do not show, the stored one when the form
     * posts no Description field, or the error response for one past the limit.
     */
    private function postedDescription(Request $request, string $stored): string|Response
    {
        $posted = $request->getInputParam('preset_description');
        $description = $posted === null ? $stored : VisibleText::clean(Cast::toString($posted));
        $tooLong = PresetLimits::descriptionTooLong($description);

        return $tooLong === null ? $description : $this->error($tooLong, 400);
    }

    /** @param array<string, mixed> $options the options of a preset */
    private static function removes(array $options): bool
    {
        return TrackRecipeRemoval::removesTracks($options['track_recipe'] ?? null);
    }

    /** @param array<string, mixed> $options */
    private function save(TaskPreset $preset, string $name, array $options, string $description): Response
    {
        $saved = $this->taskPresetRepository->updatePreset($preset->id, [
            'preset_name' => $name,
            'task_key'     => $this->taskRegistry->keyFor(EditTracks::class),
            'description' => $description,
            'options'     => $options,
        ])->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->error(ReaderMessage::of($saved), $saved->isInvalidArgumentFailure() ? 400 : 500);
        }
        return Response::json(['ok' => true, 'data' => ['preset_id' => $preset->id, 'preset_name' => $name, 'description' => $description, 'removes_tracks' => self::removes($options)]]);
    }

    /**
     * The result panel's body for a recipe on one file, with the hand edits Edit Tracks holds
     * for it, or the reason it cannot show one.
     *
     * @param array<string, mixed> $recipe
     * @param string $handEdits the hand edits Edit Tracks posted, as TrackHandEdits reads them
     * @return array{result: ResultView|null, resultError: string}
     */
    private function resultData(array $recipe, int $mediaFileId, string $handEdits = ''): array
    {
        if ($mediaFileId < 1) {
            return ['result' => null, 'resultError' => ''];
        }
        $result = $this->resultService->result($recipe, $mediaFileId, TrackHandEdits::forFile($handEdits, $mediaFileId))->log($this->resultHandler, __METHOD__);

        return $result->isSuccess()
            ? ['result' => $result->getValue(), 'resultError' => '']
            : ['result' => null, 'resultError' => ReaderMessage::of($result)];
    }

    /**
     * The ids of the files Edit Tracks shows, from a comma-separated list. It holds each file a
     * person has open there, which can be hundreds of thousands, and is read only as far as the
     * samples need.
     *
     * @return list<int>
     */
    private function fileIds(string $list): array
    {
        $ids = [];
        foreach (explode(',', $list) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[$id] = $id;
            }
            if (count($ids) >= self::MAX_SAMPLE_FILES) {
                break;
            }
        }

        return array_values($ids);
    }

    /** @return list<array<string, string>> */
    private function presetOptions(): array
    {
        $options = [['value' => '0', 'label' => 'New Preset']];
        $presets = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $options;
        }
        foreach ($presets->getValue() as $candidate) {
            if ($candidate->taskKey === $this->taskRegistry->keyFor(EditTracks::class)) {
                $options[] = TaskPresetMenuOption::of($candidate);
            }
        }
        return $options;
    }

    private function error(string $message, int $status): Response
    {
        $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, $message, LogCategory::forClass(self::class));
        return Response::json(['ok' => false, 'error' => $message], $status);
    }
}
