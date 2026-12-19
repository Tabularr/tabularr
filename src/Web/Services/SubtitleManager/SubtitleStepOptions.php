<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackSelection\TrackTaskOption;
use App\Web\Presenters\TaskPresetMenuOption;

/**
 * The run options step 2 shows behind Options: the fields the action's tasks declare, the
 * value each holds, and the presets of those tasks resolved to option values.
 *
 * One set of values travels with the Apply, and the router hands each task the keys it
 * declares. A field one task alone declares says so when the selection also holds the
 * other kind, because the other task runs with its own default.
 *
 * `saveTask` is the task key a Save As stores a preset under. It is empty when the Apply can
 * launch two tasks, because a preset belongs to one task.
 *
 * @phpstan-type StepOptionField array<string, mixed>
 * @phpstan-type StepPreset array{id: int, name: string, task: string, options: array<string, mixed>, menu: array<string, string>}
 * @phpstan-type StepOptionsView array{fields: list<StepOptionField>, values: array<string, mixed>, presets: list<StepPreset>, preset: string, changed: bool, saveTask: string}
 */
final readonly class SubtitleStepOptions
{
    public function __construct(
        private TaskRegistry $taskRegistry,
        private TaskPresetRepository $presets,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * The options of the tasks in `$tasks`, in their order, with `$values` over each field's
     * default. `$preset` is the preset the user chose, shown as chosen while its values hold.
     *
     * @param array<class-string, SubtitleOrigin> $tasks the classes of the tasks the Apply can launch, and the kind each processes
     * @param array<string, mixed> $values the values the user set
     * @param list<string> $hidden fields step 2 does not offer
     * @return StepOptionsView
     */
    public function describe(array $tasks, array $values, array $hidden, string $preset): array
    {
        $hidden = [...$hidden, ...array_keys(TrackTaskOption::DEFAULTS)];
        $fields = [];
        $defaults = [];
        $declaredBy = [];
        foreach ($tasks as $taskClass => $kind) {
            $definition = $this->taskRegistry->forClass($taskClass);
            if ($definition === null) {
                continue;
            }
            foreach ($definition->getOptionsSchema() as $raw) {
                $field = [];
                foreach (is_array($raw) ? $raw : [] as $name => $value) {
                    $field[(string) $name] = $value;
                }
                $key = Cast::toString($field['key'] ?? '');
                if ($key === '' || in_array($key, $hidden, true)) {
                    continue;
                }
                $declaredBy[$key][] = $kind;
                if (!isset($fields[$key])) {
                    $fields[$key] = $field;
                    $defaults[$key] = $definition->getDefaultOptions()[$key] ?? null;
                }
            }
        }

        $kinds = array_values(array_unique(array_map(static fn(SubtitleOrigin $kind): string => $kind->value, $tasks)));
        $shown = [];
        foreach ($fields as $key => $field) {
            $only = array_values(array_unique(array_map(static fn(SubtitleOrigin $kind): string => $kind->value, $declaredBy[$key])));
            if (count($kinds) > 1 && count($only) === 1) {
                $field['description'] = trim(Cast::toString($field['description'] ?? '') . ' ' . self::reachNote(SubtitleOrigin::from($only[0])));
            }
            $shown[] = $field;
        }

        $known = array_intersect_key($values, $fields);
        $presets = $this->presetsOf(
            array_map(fn(string $taskClass): string => $this->taskRegistry->keyFor($taskClass), array_keys($tasks)),
            array_keys($fields),
        );

        return [
            'fields' => $shown,
            'values' => [...array_filter($defaults, static fn(mixed $value): bool => $value !== null), ...$known],
            'presets' => $presets,
            'preset' => self::chosenPreset($presets, $known, $preset),
            'changed' => self::differsFromTheDefaults($known, $defaults),
            'saveTask' => count($tasks) === 1 ? $this->taskRegistry->keyFor(array_key_first($tasks)) : '',
        ];
    }

    /**
     * Whether a set value differs from its field's default, which the dot on the options button
     * says. A preset that sets the defaults, such as Standard Fix, changes nothing, so a value is
     * compared with its default, as a checkbox's true with the default's 1.
     *
     * @param array<string, mixed> $known
     * @param array<string, mixed> $defaults
     */
    private static function differsFromTheDefaults(array $known, array $defaults): bool
    {
        foreach ($known as $key => $value) {
            if (!array_key_exists($key, $defaults) || $defaults[$key] != $value) {
                return true;
            }
        }

        return false;
    }

    /** What a field one kind alone takes says about the other kind. */
    private static function reachNote(SubtitleOrigin $only): string
    {
        return $only === SubtitleOrigin::External
            ? 'It applies to external files, and embedded tracks keep the default.'
            : 'It applies to embedded tracks.';
    }

    /**
     * The presets of these tasks with the values of the shown fields. A preset that sets none
     * of them is left out, because choosing it would change nothing here. Presets of more than
     * one task are listed task by task under each task's label, so two of one name stay apart.
     *
     * @param list<string> $taskKeys
     * @param list<string> $keys
     * @return list<StepPreset>
     */
    private function presetsOf(array $taskKeys, array $keys): array
    {
        $listed = $this->presets->listAll()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $this->logger->warning(NameMark::fromStars('*Edit Subtitles* lists no presets: ') . $listed->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return [];
        }

        $byTask = array_fill_keys($taskKeys, []);
        /** @var TaskPreset $preset */
        foreach ($listed->getValue() as $preset) {
            if (!isset($byTask[$preset->taskKey])) {
                continue;
            }
            $options = array_intersect_key($preset->options, array_flip($keys));
            if ($options === []) {
                continue;
            }
            $task = $this->taskRegistry->nameOf($preset->taskKey);
            $byTask[$preset->taskKey][] = [
                'id' => $preset->id,
                'name' => $preset->presetName,
                'task' => $task,
                'options' => $options,
                'menu' => TaskPresetMenuOption::of($preset, group: count($taskKeys) > 1 ? $task : null),
            ];
        }

        return array_merge(...array_values($byTask));
    }

    /**
     * The preset the menu shows: the chosen one while the values are still its values,
     * `custom` once they differ, and an empty string for the defaults.
     *
     * @param list<StepPreset> $presets
     * @param array<string, mixed> $values
     */
    private static function chosenPreset(array $presets, array $values, string $chosen): string
    {
        if ($values === []) {
            return '';
        }
        foreach ($presets as $preset) {
            if ((string) $preset['id'] === $chosen && self::sameValues($preset['options'], $values)) {
                return $chosen;
            }
        }

        return 'custom';
    }

    /**
     * Whether two sets of values match, reading numbers and switches as a form sends them.
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private static function sameValues(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || self::normalized($value) !== self::normalized($right[$key])) {
                return false;
            }
        }

        return true;
    }

    private static function normalized(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => implode(',', array_map(Cast::toString(...), $value)),
            is_numeric($value) => (string) Cast::toFloat($value),
            default => Cast::toString($value),
        };
    }
}
