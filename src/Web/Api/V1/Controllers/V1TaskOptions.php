<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Resources\OptionKeys;

/**
 * Checks the `options` a v1 launch or a v1 preset sends against its task.
 *
 * {@see LaunchOptionSanitizer::sanitize()} drops an option the task does not declare and
 * coerces a value to its type. Over the API a dropped `dryRun`, or `"dry_run": "y"` read as
 * false, would run the task for real, so the request is refused instead.
 */
final class V1TaskOptions
{
    public function __construct(
        private readonly LaunchOptionSanitizer $sanitizer,
        private readonly TaskPresetOptionsValidator $validator,
        private readonly OptionKeys $optionKeys,
    ) {}

    /**
     * The problem naming each option the task does not declare, or null.
     *
     * @param array<mixed> $options
     */
    public function undeclared(TaskDefinition $definition, array $options): ?Problem
    {
        $undeclared = $this->sanitizer->undeclared($options, $definition);
        if ($undeclared === []) {
            return null;
        }
        $errors = array_map(
            static fn(string $key): FieldError => new FieldError(FieldError::pointer('options', $key), 'unknown_field', sprintf('%s is not an option of this task.', $key)),
            $undeclared,
        );

        return new Problem(ErrorCode::ValidationFailed, sprintf('The task takes the options %s.', implode(', ', $this->sanitizer->declaredKeys($definition))), $errors);
    }

    /**
     * The options as the task stores them, each library and connection key as its row id, or the
     * problem naming each option the task does not declare, whose key names nothing here, or
     * whose value is not of its type. A patch's `null` removes its option, so it passes.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|Problem
     */
    public function checked(TaskDefinition $definition, array $options, bool $patch = false): array|Problem
    {
        $undeclared = $this->undeclared($definition, $options);
        if ($undeclared !== null) {
            return $undeclared;
        }
        $stored = $this->optionKeys->toServer($definition, $options);
        if ($stored instanceof Problem) {
            return $stored;
        }
        $values = $patch ? array_filter($stored, static fn(mixed $value): bool => $value !== null) : $stored;
        $problems = $this->validator->valueProblems($values, $definition);
        if ($problems === []) {
            return $stored;
        }
        $errors = [];
        foreach ($problems as $key => $message) {
            $errors[] = new FieldError(FieldError::pointer('options', $key), 'invalid', $message);
        }

        return new Problem(ErrorCode::ValidationFailed, 'An option has a value of another type. GET /tasks/{key} gives the type of each option.', $errors);
    }
}
