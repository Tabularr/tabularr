<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\StarterRecord;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * Gives each starter preset that nobody changed its template's present config and description, when a
 * newer Tabularr ships a different template.
 *
 * {@see StarterPresetSeeder} saves a starter preset with a {@see StarterRecord} of the template's config
 * and of the preset as saved. The first web boot of each worker compares them: a preset whose config and
 * description are still what was saved follows its template, and one a person changed in either is their
 * own and stays as it is, as does one whose template this version no longer ships. Its name and whether it
 * is hidden never change. A follow saves through the import's checks, so a new template that this install
 * cannot read leaves the preset as it was. A few presets are read, and nothing is written while the
 * templates are the same, so the check costs a boot next to nothing.
 */
final readonly class StarterPresetFollow
{
    public function __construct(
        private UiPresetRepository $presets,
        private PresetTemplateRepository $templates,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The record of a starter preset saved just now from a template.
     *
     * @return Result<PresetSource>
     */
    public function sourceOf(string $type, string $template, string $presetId): Result
    {
        $found = $this->templates->findTemplate($type, $template)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $config = $found->getValue()['config'] ?? null;
        if (!is_array($config)) {
            return Result::fileNotFoundFailure('The template ' . $type . '/' . $template . ' is not shipped.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $saved = $this->presets->storedFingerprint($presetId)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }

        return Result::successWithObject(
            PresetSource::included(IncludedPresets::id($type, $template))->withStarter(new StarterRecord($template, PresetSource::fingerprint($config), $saved->getValue())),
            'Noted the template of a starter preset.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Brings every unchanged starter preset up to its template.
     *
     * @return Result<int> How many presets followed their template.
     */
    public function follow(): Result
    {
        $listed = $this->presets->listStarterPresets()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $followed = 0;
        foreach ($listed->getValue() as ['id' => $id, 'type' => $type, 'source' => $source]) {
            $one = $this->followOne($id, $type, $source)->log($this->resultHandler, __METHOD__);
            $followed += $one->isSuccess() && $one->getValue() ? 1 : 0;
        }

        return Result::successWithInt($followed, $followed . ' starter preset(s) followed their template.', $followed === 0 ? LogLevel::Debug : LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the preset took its template's present form.
     *
     * @return Result<bool>
     */
    private function followOne(string $id, string $type, PresetSource $source): Result
    {
        $record = $source->starter;
        if ($record === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $found = $this->templates->findTemplate($type, $record->template);
        if ($found->isFailure()) {
            return $found;
        }
        $template = $found->getValue();
        $config = $template['config'] ?? null;
        if (!is_array($config) || PresetSource::fingerprint($config) === $record->templateFingerprint) {
            return Result::successWithBool(false, 'The template of starter preset ' . $id . ' is as it was saved, or no longer shipped.', LogLevel::Debug);
        }
        $stored = $this->presets->storedFingerprint($id);
        if ($stored->isFailure()) {
            return $stored;
        }
        if ($source->isChanged || $stored->getValue() !== $record->savedFingerprint) {
            return Result::successWithBool(false, 'Starter preset ' . $id . ' was changed, so it is the person\'s own.', LogLevel::Debug);
        }

        $saved = $this->presets->replaceStarterPreset($type, $id, $config, $template['description'] ?? '');
        if ($saved->isFailure()) {
            return $saved;
        }
        $noted = $this->sourceOf($type, $record->template, $id);
        if ($noted->isFailure()) {
            return $noted;
        }
        $written = $this->presets->noteSource($type, $id, $noted->getValue());

        return $written->isFailure()
            ? $written
            : Result::successWithBool(true, 'Starter preset ' . $id . ' follows its template ' . $type . '/' . $record->template . '.')->withCategory(LogCategory::forClass(self::class));
    }
}
