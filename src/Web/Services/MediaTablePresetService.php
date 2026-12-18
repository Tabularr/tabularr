<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * Column / filter / style preset CRUD, import/export, and built-in templates
 * for the Media Table.
 *
 * Split out of MediaTableService, which retains table/pagination/filter and
 * page-state orchestration. Column and filter presets live in
 * {@see UiPresetRepository}; style presets in {@see StylePresetRepository}
 * (which owns its own cross-worker cache); built-in templates in
 * {@see PresetTemplateRepository}.
 *
 * @phpstan-import-type PresetFileArray from PresetFile
 */
class MediaTablePresetService
{
    public function __construct(
        private readonly UiPresetRepository       $uiPresetRepository,
        private readonly StylePresetRepository    $stylePresetRepository,
        private readonly PresetTemplateRepository $presetTemplateRepository,
        private readonly PresetFileReader         $presetFileReader,
        private readonly ReferenceDirectory       $references,
        private readonly FilterValueChoicesReader $valueChoices,
        private readonly PresetSources            $sources,
        private readonly TemplateCopyFollow       $templateCopies,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly LibraryRegistry          $libraryRegistry,
    ) {}

    // -------------------------------------------------------------------------
    // Column preset CRUD
    // -------------------------------------------------------------------------

    /** @return Result<array<mixed>> */
    public function saveColumnPreset(Request $request): Result
    {
        $name = trim($request->getStringInput('name'));
        $columnsRaw = $request->getStringInput('columns');
        $columnsJson = trim($request->getStringInput('columns_json'));
        $columns = [];
        if ($columnsJson !== '') {
            // Columns that cannot be read never reach the save, as a filter's or a style's cannot,
            // because the save would then store the comma-separated list in their place.
            $decoded = RequestJson::decodeValue($columnsJson, $jsonError);
            if (!is_array($decoded)) {
                return Result::invalidArgumentFailure('The columns could not be read.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<int, array<string, string>> $columns */
            $columns = $decoded;
        }

        if ($columns === []) {
            // The `columns` input is a bare comma-separated key list. Widen each key into the
            // ['key' => …] shape saveColumnPreset() actually declares, here at the boundary,
            // rather than passing a list of strings behind a `@var` that claims otherwise.
            // normalizePresetColumns() does have an is_string() branch that accepted them,
            // but no signature in the chain ever admitted to the string form.
            $columns = array_map(
                static fn(string $key): array => ['key' => $key],
                array_values(array_filter(
                    array_map('trim', explode(',', $columnsRaw)),
                    static fn(string $value): bool => $value !== '',
                )),
            );
        }

        $this->logger->debug('Parsed columns: ' . Json::encodeDisplayValue(array_column($columns, 'key')), LogChannel::COLUMN_PRESET_SAVE);

        $presetId = trim($request->getStringInput('preset_id'));
        if ($presetId === '') {
            $presetId = null;
        }

        $this->logger->debug('Calling repository: name=' . Json::encodeDisplayValue($name) . ' presetId=' . Json::encodeDisplayValue($presetId) . ' columnCount=' . count($columns), LogChannel::COLUMN_PRESET_SAVE);

        $saveResult = $this->uiPresetRepository->saveColumnPreset($name, $columns, $presetId, $this->sources->ofSave('column', $request, $presetId), self::postedDescription($request))->log($this->resultHandler, __METHOD__);
        if ($saveResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($saveResult))->withCause($saveResult);
        }
        $this->noteTemplateCopy('column', $request, $presetId, $saveResult);

        /** @var array<mixed> $saved */
        $saved = $saveResult->getValue();
        return Result::successWithArray($saved, 'Saved column preset "' . LogText::name($name) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */
    public function duplicateColumnPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->duplicateColumnPreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function deleteColumnPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->deleteColumnPreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function setColumnPresetHidden(string $presetId, bool $hidden): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->setColumnPresetHidden($presetId, $hidden)->log($this->resultHandler, __METHOD__);
    }

    // -------------------------------------------------------------------------
    // Filter preset CRUD
    // -------------------------------------------------------------------------

    /** @return Result<mixed> */
    public function saveFilterPreset(Request $request): Result
    {
        $name = trim($request->getStringInput('name'));
        $rulesJson = trim($request->getStringInput('rules_json'));
        $rules = [];
        if ($rulesJson !== '') {
            $decoded = RequestJson::decodeValue($rulesJson, $jsonError);
            if (!is_array($decoded)) {
                return Result::invalidArgumentFailure('The filter rules could not be read.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<string, mixed> $rules */
            $rules = $decoded;
        }
        $presetId = trim($request->getStringInput('preset_id'));
        if ($presetId === '') {
            $presetId = null;
        }

        $additionalFiles = AdditionalFiles::fromRequestValue($request->getStringInput('additional_files'));

        $saved = $this->uiPresetRepository->saveFilterPreset($name, $rules, $presetId, $additionalFiles, $this->valueChoices->read(), $this->sources->ofSave('filter', $request, $presetId), self::postedDescription($request))
            ->log($this->resultHandler, __METHOD__);
        $this->noteTemplateCopy('filter', $request, $presetId, $saved);

        return $saved;
    }

    /** @return Result<array<mixed>> */
    public function duplicateFilterPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->duplicateFilterPreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function deleteFilterPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->deleteFilterPreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function setFilterPresetHidden(string $presetId, bool $hidden): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->setFilterPresetHidden($presetId, $hidden)->log($this->resultHandler, __METHOD__);
    }

    // -------------------------------------------------------------------------
    // Style preset CRUD
    // -------------------------------------------------------------------------

    /** @return Result<mixed> */
    public function saveStylePreset(Request $request): Result
    {
        $name = trim($request->getStringInput('name'));
        $configJson = trim($request->getStringInput('config_json'));
        $configData = [];
        if ($configJson !== '') {
            $decoded = RequestJson::decodeValue($configJson, $jsonError);
            if (!is_array($decoded)) {
                return Result::invalidArgumentFailure('The styles could not be read.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<string, mixed> $configData */
            $configData = $decoded;
        }
        $presetId = trim($request->getStringInput('preset_id'));
        if ($presetId === '') {
            $presetId = null;
        }

        $saved = $this->stylePresetRepository->saveStylePreset($name, $configData, $presetId, $this->valueChoices->read(), $this->sources->ofSave('style', $request, $presetId), self::postedDescription($request))
            ->log($this->resultHandler, __METHOD__);
        $this->noteTemplateCopy('style', $request, $presetId, $saved);

        return $saved;
    }

    /** @return Result<array<mixed>> */
    public function duplicateStylePreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->stylePresetRepository->duplicateStylePreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function deleteStylePreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->stylePresetRepository->deleteStylePreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function setStylePresetHidden(string $presetId, bool $hidden): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->stylePresetRepository->setStylePresetHidden($presetId, $hidden)->log($this->resultHandler, __METHOD__);
    }

    // -------------------------------------------------------------------------
    // Rename preset CRUD (bulk-rename dialog)
    // -------------------------------------------------------------------------

    /** @return Result<array<mixed>> */
    public function saveRenamePreset(Request $request): Result
    {
        $name = trim($request->getStringInput('name'));
        $rulesJson = trim($request->getStringInput('rules_json'));
        $rules = [];
        if ($rulesJson !== '') {
            $decoded = RequestJson::decodeValue($rulesJson, $jsonError);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $rules */
                $rules = $decoded;
            }
        }
        $presetId = trim($request->getStringInput('preset_id'));
        if ($presetId === '') {
            $presetId = null;
        }
        $mode = trim($request->getStringInput('mode', 'current_name'));
        $template = $request->getStringInput('template', '');
        return $this->uiPresetRepository->saveRenamePreset($name, $rules, $presetId, $mode, $template, self::postedDescription($request))
            ->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */
    public function deleteRenamePreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->uiPresetRepository->deleteRenamePreset($presetId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Gives a preset saved just now from a template the record that lets it follow the template while
     * nobody changes it. The save stands whether or not the record can be written.
     *
     * @param Result<mixed> $saved
     */
    private function noteTemplateCopy(string $kind, Request $request, ?string $presetId, Result $saved): void
    {
        $template = trim($request->getStringInput(PresetSources::TEMPLATE));
        if ($presetId !== null || $template === '' || $saved->isFailure()) {
            return;
        }
        $savedId = Cast::toString(Cast::toStringKeyedArray($saved->getValue())['saved_preset_id'] ?? '');
        if ($savedId !== '') {
            $this->templateCopies->noteCopy($kind, $template, $savedId)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The description a save posts, or null when it posts no Description field, which keeps the stored
     * one, so a save that does not show the field, such as the review of a newer version, never clears it.
     */
    private static function postedDescription(Request $request): ?string
    {
        $posted = $request->getInputParam('description');

        return $posted === null ? null : Cast::toString($posted);
    }

    // -------------------------------------------------------------------------
    // Export
    // -------------------------------------------------------------------------

    /** @return Result<PresetFileArray> */
    public function exportColumnPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id for export.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $exported = $this->uiPresetRepository->exportPreset('column', $presetId)->log($this->resultHandler, __METHOD__);
        if ($exported->isFailure()) {
            return $exported;
        }

        return Result::successWithArray(PresetFile::withSource($exported->getValue(), $this->sources->ofSaved('column', $presetId)?->source), 'Preset exported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<PresetFileArray> */
    public function exportFilterPreset(string $presetId): Result
    {
        $presetId = trim($presetId);
        if ($presetId === '') {
            return Result::invalidArgumentFailure('Missing preset_id for export.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $exported = $this->uiPresetRepository->exportPreset('filter', $presetId)->log($this->resultHandler, __METHOD__);

        return $exported->isFailure() ? $exported : $this->withLibraryNames(PresetFile::withSource($exported->getValue(), $this->sources->ofSaved('filter', $presetId)?->source));
    }

    /**
     * The file of the styles in the builder, which need not be saved.
     *
     * @return Result<PresetFileArray>
     */
    public function exportStylePreset(Request $request): Result
    {
        $config = RequestJson::decodeValue($request->getStringInput('config_json'), $jsonError);
        if (!is_array($config)) {
            return Result::invalidArgumentFailure('The styles could not be read.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $file = PresetFile::of('style', $request->getStringInput('name'), $config, description: PresetLimits::fitDescription($request->getStringInput('description')));

        return $this->withLibraryNames(PresetFile::withSource($file, $this->sources->ofExport('style', $request, $config)));
    }

    /**
     * The file with each library its rules hold by name, because a row id means another library
     * on the installation that reads it.
     *
     * @param PresetFileArray $file
     * @return Result<PresetFileArray>
     */
    private function withLibraryNames(array $file): Result
    {
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }
        $file['config'] = LibraryRuleReferences::exportConfig($file['preset_type'], $file['config'], $index->getValue(), true);

        return Result::successWithArray($file, 'Preset exported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the review shows of a pasted or loaded preset file: what it does in words, and what it holds.
     * Nothing is saved.
     *
     * @return Result<array<string, mixed>>
     */
    public function checkImportedPreset(Request $request): Result
    {
        $read = $this->presetFileReader->read($request->getStringInput('file'), trim($request->getStringInput('type')));
        if ($read->isFailure()) {
            return $read;
        }
        $checked = $read->getValue();

        return Result::successWithArray($checked->toArray() + [
            'kind'        => $checked->kind,
            'maker'       => $checked->maker?->label() ?? '',
            'fingerprint' => PresetSource::fingerprint($checked->config),
            'words'       => PresetWords::of($checked->kind, $checked->config, LibraryVocabulary::of($this->libraryRegistry)),
        ], 'Checked a preset file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * List built-in preset templates shipped under web/assets/templates/<type>/.
     *
     * Each template includes its full config so the client needs only one
     * request to both list and preview.
     *
     * @param string $type One of "column", "filter", "style".
     * @return Result<list<array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>}>>
     */
    public function listPresetTemplates(string $type): Result
    {
        return $this->presetTemplateRepository->listTemplates($type)
            ->log($this->resultHandler, __METHOD__);
    }
}
