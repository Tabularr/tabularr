<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\OptionValueShape;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * Filters per-run options down to the ones a task declares, coerced to their declared type
 * and clamped to any declared range. Every front door that takes per-run options uses it:
 * {@see TaskHandler::launch()} for the UI, the API and webhooks, and the two CLI executors
 * for `bin/run.php --option`.
 */
final class LaunchOptionSanitizer
{
    /** The declared types whose value is a list. */
    private const array LIST_TYPES = ['tag-input', 'ordered-list'];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Keep the keys the task declares and coerce each to its declared type.
     *
     * The task's `optionsSchema`, plus the master fields when it has them, is the whitelist.
     * A key the task never declared is logged and dropped, so a caller's typo cannot inject
     * arbitrary CliOptions.
     *
     * Coercion is total, because HTTP and the command line give strings or scalars, a
     * preset gives JSON, and a task reads real types. A `tag-input` given `3` reaches the
     * task as `["3"]` rather than a scalar it reads as absent. An out-of-range number
     * clamps rather than failing the launch, and every adjustment is logged.
     *
     * @param array<mixed> $raw
     * @return array<string, mixed>
     */
    public function sanitize(array $raw, TaskDefinition $definition): array
    {
        $schema = self::fieldsByKey($definition);

        $clean = [];
        foreach ($raw as $key => $value) {
            $optionKey = is_string($key) ? $key : (string) $key;
            $field = $schema[$optionKey] ?? null;
            if ($field === null) {
                $this->logger->warning(sprintf(
                    'Dropping option "%s": task %s does not declare it.',
                    $optionKey,
                    LogText::name($definition->getLabel()),
                ), LogCategory::forClass(self::class));
                continue;
            }

            $clean[$optionKey] = $this->coerceOption($optionKey, $field, $value, $definition->getLabel());
        }

        return $clean;
    }

    /**
     * The keys of $raw the task does not declare, which {@see sanitize()} would drop.
     *
     * @param array<mixed> $raw
     * @return list<string>
     */
    public function undeclared(array $raw, TaskDefinition $definition): array
    {
        $schema = self::fieldsByKey($definition);

        $undeclared = [];
        foreach (array_keys($raw) as $key) {
            if (!isset($schema[(string) $key])) {
                $undeclared[] = (string) $key;
            }
        }

        return $undeclared;
    }

    /**
     * Every option key the task declares, sorted, for a message that names them.
     *
     * @return list<string>
     */
    public function declaredKeys(TaskDefinition $definition): array
    {
        $keys = array_map('strval', array_keys(self::fieldsByKey($definition)));
        sort($keys);

        return $keys;
    }

    /**
     * Every option field this task accepts, keyed by option key: its own schema plus the
     * shared master fields when it has them. {@see TaskPresetOptionsValidator} reads it too.
     *
     * @return array<string, array<mixed>>
     */
    public static function fieldsByKey(TaskDefinition $definition): array
    {
        // A task with the master section off may still opt into individual master keys.
        // MasterOptions owns those too, so they keep the master field's type and its place
        // in the option chain.
        $fields = array_merge(
            array_values($definition->getOptionsSchema()),
            $definition->getMasterOptionsSchema(),
        );

        $byKey = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = trim(Cast::toString($field['key'] ?? ''));
            if ($key !== '') {
                $byKey[$key] = $field;
            }
        }

        return $byKey;
    }

    /**
     * How `bin/run.php --option` reads each key this task accepts: a list for a list type, a
     * scalar for a checkbox or a number, and the value as written for the rest, which
     * {@see coerceOption()} keeps as text.
     *
     * @return array<string, OptionValueShape>
     */
    public static function valueShapes(TaskDefinition $definition): array
    {
        return array_map(
            static function (array $field): OptionValueShape {
                $type = self::typeOf($field);

                return match (true) {
                    in_array($type, self::LIST_TYPES, true) => OptionValueShape::List,
                    $type === 'checkbox', $type === 'number' => OptionValueShape::Scalar,
                    default => OptionValueShape::Text,
                };
            },
            self::fieldsByKey($definition),
        );
    }

    /**
     * A missing `type` renders as a text box in the picker, so it is treated as text here too
     * rather than guessed differently on the server.
     *
     * @param array<mixed> $field
     */
    private static function typeOf(array $field): string
    {
        return trim(Cast::toString($field['type'] ?? 'text'));
    }

    /**
     * @param array<mixed> $field
     */
    private function coerceOption(string $key, array $field, mixed $value, string $taskLabel): mixed
    {
        $type = self::typeOf($field);

        return match (true) {
            $type === 'checkbox' => Cast::toBool($value),
            $type === 'number' => $this->coerceNumber($key, $field, $value, $taskLabel),
            $type === 'date' => $this->coerceDate($key, $value, $taskLabel),
            in_array($type, self::LIST_TYPES, true) => $this->coerceList($value),
            default => Cast::toString($value),
        };
    }

    /**
     * An int unless the field declares a fractional `step`. The schema says whether a knob
     * is a count or a ratio, so nothing is inferred from the posted value, where `0.5` for
     * an int field would otherwise mean something different from `0`.
     *
     * @param array<mixed> $field
     */
    private function coerceNumber(string $key, array $field, mixed $value, string $taskLabel): int|float
    {
        $step = isset($field['step']) ? Cast::toFloat($field['step']) : 1.0;
        $isFloat = fmod($step, 1.0) !== 0.0;

        $number = $isFloat ? Cast::toFloat($value) : Cast::toInt($value);

        $clamped = $number;
        if (isset($field['min'])) {
            $min = $isFloat ? Cast::toFloat($field['min']) : Cast::toInt($field['min']);
            $clamped = max($min, $clamped);
        }
        if (isset($field['max'])) {
            $max = $isFloat ? Cast::toFloat($field['max']) : Cast::toInt($field['max']);
            $clamped = min($max, $clamped);
        }

        if ($clamped !== $number) {
            $this->logger->warning(sprintf(
                'Clamped option "%s" for task %s: %s -> %s.',
                $key,
                LogText::name($taskLabel),
                Cast::toString($number),
                Cast::toString($clamped),
            ), LogCategory::forClass(self::class));
        }

        return $clamped;
    }

    /**
     * A calendar date as `YYYY-MM-DD`, or blank. Anything else becomes blank, because a task
     * reads blank as no date and a wrong date would answer a question nobody asked.
     */
    private function coerceDate(string $key, mixed $value, string $taskLabel): string
    {
        $text = trim(Cast::toString($value));
        if ($text === '' || self::isCalendarDate($text)) {
            return $text;
        }

        $this->logger->warning(sprintf(
            'Cleared option "%s" for task %s: "%s" is not a date in the form YYYY-MM-DD.',
            $key,
            LogText::name($taskLabel),
            $text,
        ), LogCategory::forClass(self::class));

        return '';
    }

    /** True for a real calendar date written `YYYY-MM-DD`. */
    public static function isCalendarDate(string $text): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text;
    }

    /** @return list<string> */
    private function coerceList(mixed $value): array
    {
        // The picker posts an array, while a webhook query string or a hand-written API call
        // sends "en,eng", and `--option ids=3` parses to the int 3. All are normalized to
        // the list the tasks read.
        $items = is_array($value)
            ? $value
            : explode(',', Cast::toString($value));

        return Cast::toTrimmedNonEmptyStringList($items);
    }
}
