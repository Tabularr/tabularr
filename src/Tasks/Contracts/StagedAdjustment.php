<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\ScriptTaskApi;

/**
 * The adjustment a task's output offers while it waits in Staged Files, as the task's #[Task]
 * attribute declares it: a {@see StagedAdjustmentKind} and that kind's parameters, and no code.
 *
 * ```php
 * stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::Timeline, [
 *     'label' => 'Adjust Cuts', 'mark' => 'cut', 'marks' => 'cuts', 'adds' => true, 'keyframes' => true,
 * ]),
 * ```
 *
 * Every task that declares `stagesOutput` declares one, None included, and
 * `StagedAdjustmentDeclarationTest` fails a task that declares none or gives a kind a parameter
 * it does not take, so each task offers its adjustment through the one shared way of its kind.
 */
#[ScriptTaskApi("The attribute's stagedAdjustment takes it.")]
final readonly class StagedAdjustment
{
    /** @param array<string, string|bool> $parameters */
    public function __construct(
        public StagedAdjustmentKind $kind,
        public array $parameters = [],
    ) {}

    /** The text parameter `$name`, or an empty string when it is not given. */
    public function text(string $name): string
    {
        $value = $this->parameters[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /** Whether the parameter `$name` is given as true. */
    public function flag(string $name): bool
    {
        return ($this->parameters[$name] ?? false) === true;
    }

    /**
     * What is wrong with the declaration, one sentence each, or none: a parameter the kind needs
     * and that is missing, and a parameter the kind does not take.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $takes = $this->kind->parameters();
        $problems = [];
        foreach ($takes as $name => $required) {
            if ($required && !array_key_exists($name, $this->parameters)) {
                $problems[] = sprintf('A %s adjustment needs the parameter %s.', $this->kind->value, $name);
            }
        }
        foreach (array_keys($this->parameters) as $name) {
            if (!array_key_exists($name, $takes)) {
                $problems[] = sprintf('A %s adjustment takes no parameter %s.', $this->kind->value, $name);
            }
        }

        return $problems;
    }

    /**
     * The declaration as the Staged Files page and the task list read it.
     *
     * @return array{kind: string, parameters: array<string, string|bool>}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'parameters' => $this->parameters];
    }
}
