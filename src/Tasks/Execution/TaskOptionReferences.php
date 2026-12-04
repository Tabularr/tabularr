<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceIndex;
use App\Library\References\ReferenceMatch;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * Takes the row ids out of a task's options for a file, and puts them back where a file is read.
 *
 * It covers every option whose declaration gives a {@see RowReference}. The file holds what the
 * ids name under `references`, beside the options. An id the file holds in an option itself is
 * never used.
 *
 * @phpstan-type PortableOptions array{options: array<string, mixed>, references?: array<string, list<array<string, string|bool>>>}
 */
final readonly class TaskOptionReferences
{
    /** The key of a file's row that holds them. */
    public const string KEY = 'references';

    public function __construct(private TaskRegistry $taskRegistry) {}

    /**
     * The options without row ids, and what the ids name.
     *
     * @param array<string, mixed> $options
     * @param bool $byName whether the file leaves the installation on its own, and names by name alone
     * @return PortableOptions
     */
    public function export(string $taskKey, array $options, ReferenceIndex $index, bool $byName = false): array
    {
        $references = [];
        if ($this->taskRegistry->get($taskKey) === null) {
            // A task that is not here declares nothing, so its row ids leave as rows that are gone.
            foreach ($options as $key => $value) {
                if (self::mustDeclareKind($key) && !self::namesNothing($value)) {
                    $references[$key] = array_map(static fn(int $id): array => [], self::ids($value));
                    unset($options[$key]);
                }
            }
        }
        foreach ($this->fields($taskKey) as $key => [$field, $kind]) {
            if (!array_key_exists($key, $options) || self::namesNothing($options[$key], $field)) {
                continue;
            }
            $references[$key] = array_map(
                static fn(int $id): array => ($byName ? $index->describeByName($kind, $id) : $index->describe($kind, $id))->toArray(),
                self::ids($options[$key]),
            );
            unset($options[$key]);
        }

        return $references === [] ? ['options' => $options] : ['options' => $options, self::KEY => $references];
    }

    /**
     * The options with the ids here of what the file names, what the file names that is left out
     * of a list, and why the whole set cannot be used.
     *
     * A list keeps the members that are here, and one that keeps none cannot be used, because an
     * empty list covers everything. Neither can one value that is not here.
     *
     * @param array<string, mixed> $options
     * @param bool $namesRows whether the file is of a version that names rows, so an option of a
     *        task this installation lacks holds no id
     */
    public function import(string $taskKey, array $options, mixed $references, ReferenceIndex $index, bool $namesRows = true): TaskOptionReferencesRead
    {
        if ($references !== null && !is_array($references)) {
            return TaskOptionReferencesRead::refused('What its options name cannot be read.');
        }
        $references ??= [];
        $leftOut = [];
        $fields = $this->fields($taskKey);
        if ($this->taskRegistry->get($taskKey) === null) {
            $unknown = $references !== [] || (!$namesRows && array_any(array_keys($options), static fn(string $key): bool => self::namesRows($key) && !self::namesNothing($options[$key])));

            return $unknown
                ? TaskOptionReferencesRead::refused('It names something by an option of a task that is not here.')
                : new TaskOptionReferencesRead($options);
        }
        foreach (array_keys($references) as $key) {
            if (!isset($fields[$key])) {
                return TaskOptionReferencesRead::refused('Its task has no option for what “' . $key . '” names.');
            }
        }
        foreach ($fields as $key => [$field, $kind]) {
            $label = 'Its ' . (Cast::toString($field['label'] ?? '') !== '' ? Cast::toString($field['label']) : $key) . ' option';
            if (!array_key_exists($key, $references)) {
                if (array_key_exists($key, $options) && !self::namesNothing($options[$key], $field)) {
                    return TaskOptionReferencesRead::refused(self::holdsIds($label, $kind));
                }
                continue;
            }
            $entries = is_array($references[$key]) ? array_values($references[$key]) : [];
            $ids = [];
            $problems = [];
            foreach ($entries as $entry) {
                $match = $index->find(PortableReference::fromFile($kind, $entry));
                if ($match->isFound()) {
                    $ids[] = $match->id;
                } else {
                    $problems[] = $match->problem;
                }
            }
            $isList = self::isList($field);
            if ($ids === [] || (!$isList && count($entries) !== 1)) {
                return TaskOptionReferencesRead::refused($problems === []
                    ? $label . ' cannot be read.'
                    : $label . ' names ' . ReferenceMatch::joined($problems) . '.');
            }
            foreach ($problems as $problem) {
                $leftOut[] = $label . ' came without ' . $problem . '.';
            }
            $options[$key] = self::stored($field, array_values(array_unique($ids)));
        }

        return new TaskOptionReferencesRead($options, $leftOut);
    }

    /**
     * The options with each row id written as an import writes it, so two sets compare by what
     * they name.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function canonical(string $taskKey, array $options): array
    {
        foreach ($this->fields($taskKey) as $key => [$field]) {
            if (array_key_exists($key, $options) && !self::namesNothing($options[$key], $field)) {
                $options[$key] = self::stored($field, self::ids($options[$key]));
            }
        }

        return $options;
    }

    /**
     * What a page shows for the options that name a library, a connection, or a rename preset. An
     * option that names nothing is not among them.
     *
     * @param array<string, mixed> $options
     * @return array<string, list<string>> by option key
     */
    public function names(string $taskKey, array $options, ReferenceIndex $index): array
    {
        $names = [];
        foreach ($this->fields($taskKey) as $key => [$field, $kind]) {
            if (array_key_exists($key, $options)) {
                $named = self::namesOf($field, $kind, $options[$key], $index);
                if ($named !== []) {
                    $names[$key] = $named;
                }
            }
        }

        return $names;
    }

    /**
     * What a page shows for one option's value, or nothing for one that names no row.
     *
     * @param array<mixed> $field
     * @return list<string>
     */
    public static function namesOf(array $field, RowReference $kind, mixed $value, ReferenceIndex $index): array
    {
        if ($kind === RowReference::Record || self::namesNothing($value, $field)) {
            return [];
        }

        return array_map(static fn(int $id): string => $index->label($kind, $id), self::ids($value));
    }

    /** Whether an option's key says it holds libraries or connections, whose kind it must declare. */
    public static function mustDeclareKind(string $key): bool
    {
        return preg_match('/(?:^|_)(?:library|connection)_ids?$/', $key) === 1;
    }

    /** Whether an option's key says it holds row ids, for a check that each declares their kind. */
    public static function namesRows(string $key): bool
    {
        return preg_match('/(?:^|_)ids?$/', $key) === 1;
    }

    /**
     * Each option of a task that holds row ids, with its declaration and their kind.
     *
     * @return array<string, array{array<mixed>, RowReference}>
     */
    private function fields(string $taskKey): array
    {
        $definition = $this->taskRegistry->get($taskKey);

        return $definition instanceof TaskDefinition ? self::fieldsOf($definition) : [];
    }

    /** @return array<string, array{array<mixed>, RowReference}> */
    private static function fieldsOf(TaskDefinition $definition): array
    {
        $fields = [];
        foreach (LaunchOptionSanitizer::fieldsByKey($definition) as $key => $field) {
            $kind = RowReference::ofField($field);
            if ($kind !== null) {
                $fields[$key] = [$field, $kind];
            }
        }

        return $fields;
    }

    /**
     * Whether a value names no row: it is blank, zero, or empty, or one of the words a text option
     * takes beside ids.
     *
     * @param array<mixed> $field
     */
    private static function namesNothing(mixed $value, array $field = []): bool
    {
        if (is_array($value)) {
            return array_all($value, static fn(mixed $entry): bool => self::namesNothing($entry));
        }
        $text = trim(Cast::toString($value));

        return $text === '' || $text === '0' || ($field !== [] && RowReference::ofField($field) === RowReference::Record && preg_match('/\d/', $text) !== 1);
    }

    /**
     * The ids a value holds. One that is no id is 0, which names no row.
     *
     * @return list<int>
     */
    private static function ids(mixed $value): array
    {
        $parts = is_array($value) ? array_values($value) : explode(',', Cast::toString($value));
        $ids = [];
        foreach ($parts as $part) {
            if (!self::namesNothing($part)) {
                $text = trim(Cast::toString($part));
                $ids[] = ctype_digit($text) ? (int) $text : 0;
            }
        }

        return $ids;
    }

    /** @param array<mixed> $field */
    private static function isList(array $field): bool
    {
        return in_array($field['type'] ?? 'text', ['tag-input', 'ordered-list'], true);
    }

    /**
     * The value the task's declaration takes for these ids, as a save stores it.
     *
     * @param array<mixed> $field
     * @param list<int> $ids
     * @return list<string>|int|string
     */
    private static function stored(array $field, array $ids): array|int|string
    {
        return match (true) {
            self::isList($field) => array_map(strval(...), $ids),
            ($field['type'] ?? 'text') === 'number' => $ids[0] ?? 0,
            default => implode(',', $ids),
        };
    }

    private static function holdsIds(string $label, RowReference $kind): string
    {
        return $kind === RowReference::Record
            ? $label . ' names a record only the installation that wrote the file has.'
            : $label . ' names a ' . $kind->noun() . ' by a number that means something only on the installation that wrote the file.';
    }
}
