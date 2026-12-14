<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * Gives an Edit Tracks preset that is still an unchanged copy of an earlier form of a shipped
 * track template the template's present recipe and description, once for each {@see VERSION}.
 *
 * A copy is unchanged when its recipe, read through the parser, equals an earlier form's recipe
 * and its description equals that form's description, in English or in the language that
 * Templates swapped in for English when the copy was saved. Any other recipe or description means
 * a person changed the copy, and a person's preset stays as they made it. The name is not
 * compared, because a name says nothing of what the preset does, so a renamed copy is upgraded
 * and keeps its name. Run options such as Skip Processed Files stay as they are.
 *
 * The web worker's first boot runs it. The setting {@see SETTING_KEY} holds the version an install
 * has upgraded to, and the first worker to raise it does the work, so a later boot, a second
 * worker, and a copy a person sets back to an earlier form by hand are left alone. When a read or
 * a write of the upgrade fails, the worker sets the version back to the one the install had, 0
 * for an install that had none, so the next boot tries again, and a copy written before the
 * failure is then the present form, which no later boot changes.
 */
final readonly class TrackTemplateCopyUpgrade
{
    /** The version of {@see RetiredTrackTemplateForms} an install upgrades its copies to. */
    public const int VERSION = 2;

    /** The version an install has upgraded its copies to, 0 before the first. */
    public const string SETTING_KEY = 'track_presets.template_copies_version';

    public function __construct(
        private AppSettingsRepository $appSettings,
        private TaskPresetRepository $presets,
        private TaskRegistry $taskRegistry,
        private PresetTemplateRepository $templates,
        private TrackRecipeV2Parser $recipeParser,
        private LanguageCatalog $languageCatalog,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Upgrades the unchanged copies when this install has not reached {@see VERSION}, and does
     * nothing otherwise.
     *
     * @return Result<int> The number of presets upgraded.
     */
    public function upgradeIfPending(): Result
    {
        $stored = $this->appSettings->getByKey(self::SETTING_KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return $stored;
        }
        $row = $stored->getValue();
        $version = array_key_exists('value', $row) ? Cast::toInt($row['value']) : 0;
        if ($version >= self::VERSION) {
            return Result::successWithInt(0, 'The track template copies are up to date.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Several workers boot together, and only the one whose write raises the version
        // upgrades, so no copy is written twice.
        $claim = $this->appSettings->compareAndSetString(self::SETTING_KEY, array_key_exists('value', $row) ? (string) $version : '', (string) self::VERSION)
            ->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure() || $claim->getValue() !== true) {
            return Result::successWithInt(0, 'Another process upgrades the track template copies.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $upgraded = $this->upgrade();
        if ($upgraded->isFailure()) {
            // The version goes back only from the one this worker wrote, so a version another
            // process raised since stays.
            $this->appSettings->compareAndSetString(self::SETTING_KEY, (string) self::VERSION, (string) $version)->log($this->resultHandler, __METHOD__);
        }

        return $upgraded;
    }

    /**
     * Upgrades the unchanged copies. A copy whose write fails does not stop the others, and the
     * answer is then a failure, so the version goes back and the next boot writes that copy.
     *
     * @return Result<int>
     */
    private function upgrade(): Result
    {
        $listed = $this->templates->listTemplates(TrackPresetTemplates::TYPE)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $current = [];
        foreach ($listed->getValue() as $template) {
            $current[$template['id']] = $template;
        }
        $presets = $this->presets->listAll()->log($this->resultHandler, __METHOD__);
        if ($presets->isFailure()) {
            return $presets;
        }

        $taskKey = $this->taskRegistry->keyFor(EditTracks::class);
        $upgraded = 0;
        $failed = 0;
        foreach ($presets->getValue() as $preset) {
            if ($preset->taskKey !== $taskKey || $preset->isBuiltIn()) {
                continue;
            }
            $written = $this->upgradeCopy($preset, $current);
            if ($written !== null) {
                $written ? $upgraded++ : $failed++;
            }
        }
        if ($failed > 0) {
            return Result::databaseFailure(sprintf(
                '%d of the Edit Tracks template copies could not be upgraded, so the next start of Tabularr tries again.',
                $failed,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($upgraded, 'Track template copies upgraded.', $upgraded > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the template's present form over a preset that is an unchanged copy of an earlier one.
     * The answer is whether the write succeeded, or null for a preset that is no such copy.
     *
     * @param array<string, array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>}> $current
     */
    private function upgradeCopy(TaskPreset $preset, array $current): ?bool
    {
        $recipe = TrackRecipeCodec::objectOrNull($preset->options['track_recipe'] ?? null);
        $stored = $recipe === null ? null : $this->comparable($recipe);
        if ($recipe === null || $stored === null) {
            return null;
        }
        $description = trim($preset->description ?? '');
        foreach (RetiredTrackTemplateForms::forms() as $id => $forms) {
            $template = $current[$id] ?? null;
            if ($template === null) {
                continue;
            }
            foreach ($this->languages($recipe) as $code => $name) {
                foreach ($forms as $form) {
                    $earlier = TrackTemplateLanguage::in([...$template, 'description' => $form['description'], 'config' => $form['config']], $code, $name);
                    if (trim($earlier['description']) !== $description || $this->comparable(Cast::toStringKeyedArray($earlier['config'])) !== $stored) {
                        continue;
                    }

                    // A copy in another language can equal the present form already, as `en` and
                    // `enm` both take that language, and it is then left as it is.
                    $present = TrackTemplateLanguage::in($template, $code, $name);
                    if (trim($present['description']) === $description && $this->comparable(Cast::toStringKeyedArray($present['config'])) === $stored) {
                        return null;
                    }

                    return $this->write($preset, $present);
                }
            }
        }

        return null;
    }

    /**
     * @param array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>} $template
     */
    private function write(TaskPreset $preset, array $template): bool
    {
        $options = $preset->options;
        $options['track_recipe'] = TrackRecipeCodec::regenerateRuleIds(Cast::toStringKeyedArray($template['config']));
        $normalized = TrackRecipeCodec::normalizeOptions($options, $this->recipeParser)->log($this->resultHandler, __METHOD__);
        if ($normalized->isFailure()) {
            return false;
        }
        $saved = $this->presets->updatePreset($preset->id, [
            'preset_name' => $preset->presetName,
            'task_key'    => $preset->taskKey,
            'description' => $template['description'],
            'options'     => $normalized->getValue(),
        ])->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return false;
        }
        $this->logger->info(sprintf(
            'The Edit Tracks preset "%s" was an unchanged copy of the template "%s", so it now has the template\'s present order and description.',
            LogText::name($preset->presetName),
            LogText::name($template['name']),
        ), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * The recipe as the parser writes it, with no custom rule ids, which each copy gets anew,
     * or null when the parser refuses it.
     *
     * @param array<string, mixed> $recipe
     * @return array<string, mixed>|null
     */
    private function comparable(array $recipe): ?array
    {
        $parsed = $this->recipeParser->parse($recipe);
        if ($parsed->isFailure()) {
            return null;
        }
        $written = $parsed->getValue()->toArray();
        if (is_array($written['custom_rules'] ?? null)) {
            $written['custom_rules'] = array_map(static function (mixed $rule): mixed {
                if (is_array($rule)) {
                    unset($rule['id']);
                }

                return $rule;
            }, $written['custom_rules']);
        }

        return $written;
    }

    /**
     * The languages a copy may have been saved in, by code with the name Templates writes:
     * English, and every base language the recipe names.
     *
     * @param array<string, mixed> $recipe
     * @return array<string, string>
     */
    private function languages(array $recipe): array
    {
        $named = TrackTemplateLanguage::languages($recipe);
        $languages = [TrackTemplateLanguage::CODE => TrackTemplateLanguage::NAME];
        foreach ($this->languageCatalog->baseLanguages() as $entry) {
            if ($entry->value !== TrackTemplateLanguage::CODE && in_array($entry->value, $named, true)) {
                $languages[$entry->value] = $entry->label;
            }
        }

        return $languages;
    }
}
