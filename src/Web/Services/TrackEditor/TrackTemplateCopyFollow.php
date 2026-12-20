<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\MediaTable\Presets\TemplateRecord;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * Gives each Edit Tracks preset that is an unchanged copy of a shipped track template the template's
 * present recipe and description, when a newer Tabularr ships a different template, so that a fix of a
 * track template is a change of its file and nothing else.
 *
 * A copy keeps a {@see TemplateRecord} in its `template_json` column: a copy a person adds from Templates
 * gets it from {@see noteCopy()}, and a copy an earlier version saved from the schema step that recognized
 * it. The record names the language Templates wrote the copy for, and the copy follows in that language.
 * The first web boot of each worker compares the record with the template file. A copy whose name,
 * description, and options are still what was saved follows its template and keeps its run options, and it
 * takes the template's new name while it has the name the template had, as a copy of a column template
 * does, unless another preset has the new one. A copy a person changed in any way, its name included, is their own for good, because the save
 * of a change clears its record, and so is one whose template this version no longer ships. A follow saves
 * through the recipe's parser, so a new template that this install cannot read leaves the copy as it was.
 *
 * @phpstan-import-type Template from PresetTemplateRepository
 */
final readonly class TrackTemplateCopyFollow
{
    public function __construct(
        private TaskPresetRepository $presets,
        private TaskRegistry $taskRegistry,
        private PresetTemplateRepository $templates,
        private TrackRecipeV2Parser $recipeParser,
        private LanguageCatalog $languageCatalog,
        private MediaWriteTransaction $transaction,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Gives a preset that Templates saved just now from a template, written for `$language`, its record.
     *
     * @return Result<null>
     */
    public function noteCopy(string $template, string $language, int $presetId): Result
    {
        $file = $this->templateFile($template);
        if ($file->isFailure()) {
            return $file;
        }
        $stored = $this->presets->storedCopy($presetId)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $copy = $stored->getValue();
        $code = $language === TrackTemplateLanguage::CODE ? '' : $language;
        $record = new TemplateRecord(
            $template,
            $file->getValue()['fingerprint'],
            self::savedFingerprint($copy),
            $this->inLanguage($file->getValue()['template'], $code)['name'],
            $code,
        );

        return $this->presets->noteTemplateRecord($presetId, $record->json())->log($this->resultHandler, __METHOD__);
    }

    /**
     * Brings every unchanged copy of a track template up to its template.
     *
     * @return Result<int> How many copies followed their template.
     */
    public function follow(): Result
    {
        $listed = $this->presets->templateCopies($this->taskRegistry->keyFor(EditTracks::class))->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $followed = 0;
        foreach ($listed->getValue() as $presetId => $templateJson) {
            $record = TemplateRecord::fromJson($templateJson);
            if ($record === null || !$this->templateChanged($record)) {
                continue;
            }
            $one = $this->transaction->run(fn(): Result => $this->followOne($presetId));
            if ($one instanceof Result && $one->log($this->resultHandler, __METHOD__)->isSuccess() && $one->getValue() === true) {
                $followed++;
            }
        }

        return Result::successWithInt($followed, CountFormatter::withNoun($followed, 'copy', 'copies') . ' of track templates followed their template.', $followed === 0 ? LogLevel::Debug : LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the template of a copy holds a form other than the one the copy's record names, so that only
     * such a copy is read again in a write transaction, and a start at which no template changed writes
     * nothing. A template that is no longer shipped, or that cannot be read, has no other form.
     */
    private function templateChanged(TemplateRecord $record): bool
    {
        $found = $this->templates->findTemplate(TrackPresetTemplates::TYPE, $record->template)->log($this->resultHandler, __METHOD__);
        $file = $found->isSuccess() ? $this->fileOf($found->getValue()) : null;

        return $file !== null && $file['fingerprint'] !== $record->templateFingerprint;
    }

    /**
     * Whether the copy took its template's present form. It runs inside one write transaction and reads the
     * copy there, so a person's save of it in another worker comes wholly before the follow, which then
     * leaves the copy as theirs, or wholly after, and a second worker that follows at the same start reads
     * the record the first one wrote and writes nothing.
     *
     * @return Result<bool>
     */
    private function followOne(int $presetId): Result
    {
        $stored = $this->presets->storedCopy($presetId);
        if ($stored->isFailure()) {
            return $stored;
        }
        $copy = $stored->getValue();
        $record = TemplateRecord::fromJson($copy['template_json']);
        if ($record === null) {
            return Result::successWithBool(false, 'The preset ' . $presetId . ' keeps no record of a template.', LogLevel::Debug);
        }
        $found = $this->templates->findTemplate(TrackPresetTemplates::TYPE, $record->template);
        if ($found->isFailure()) {
            return $found;
        }
        $file = $this->fileOf($found->getValue());
        if ($file === null || $file['fingerprint'] === $record->templateFingerprint) {
            return Result::successWithBool(false, 'The template of copy ' . $presetId . ' is as it was saved, or no longer shipped.', LogLevel::Debug);
        }
        if (self::savedFingerprint($copy) !== $record->savedFingerprint) {
            return Result::successWithBool(false, 'Copy ' . $presetId . ' was changed, so it is the person\'s own.', LogLevel::Debug);
        }
        $written = $this->inLanguage($file['template'], $record->language);
        $name = $this->nameOf($presetId, $copy['name'], $written['name'], $record);
        if ($name->isFailure()) {
            return $name;
        }
        $options = $copy['options'];
        $options['track_recipe'] = TrackRecipeCodec::regenerateRuleIds(Cast::toStringKeyedArray($written['config']));
        /** @var array<string, mixed> $options */
        $normalized = TrackRecipeCodec::normalizeOptions($options, $this->recipeParser);
        if ($normalized->isFailure()) {
            return $normalized;
        }
        $saved = $this->presets->updatePreset($presetId, [
            'preset_name' => $name->getValue(),
            'task_key'    => $this->taskRegistry->keyFor(EditTracks::class),
            'description' => $written['description'],
            'options'     => $normalized->getValue(),
        ]);
        if ($saved->isFailure()) {
            return $saved;
        }
        $now = $this->presets->storedCopy($presetId);
        if ($now->isFailure()) {
            return $now;
        }
        $noted = $this->presets->noteTemplateRecord($presetId, new TemplateRecord(
            $record->template,
            $file['fingerprint'],
            self::savedFingerprint($now->getValue()),
            // A copy that kept the template's earlier name, because another preset has the new one, still
            // has the name the template had, so it takes the new name at a later change once it is free.
            $name->getValue() === $written['name'] ? $written['name'] : $record->templateName,
            $record->language,
        )->json());
        if ($noted->isFailure()) {
            return $noted;
        }
        $this->logger->info(sprintf(
            NameMark::fromStars('The *Edit Tracks* preset "%s" was an unchanged copy of the template "%s", so it now has the template\'s present order and description%s.'),
            LogText::name($copy['name']),
            LogText::name($written['name']),
            $name->getValue() === $copy['name'] ? '' : ', and its present name',
        ), LogCategory::forClass(self::class));

        return Result::successWithBool(true, 'Copy ' . $presetId . ' follows its template ' . $record->template . '.', LogLevel::Debug);
    }

    /**
     * The name a following copy takes: the template's present name in the copy's language while the copy has
     * the name the template had and no other Edit Tracks preset has the present one, and else the name it has,
     * as a copy of a column template does.
     *
     * @return Result<string>
     */
    private function nameOf(int $presetId, string $current, string $templateName, TemplateRecord $record): Result
    {
        if ($templateName === '' || $templateName === $current || $current !== $record->templateName) {
            return Result::successWithString($current, 'The copy keeps its name.', LogLevel::Debug);
        }
        $taken = $this->presets->isNameTakenByAnother($this->taskRegistry->keyFor(EditTracks::class), $templateName, $presetId);
        if ($taken->isFailure()) {
            return $taken;
        }

        return Result::successWithString($taken->getValue() ? $current : $templateName, 'The name of the copy was chosen.', LogLevel::Debug);
    }

    /**
     * The template file and its fingerprint.
     *
     * @return Result<array{template: Template, fingerprint: string}>
     */
    private function templateFile(string $template): Result
    {
        $found = $this->templates->findTemplate(TrackPresetTemplates::TYPE, $template)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $file = $this->fileOf($found->getValue());

        return $file === null
            ? Result::fileNotFoundFailure('The track template ' . $template . ' is not shipped.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($file, 'The track template was read.', LogLevel::Debug);
    }

    /**
     * The template and its fingerprint, or null for a template this version does not ship.
     *
     * @param Template|array{} $found
     * @return array{template: Template, fingerprint: string}|null
     */
    private function fileOf(array $found): ?array
    {
        if ($found === []) {
            return null;
        }

        return ['template' => $found, 'fingerprint' => TemplateRecord::fingerprintOf($found['config'], $found['description'], $found['name'])];
    }

    /**
     * The template as Templates writes it for the language a copy was saved in.
     *
     * @param Template $template
     * @return Template
     */
    private function inLanguage(array $template, string $language): array
    {
        if ($language === '') {
            return $template;
        }
        $entry = array_find($this->languageCatalog->baseLanguages(), static fn($candidate): bool => $candidate->value === $language);

        return $entry === null ? $template : TrackTemplateLanguage::in($template, $language, $entry->label);
    }

    /** @param array{template_json: string, name: string, description: string, options: array<array-key, mixed>} $copy */
    private static function savedFingerprint(array $copy): string
    {
        return TemplateRecord::fingerprintOf($copy['options'], $copy['description'], $copy['name']);
    }
}
