<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Database\Migration\Steps\V238TaskOptionKeys;
use App\Core\Database\Migration\Steps\V326TaskDefaultsMatchTheirNames;
use App\Core\Database\Migration\Steps\V337SavedRunsWriteTheirLogFile;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPresetImport;
use App\Tasks\Naming\GeneratedName;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\User\Convert\EditTracks;

/**
 * Moves one task preset between installs as a JSON string.
 *
 * The string names its format, its version and its task key, and carries the preset's name,
 * description and options, with the version of the options they were saved in, which
 * {@see SavedTaskOptions} reads them through. An import checks the options with {@see TaskPresetOptionsValidator},
 * lists and drops what does not fit, and passes the rest through {@see LaunchOptionSanitizer}
 * as a launch does. It always creates a user preset, under a free name. A library or a connection
 * travels by name through {@see TaskOptionReferences}, and an import that cannot find one is refused.
 */
final class TaskPresetTransfer
{
    public const string FORMAT = 'task-preset';
    public const int VERSION = 5;

    /** The format from before the option keys were renamed, whose options are read as schema step 238 rewrote the stored ones. */
    private const int OLD_KEYS_VERSION = 1;

    /**
     * The format from before seven tasks turned their extra work off by default. Its options are
     * read as schema step V326 rewrote the stored ones, so a preset that left such an option out
     * keeps the work it did.
     */
    private const int OLD_DEFAULTS_VERSION = 2;

    /**
     * The format from before Write to Log File decided for a run. Its options are read as schema
     * step V337 rewrote the stored ones, so a preset that holds the old default keeps its log file.
     */
    private const int OLD_LOG_FILE_VERSION = 3;

    /**
     * The format from before Auto-accept Output became Finished Output, which reads as the next
     * one does, because Finished Output declares `auto_accept` as its earlier name. See
     * {@see TaskOptionHistory}.
     */
    private const int OLD_FINISHED_OUTPUT_VERSION = 4;

    /** The Edit Tracks option that holds its recipe, which its own parser checks. */
    private const string TRACK_RECIPE_KEY = 'track_recipe';

    public function __construct(
        private readonly TaskPresetRepository       $taskPresetRepository,
        private readonly TaskRegistry               $taskRegistry,
        private readonly TaskPresetOptionsValidator $optionsValidator,
        private readonly LaunchOptionSanitizer      $optionSanitizer,
        private readonly TrackRecipeV2Parser        $trackRecipeParser,
        private readonly TaskOptionReferences       $optionReferences,
        private readonly ReferenceDirectory         $references,
        private readonly ResultHandler              $resultHandler,
        private readonly LoggerInterface            $logger,
    ) {}

