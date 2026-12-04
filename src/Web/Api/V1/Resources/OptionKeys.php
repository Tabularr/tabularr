<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\Problem;

/**
 * The libraries and connections a task's options name, by key in v1 and by row id where a
 * launch or a preset stores them. The API names a library and a connection by its key alone,
 * so a caller sends keys and reads keys. See docs/API.md "Launching a task".
 */
final readonly class OptionKeys
{
    /** The kinds the API names by key. */
    private const array BY_KEY = [RowReference::Library, RowReference::Connection];

    /** The types whose value is a list. */
    private const array LIST_TYPES = ['tag-input', 'ordered-list'];

    public function __construct(
        private ReferenceDirectory $directory,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The options with each key a caller sent as the row id it names, or the problem naming a
     * key nothing here has or a value that is not a key. A `null` stays, for a patch to read.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|Problem
     */
    public function toServer(TaskDefinition $definition, array $options): array|Problem
    {
        $index = null;
        $errors = [];
        foreach (self::fields($definition) as $key => [$kind, $isList]) {
            if (!array_key_exists($key, $options) || $options[$key] === null) {
                continue;
            }
            $index ??= $this->index();
            if ($index === null) {
                return new Problem(ErrorCode::InternalError, 'The libraries and connections could not be read. The log names the request ID.');
            }
            $value = $options[$key];
            if ($isList && (!is_array($value) || !array_is_list($value))) {
                $errors[] = new FieldError(FieldError::pointer('options', $key), 'invalid', sprintf('%s is a list of %s keys.', $key, $kind->noun()));
                continue;
            }
            $ids = [];
            foreach ($isList ? $value : [$value] as $position => $named) {
                $pointer = $isList ? FieldError::pointer('options', $key, (string) $position) : FieldError::pointer('options', $key);
                $id = is_string($named) && $named !== '' ? self::idOf($index, $kind, $named) : null;
                if ($id === null) {
                    $errors[] = is_string($named)
                        ? new FieldError($pointer, 'unknown_value', sprintf('No %s has the key %s. %s lists each key.', $kind->noun(), $named, self::listedAt($kind)))
                        : new FieldError($pointer, 'invalid', sprintf('%s names a %s by its key, as %s lists it.', $key, $kind->noun(), self::listedAt($kind)));
                    continue;
                }
                $ids[] = $id;
            }
            $options[$key] = $isList ? array_map('strval', $ids) : ($ids[0] ?? null);
        }

        return $errors === [] ? $options : new Problem(ErrorCode::ValidationFailed, 'An option names a library or a connection by a key nothing here has, or not by its key.', $errors);
    }

    /**
     * The options with each library and connection row id as its key, and null for one removed
     * since. Options of a task that is not here pass as they are.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function toCaller(string $taskKey, array $options): array
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return $options;
        }
        $index = null;
        foreach (self::fields($definition) as $key => [$kind, $isList]) {
            $value = $options[$key] ?? null;
            if ($value === null || $value === [] || $value === '' || $value === 0) {
                continue;
            }
            $index ??= $this->index();
            if ($index === null) {
                return $options;
            }
            $keyOf = static function (mixed $id) use ($index, $kind): ?string {
                $reference = is_numeric($id) ? $index->describe($kind, (int) $id) : null;

                return $reference === null || $reference->key === '' ? null : $reference->key;
            };
            $options[$key] = $isList && is_array($value) ? array_map($keyOf, array_values($value)) : $keyOf($value);
        }

        return $options;
    }

    /**
     * Each option of the task that holds library or connection row ids, with its kind and whether
     * it holds a list.
     *
     * @return array<string, array{RowReference, bool}>
     */
    private static function fields(TaskDefinition $definition): array
    {
        $fields = [];
        foreach (LaunchOptionSanitizer::fieldsByKey($definition) as $key => $field) {
            $kind = RowReference::ofField($field);
            if ($kind !== null && in_array($kind, self::BY_KEY, true)) {
                $fields[$key] = [$kind, in_array($field['type'] ?? '', self::LIST_TYPES, true)];
            }
        }

        return $fields;
    }

    private static function idOf(ReferenceIndex $index, RowReference $kind, string $key): ?int
    {
        $match = $index->find(new PortableReference($kind, $key, ''));

        return $match->isFound() ? $match->id : null;
    }

    private static function listedAt(RowReference $kind): string
    {
        return $kind === RowReference::Library ? 'GET /libraries' : 'GET /connections';
    }

    private function index(): ?ReferenceIndex
    {
        $index = $this->directory->index()->log($this->resultHandler, __METHOD__);

        return $index->isFailure() ? null : $index->getValue();
    }
}
