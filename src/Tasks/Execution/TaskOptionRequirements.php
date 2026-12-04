<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Execution\Models\TaskDefinition;

/** Checks the effective options before either launch path creates a run. */
final class TaskOptionRequirements
{
    /** Lists need a nonblank item, numbers must be positive, and text must be nonblank. */
    public static function isSet(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    return true;
                }
            }
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value > 0;
        }

        return is_string($value) && trim($value) !== '';
    }

    /** @param array<string, mixed> $overrides */
    public static function refusal(TaskDefinition $definition, array $overrides): ?string
    {
        $options = $overrides;
        foreach ($definition->getDefaultOptions() as $key => $value) {
            if (is_string($key) && !array_key_exists($key, $options)) {
                $options[$key] = $value;
            }
        }
        $required = $definition->getRequiresOneOf();
        if ($required !== [] && !array_any($required, static fn(string $key): bool => self::isSet($options[$key] ?? null))) {
            return $definition->getLabel() . ' cannot run until one of its options is set.';
        }
        $class = $definition->getClassName();

        return is_subclass_of($class, TaskOptionValidator::class) ? $class::optionRefusal($options) : null;
    }
}
