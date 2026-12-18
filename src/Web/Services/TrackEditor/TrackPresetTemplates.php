<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\TrackRecipeRemoval;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * The shipped track templates, in the language the reader chose, and the preset one becomes.
 *
 * @phpstan-type TrackTemplate array{id: string, name: string, category: string, description: string, keywords: list<string>, recipe: array<string, mixed>, removes_tracks: bool}
 */
final class TrackPresetTemplates
{
    /** The templates' `preset_type`, and the folder that holds them. */
    public const string TYPE = 'tracks';

    public function __construct(
        private readonly PresetTemplateRepository $templates,
        private readonly TaskPresetRepository     $presets,
        private readonly TaskRegistry             $taskRegistry,
        private readonly TrackRecipeV2Parser      $recipeParser,
        private readonly LanguageCatalog          $languageCatalog,
        private readonly TrackTemplateCopyFollow  $copies,
        private readonly ResultHandler            $resultHandler,
    ) {}

    /**
     * Every track template, sorted by name. A language the catalog does not know reads as English.
     *
     * @return Result<list<TrackTemplate>>
     */
    public function all(string $language = TrackTemplateLanguage::CODE): Result
    {
        $listed = $this->templates->listTemplates(self::TYPE);
        if ($listed->isFailure()) {
            return $listed;
        }
        $code = $this->languageOf($language);
        $entry = array_find($this->languageCatalog->baseLanguages(), static fn($candidate): bool => $candidate->value === $code);
        $templates = [];
        foreach ($listed->getValue() as $template) {
            $written = $entry === null ? $template : TrackTemplateLanguage::in($template, $code, $entry->label);
            $recipe = Cast::toStringKeyedArray($written['config']);
            $templates[] = [
                'id'             => $written['id'],
                'name'           => $written['name'],
                'category'       => $written['category'],
                'description'    => $written['description'],
                'keywords'       => $written['keywords'],
                'recipe'         => $recipe,
                'removes_tracks' => TrackRecipeRemoval::removesTracks($recipe),
            ];
        }
        usort($templates, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return Result::successWithArray($templates, 'Track templates listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One template by its id.
     *
     * @return Result<TrackTemplate>
     */
    public function find(string $id, string $language = TrackTemplateLanguage::CODE): Result
    {
        $all = $this->all($language);
        if ($all->isFailure()) {
            return $all;
        }
        $found = array_find($all->getValue(), static fn(array $template): bool => $template['id'] === $id);

        /** @var Result<TrackTemplate> $result */
        $result = $found === null
            ? Result::fileNotFoundFailure('This template is not among the shipped ones.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($found, 'Track template found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Saves a template as an Edit Tracks preset of the reader's own, with its description, under
     * the next free name, and with a record of the template, so the preset follows it while nobody
     * changes the preset.
     *
     * @return Result<array{preset_id: int, preset_name: string, description: string, removes_tracks: bool}>
     */
    public function import(string $id, string $language = TrackTemplateLanguage::CODE): Result
    {
        $found = $this->find($id, $language);
        if ($found->isFailure()) {
            return $found;
        }
        $template = $found->getValue();
        $taskKey = $this->taskRegistry->keyFor(EditTracks::class);
        $options = TrackRecipeCodec::normalizeOptions(['track_recipe' => TrackRecipeCodec::regenerateRuleIds($template['recipe'])], $this->recipeParser);
        if ($options->isFailure()) {
            return $options;
        }
        $name = $this->presets->freeName($template['name'], $taskKey);
        if ($name->isFailure()) {
            return $name;
        }
        $created = $this->presets->createPreset($name->getValue(), $taskKey, $template['description'], $options->getValue());
        if ($created->isFailure()) {
            return $created;
        }
        // A preset whose record could not be written is the person's own, which the log says.
        $this->copies->noteCopy($id, $this->languageOf($language), $created->getValue())->log($this->resultHandler, __METHOD__);

        /** @var Result<array{preset_id: int, preset_name: string, description: string, removes_tracks: bool}> $result */
        $result = Result::successWithArray([
            'preset_id'      => $created->getValue(),
            'preset_name'    => $name->getValue(),
            'description'    => $template['description'],
            'removes_tracks' => $template['removes_tracks'],
        ], 'Track template imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /** The language a template is written for: the one asked for when the catalog knows it, and English otherwise. */
    private function languageOf(string $language): string
    {
        $code = strtolower(trim($language));

        return array_any($this->languageCatalog->baseLanguages(), static fn($candidate): bool => $candidate->value === $code) ? $code : TrackTemplateLanguage::CODE;
    }
}
