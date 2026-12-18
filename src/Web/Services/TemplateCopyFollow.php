<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\TemplateRecord;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * Gives each copy of a shipped template that nobody changed its template's present config, description,
 * and name, when a newer Tabularr ships a different template, so that a fix of a template is a change of
 * its file and nothing else.
 *
 * A copy keeps a {@see TemplateRecord} of the template it was saved from and of itself as saved: a starter
 * preset from {@see StarterPresetSeeder}, a copy a person adds from Templates from {@see noteCopy()}, and a
 * copy an earlier version saved from the schema step that recognized it. The first web boot of each worker
 * compares them. A copy whose config, description, and name are still what was saved, and whose source
 * says nobody changed it, follows its template. A copy a person changed in any way is their own and stays
 * as it is, as does one whose template this version no longer ships. A copy takes the template's new name
 * only while it has the name the template had, and only when no other preset of its kind has the new one.
 * Whether it is hidden never changes. A follow saves through the import's checks, so a new template that
 * this install cannot read leaves the copy as it was. A few presets are read, and nothing is written while
 * the templates are the same, so the check costs a boot next to nothing.
 */
final readonly class TemplateCopyFollow
{
    public function __construct(
        private UiPresetRepository $presets,
        private PresetTemplateRepository $templates,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The source of a copy saved just now from a template, with its record.
     *
     * @return Result<PresetSource>
     */
    public function sourceOf(string $type, string $template, string $presetId): Result
    {
        $found = $this->templates->findTemplate($type, $template)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $shipped = $found->getValue();
        $config = $shipped['config'] ?? null;
        if (!is_array($config)) {
            return Result::fileNotFoundFailure('The template ' . $type . '/' . $template . ' is not shipped.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $saved = $this->presets->storedFingerprint($presetId)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }
        $name = Cast::toString($shipped['name'] ?? '');

        return Result::successWithObject(
            PresetSource::included(IncludedPresets::id($type, $template))->withTemplateRecord(new TemplateRecord(
                $template,
                TemplateRecord::fingerprintOf($config, Cast::toString($shipped['description'] ?? ''), $name),
                $saved->getValue(),
                $name,
            )),
            'Noted the template of a copy.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a preset a person saved from a template its record, when the save left it as the template is.
     * A preset saved with a change is the person's own from the start and keeps none.
     *
     * @return Result<bool> Whether the preset keeps a record.
     */
    public function noteCopy(string $type, string $template, string $presetId): Result
    {
        $found = $this->presets->findPreset($type, $presetId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $stored = $found->getValue()?->source;
        if ($stored === null || $stored->origin !== PresetOrigin::Included || $stored->isChanged || $stored->id !== IncludedPresets::id($type, $template)) {
            return Result::successWithBool(false, 'The preset ' . $presetId . ' is no unchanged copy of ' . $type . '/' . $template . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $source = $this->sourceOf($type, $template, $presetId);
        if ($source->isFailure()) {
            return $source;
        }
        $written = $this->presets->noteSource($type, $presetId, $source->getValue())->log($this->resultHandler, __METHOD__);

        return $written->isFailure()
            ? $written
            : Result::successWithBool(true, 'The preset ' . $presetId . ' follows its template ' . $type . '/' . $template . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Brings every unchanged copy of a template up to its template.
     *
     * @return Result<int> How many copies followed their template.
     */
    public function follow(): Result
    {
        $listed = $this->presets->listTemplateCopies()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $followed = 0;
        foreach ($listed->getValue() as ['id' => $id, 'type' => $type, 'source' => $source]) {
            $record = $source->templateRecord;
            if ($record === null || !$this->templateChanged($type, $record)) {
                continue;
            }
            $one = $this->presets->inOneWrite(fn(): Result => $this->followOne($id, $type), 'follow a copy of a template')->log($this->resultHandler, __METHOD__);
            $followed += $one->isSuccess() && $one->getValue() ? 1 : 0;
        }

        return Result::successWithInt($followed, CountFormatter::withNoun($followed, 'copy', 'copies') . ' of templates followed their template.', $followed === 0 ? LogLevel::Debug : LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the template of a copy holds a form other than the one the copy's record names, so that only
     * such a copy is read again in a write transaction, and a start at which no template changed writes
     * nothing. A template that is no longer shipped, or that cannot be read, has no other form.
     */
    private function templateChanged(string $type, TemplateRecord $record): bool
    {
        $found = $this->templates->findTemplate($type, $record->template)->log($this->resultHandler, __METHOD__);
        $template = $found->isSuccess() ? $found->getValue() : null;
        $config = $template['config'] ?? null;

        return is_array($config)
            && TemplateRecord::fingerprintOf($config, Cast::toString($template['description'] ?? ''), Cast::toString($template['name'] ?? '')) !== $record->templateFingerprint;
    }

    /**
     * Whether the copy took its template's present form. It runs inside one write transaction and reads the
     * copy there, so a person's save of it in another worker comes wholly before the follow, which then
     * leaves the copy as theirs, or wholly after, which makes it theirs from then on, and a second worker
     * that follows at the same start reads the record the first one wrote and writes nothing.
     *
     * @return Result<bool>
     */
    private function followOne(string $id, string $type): Result
    {
        $found = $this->presets->findPreset($type, $id);
        if ($found->isFailure()) {
            return $found;
        }
        $preset = $found->getValue();
        $source = $preset?->source;
        $record = $source?->templateRecord;
        if ($preset === null || $source === null || $record === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $found = $this->templates->findTemplate($type, $record->template);
        if ($found->isFailure()) {
            return $found;
        }
        $template = $found->getValue();
        $config = $template['config'] ?? null;
        $description = Cast::toString($template['description'] ?? '');
        $templateName = Cast::toString($template['name'] ?? '');
        if (!is_array($config) || TemplateRecord::fingerprintOf($config, $description, $templateName) === $record->templateFingerprint) {
            return Result::successWithBool(false, 'The template of copy ' . $id . ' is as it was saved, or no longer shipped.', LogLevel::Debug);
        }
        $stored = $this->presets->storedFingerprint($id);
        if ($stored->isFailure()) {
            return $stored;
        }
        if ($source->isChanged || $stored->getValue() !== $record->savedFingerprint) {
            return Result::successWithBool(false, 'Copy ' . $id . ' was changed, so it is the person\'s own.', LogLevel::Debug);
        }
        $current = $preset->name;
        $name = $this->nameOf($type, $id, $current, $templateName, $record);
        if ($name->isFailure()) {
            return $name;
        }

        $saved = $this->presets->replaceTemplateCopy($type, $id, $config, $description, $name->getValue());
        if ($saved->isFailure()) {
            return $saved;
        }
        $noted = $this->sourceOf($type, $record->template, $id);
        if ($noted->isFailure()) {
            return $noted;
        }
        $followed = $noted->getValue();
        $now = $followed->templateRecord;
        // A copy that kept the template's earlier name, because another preset has the new one, still has
        // the name the template had, so it takes the new name at a later change of the template once it is free.
        $kept = $now !== null && $current === $record->templateName && $name->getValue() !== $templateName
            ? $followed->withTemplateRecord(new TemplateRecord($now->template, $now->templateFingerprint, $now->savedFingerprint, $record->templateName))
            : $followed;
        $written = $this->presets->noteSource($type, $id, $kept);

        return $written->isFailure()
            ? $written
            : Result::successWithBool(true, 'Copy ' . $id . ' follows its template ' . $type . '/' . $record->template . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The name a following copy takes: the template's new name while the copy has the name the template had
     * and no other preset of its kind has the new one, and else the name it has.
     *
     * @return Result<string>
     */
    private function nameOf(string $type, string $id, string $current, string $templateName, TemplateRecord $record): Result
    {
        if ($templateName === '' || $templateName === $current || $current !== $record->templateName) {
            return Result::successWithString($current, '', LogLevel::Debug);
        }
        $taken = $this->presets->isNameTakenByAnother($type, $templateName, $id);
        if ($taken->isFailure()) {
            return $taken;
        }

        return Result::successWithString($taken->getValue() ? $current : $templateName, '', LogLevel::Debug);
    }
}