    /**
     * The preset as a one-line JSON string, with every option it sets.
     *
     * @return Result<string>
     */
    public function export(int $presetId): Result
    {
        $loaded = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return $loaded;
        }
        $preset = $loaded->getValue();
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }
        $portable = $this->optionReferences->export($preset->taskKey, $preset->options, $index->getValue(), true);
        $label = $this->taskRegistry->labelFor($preset->taskKey);
        $json = Json::encodeValue([
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'task_key'    => $preset->taskKey,
            'task'        => $label !== '' ? $label : $preset->taskKey,
            'name'        => $preset->presetName,
            'description' => $preset->description ?? '',
            'options_version' => TaskOptionHistory::VERSION,
            ...$portable,
            'options'     => $portable['options'] === [] ? new \stdClass() : $portable['options'],
        ]);
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the preset as JSON.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($json, 'Preset exported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads and checks a preset JSON string without saving it, for the import preview.
     *
     * @return Result<TaskPresetImport>
     */
    public function read(string $json): Result
    {
        $decoded = RequestJson::decodeValue(trim(Json::withoutBom($json)), $jsonError);
        if ($jsonError !== null || !is_array($decoded) || array_is_list($decoded)) {
            return $this->refuse('The text is not a task preset JSON string.');
        }
        if (($decoded['format'] ?? null) !== self::FORMAT) {
            return $this->refuse('The JSON is not a task preset, because its format is not "' . self::FORMAT . '".');
        }
        $version = $decoded['version'] ?? null;
        if (!in_array($version, [self::VERSION, self::OLD_FINISHED_OUTPUT_VERSION, self::OLD_LOG_FILE_VERSION, self::OLD_DEFAULTS_VERSION, self::OLD_KEYS_VERSION], true)) {
            return $this->refuse(is_int($version) && $version > self::VERSION
                ? 'A newer version of Tabularr wrote this preset, in format version ' . $version . '.'
                : 'The preset JSON has no format version Tabularr reads.');
        }
        $taskKey = is_string($decoded['task_key'] ?? null) ? trim($decoded['task_key']) : '';
        $definition = $taskKey === '' ? null : $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            $task = is_string($decoded['task'] ?? null) && trim($decoded['task']) !== '' ? ' "' . trim($decoded['task']) . '"' : '';
            return $this->refuse('Tabularr has no task' . $task . ' with the key "' . $taskKey . '".');
        }
        $name = is_string($decoded['name'] ?? null) ? trim($decoded['name']) : '';
        if ($name === '') {
            return $this->refuse('The preset JSON has no name.');
        }
        $options = $decoded['options'] ?? [];
        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            return $this->refuse('The preset options are not a JSON object.');
        }

        if ($version === self::OLD_KEYS_VERSION) {
            $options = V238TaskOptionKeys::options($taskKey, $options);
        }
        if ($version <= self::OLD_DEFAULTS_VERSION) {
            $options = V326TaskDefaultsMatchTheirNames::options($taskKey, Cast::toStringKeyedArray($options));
        }
        if ($version <= self::OLD_LOG_FILE_VERSION) {
            $options = V337SavedRunsWriteTheirLogFile::options($taskKey, Cast::toStringKeyedArray($options));
        }
        // Every earlier name and value an option declares, and the defaults that changed since
        // the version the string's options were saved in, which a string from before that
        // version leaves out and reads as the first.
        $options = SavedTaskOptions::forRun($definition, Cast::toStringKeyedArray($options), Cast::toInt($decoded['options_version'] ?? 0));

        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        if ($index->isFailure()) {
            return $index;
        }
        $named = $this->optionReferences->import($taskKey, Cast::toStringKeyedArray($options), $decoded[TaskOptionReferences::KEY] ?? null, $index->getValue());
        if ($named->refusal !== '') {
            return $this->refuse('The preset cannot be used here. ' . $named->refusal);
        }
        $options = $named->options;

        $problems = $named->leftOut;
        $description = $decoded['description'] ?? '';
        if (!is_string($description)) {
            $problems[] = 'The description is not text, so it is left out.';
            $description = '';
        }
        $checked = $this->checkOptions($name, $options, $definition);
        if ($checked->isFailure()) {
            return $checked;
        }
        [$kept, $optionProblems] = $checked->getValue();

        // A name Tabularr made from the task's name, under the name the task has here or had before,
        // is asked for with the task's name here, as a settings file's is, so the preview tells of
        // a new name only when another preset holds this one.
        $name = GeneratedName::ofPreset($name, GeneratedName::labelsOf($taskKey, $definition->getLabel()))?->draw($definition->getLabel()) ?? $name;
        $finalName = $this->taskPresetRepository->freeName($name, $taskKey)->log($this->resultHandler, __METHOD__);
        if ($finalName->isFailure()) {
            return $finalName;
        }

        return Result::successWithObject(
            new TaskPresetImport($taskKey, $definition->getLabel(), $name, $finalName->getValue(), trim($description), $kept, [...$problems, ...$optionProblems]),
            NameMark::fromStars('*Preset JSON* read.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads a preset JSON string and saves it as a new user preset.
     *
     * @return Result<TaskPresetImport>
     */
    public function import(string $json): Result
    {
        $read = $this->read($json);
        if ($read->isFailure()) {
            return $read;
        }
        $preset = $read->getValue();
        // The saved name stays one Tabularr made only while no other preset held it, because a free
        // name such as "Name (2)" is no longer that shape.
        $generated = GeneratedName::ofPreset($preset->finalName, [$preset->taskLabel]);
        $created = $this->taskPresetRepository->createPreset($preset->finalName, $preset->taskKey, $preset->description, $preset->options, $generated)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $created;
        }
        $this->logger->info(sprintf(
            'Imported the %s preset "%s" with %s left out.',
            LogText::name($preset->taskLabel),
            LogText::name($preset->finalName),
            CountFormatter::withNoun(count($preset->problems), 'option', 'options'),
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($preset->withPresetId($created->getValue()), 'Preset imported.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The options that fit the task and one sentence per option left out. An Edit Tracks
     * recipe is checked by its own parser and takes fresh rule ids, as a duplicate does,
     * and a recipe the parser refuses refuses the import.
     *
     * @param array<mixed> $options
     * @return Result<array{0: array<string, mixed>, 1: list<string>}>
     */
    private function checkOptions(string $name, array $options, TaskDefinition $definition): Result
    {
        $recipe = null;
        if ($definition->getKey() === $this->taskRegistry->keyFor(EditTracks::class) && array_key_exists(self::TRACK_RECIPE_KEY, $options)) {
            $recipe = $options[self::TRACK_RECIPE_KEY];
            unset($options[self::TRACK_RECIPE_KEY]);
        }

        $check = $this->optionsValidator->check($options, $definition);
        $kept = $this->optionSanitizer->sanitize($check->options, $definition);

        if ($recipe !== null) {
            $object = TrackRecipeCodec::objectOrNull($recipe);
            if ($object === null) {
                return $this->refuse('The track recipe is not a JSON object.');
            }
            $normalized = TrackRecipeCodec::normalizeOptions(
                [self::TRACK_RECIPE_KEY => TrackRecipeCodec::regenerateRuleIds($object)],
                $this->trackRecipeParser,
            )->log($this->resultHandler, __METHOD__);
            if ($normalized->isFailure()) {
                return $this->refuse(NameMark::fromStars('The track recipe does not fit *Edit Tracks*: ') . $normalized->getMessage());
            }
            $kept[self::TRACK_RECIPE_KEY] = $normalized->getValue()[self::TRACK_RECIPE_KEY];
            $sized = TrackRecipeCodec::withinLimits($name, $kept)->log($this->resultHandler, __METHOD__);
            if ($sized->isFailure()) {
                return $this->refuse(ReaderMessage::of($sized));
            }
        }

        /** @var Result<array{0: array<string, mixed>, 1: list<string>}> $result */
        $result = Result::successWithArray([$kept, $check->problems], 'Preset options checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * A refusal of the JSON the user pasted, which the import dialog shows.
     *
     * @return Result<never>
     */
    private function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
