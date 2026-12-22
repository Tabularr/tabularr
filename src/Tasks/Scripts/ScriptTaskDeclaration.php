<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\RowReference;
use App\Core\ValueCatalog;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Contracts\TrackReplacement;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * A script task's class and its `#[Task]` attribute, as the probe answers them.
 *
 * {@see toArray()} writes every attribute argument with each enum by its value, which is the
 * JSON a probe prints and `script_tasks` stores. {@see fromArray()} reads it back and refuses
 * an unknown argument or a value of the wrong type, so a stored declaration builds the same
 * definition the script's own attribute does, in a process that never loads the script.
 */
final readonly class ScriptTaskDeclaration
{
    public function __construct(public string $className, public Task $task) {}

    /** @return array{class: string, task: array<string, mixed>} */
    public function toArray(): array
    {
        $task = [];
        foreach (self::parameters() as $parameter) {
            $task[$parameter->getName()] = self::plain($this->task->{$parameter->getName()});
        }

        return ['class' => $this->className, 'task' => $task];
    }

    /**
     * The declaration an array from {@see toArray()} holds.
     *
     * @param array<mixed> $data
     * @return Result<self>
     */
    public static function fromArray(array $data): Result
    {
        $className = $data['class'] ?? null;
        $values = $data['task'] ?? null;
        if (!is_string($className) || $className === '' || !is_array($values)) {
            return self::refusal('The declaration holds no class name and task.');
        }

        $arguments = [];
        foreach (self::parameters() as $parameter) {
            $name = $parameter->getName();
            if (!array_key_exists($name, $values)) {
                if (!$parameter->isDefaultValueAvailable()) {
                    return self::refusal('The declaration of ' . $className . ' has no ' . $name . '.');
                }
                continue;
            }
            $value = self::typed($name, $values[$name]);
            if (!self::matches($parameter, $value)) {
                return self::refusal('The declaration of ' . $className . ' has a ' . $name . ' of the wrong type.');
            }
            $arguments[$name] = $value;
            unset($values[$name]);
        }
        if ($values !== []) {
            return self::refusal('The declaration of ' . $className . ' has the unknown arguments ' . implode(', ', array_map(strval(...), array_keys($values))) . '.');
        }

        // Each argument matched its parameter's type above, so building the attribute cannot fail.
        $task = (new ReflectionClass(Task::class))->newInstanceArgs($arguments);

        return Result::successWithObject(new self($className, $task), 'Read the declaration of ' . LogText::name($className) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The definition the declaration describes, as the registry builds a built-in task's.
     *
     * @param string|null $scriptFile The file that declares it, which makes the definition a script's.
     */
    public function definition(?string $scriptFile = null): TaskDefinition
    {
        return TaskRegistry::fromAttribute($this->className, $this->task, $scriptFile);
    }

    /** @return list<\ReflectionParameter> */
    private static function parameters(): array
    {
        return (new ReflectionMethod(Task::class, '__construct'))->getParameters();
    }

    /**
     * The value with each enum replaced by its backing value, or a pure enum by its name, and a
     * staged adjustment by its kind and parameters, as JSON carries it.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof StagedAdjustment) {
            return ['kind' => $value->kind->value, 'parameters' => $value->parameters];
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if (is_array($value)) {
            return array_map(self::plain(...), $value);
        }

        return $value;
    }

    /**
     * The staged adjustment a plain value stands for: a known kind with parameters that are each a
     * string or a boolean. Any other value is returned as it is, which the type check refuses.
     */
    private static function stagedAdjustment(mixed $value): mixed
    {
        // A list of adjustments, one button each, reads back entry by entry.
        if (is_array($value) && array_is_list($value) && $value !== []) {
            return array_map(self::stagedAdjustment(...), $value);
        }
        if (!is_array($value) || !is_string($value['kind'] ?? null) || !is_array($value['parameters'] ?? [])) {
            return $value;
        }
        $kind = StagedAdjustmentKind::tryFrom($value['kind']);
        $parameters = [];
        foreach ($value['parameters'] ?? [] as $name => $parameter) {
            if (!is_string($name) || (!is_string($parameter) && !is_bool($parameter))) {
                return $value;
            }
            $parameters[$name] = $parameter;
        }

        return $kind !== null ? new StagedAdjustment($kind, $parameters) : $value;
    }

    /** The argument a plain value stands for: the enum cases and the staged adjustment the attribute's arguments hold. */
    private static function typed(string $name, mixed $value): mixed
    {
        return match ($name) {
            'resultProfile' => is_string($value) ? (TaskResultProfile::tryFrom($value) ?? $value) : $value,
            'reportUnit' => is_string($value) ? (ReportUnit::tryFrom($value) ?? $value) : $value,
            'schedulable' => is_string($value) ? (Schedulable::tryFrom($value) ?? $value) : $value,
            'triggerable' => is_string($value) ? (Triggerable::tryFrom($value) ?? $value) : $value,
            'stagedAdjustment' => self::stagedAdjustment($value),
            'requiredTools' => is_array($value)
                ? array_map(static fn(mixed $tool): mixed => is_string($tool) ? (ExternalTool::tryFrom($tool) ?? $tool) : $tool, $value)
                : $value,
            'toolsFor' => is_array($value) ? array_map(
                static fn(mixed $tools): mixed => is_array($tools)
                    ? array_map(static fn(mixed $tool): mixed => is_string($tool) ? (ExternalTool::tryFrom($tool) ?? $tool) : $tool, $tools)
                    : $tools,
                $value,
            ) : $value,
            'optionsSchema' => is_array($value) ? array_map(self::typedField(...), $value) : $value,
            'requiredConnections' => is_array($value)
                ? array_map(static fn(mixed $role): mixed => is_string($role) ? (self::connectionRole($role) ?? $role) : $role, $value)
                : $value,
            'connectionKinds' => is_array($value)
                ? array_map(static fn(mixed $kind): mixed => is_string($kind) ? (MediaKind::tryFrom($kind) ?? $kind) : $kind, $value)
                : $value,
            'models' => is_array($value)
                ? array_map(static fn(mixed $model): mixed => is_string($model) ? (TaskModel::tryFrom($model) ?? $model) : $model, $value)
                : $value,
            'replacesTracksWith' => is_string($value) ? (TrackReplacement::tryFrom($value) ?? $value) : $value,
            default => $value,
        };
    }

    /** The connection role a name spells, as {@see plain()} writes it. */
    private static function connectionRole(string $name): ?ConnectionRole
    {
        foreach (ConnectionRole::cases() as $role) {
            if ($role->name === $name) {
                return $role;
            }
        }

        return null;
    }

    /** An option field with the catalog it suggests and the kind of its row ids read back into their cases. */
    private static function typedField(mixed $field): mixed
    {
        if (!is_array($field)) {
            return $field;
        }
        if (is_string($field['suggest'] ?? null)) {
            $field['suggest'] = ValueCatalog::tryFrom($field['suggest']) ?? $field['suggest'];
        }
        if (is_string($field[RowReference::KEY] ?? null)) {
            $field[RowReference::KEY] = RowReference::tryFrom($field[RowReference::KEY]) ?? $field[RowReference::KEY];
        }

        return $field;
    }

    /** Whether the value fits the parameter's declared type, so constructing the attribute cannot fail. */
    private static function matches(\ReflectionParameter $parameter, mixed $value): bool
    {
        // The one argument of more than one type: an adjustment, a list of adjustments, or none.
        if ($parameter->getName() === 'stagedAdjustment') {
            return $value === null || $value instanceof StagedAdjustment
                || (is_array($value) && array_is_list($value) && array_all($value, static fn(mixed $adjustment): bool => $adjustment instanceof StagedAdjustment));
        }
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType) {
            return false;
        }
        if ($value === null) {
            return $type->allowsNull();
        }
        if ($parameter->getName() === 'requiredTools') {
            return is_array($value) && array_filter($value, static fn(mixed $tool): bool => !$tool instanceof ExternalTool) === [];
        }
        if ($parameter->getName() === 'toolsFor') {
            return is_array($value) && array_filter(
                $value,
                static fn(mixed $tools): bool => !is_array($tools)
                    || array_filter($tools, static fn(mixed $tool): bool => !$tool instanceof ExternalTool) !== [],
            ) === [];
        }
        if ($parameter->getName() === 'requiredConnections') {
            return is_array($value) && array_filter($value, static fn(mixed $role): bool => !$role instanceof ConnectionRole) === [];
        }
        if ($parameter->getName() === 'connectionKinds') {
            return is_array($value) && array_filter($value, static fn(mixed $kind): bool => !$kind instanceof MediaKind) === [];
        }
        if ($parameter->getName() === 'models') {
            return is_array($value) && array_filter($value, static fn(mixed $model): bool => !$model instanceof TaskModel) === [];
        }

        return match ($type->getName()) {
            'bool' => is_bool($value),
            'int' => is_int($value),
            'string' => is_string($value),
            'array' => is_array($value),
            default => is_object($value) && is_a($value, $type->getName()),
        };
    }

    /** @return Result<self> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
