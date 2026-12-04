<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\Tasks\Execution\TaskRegistry;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\TaskKeyMustNotBeSpelledRule;

/**
 * Pins the rule on a fixture tree with its own lock, and its declaring parameters against
 * the real constructors.
 *
 * @extends RuleTestCase<TaskKeyMustNotBeSpelledRule>
 */
final class TaskKeyMustNotBeSpelledRuleTest extends RuleTestCase
{
    private const string FIXTURE_ROOT = __DIR__ . '/../../PHPStan/data/task-key-must-not-be-spelled';

    protected function getRule(): Rule
    {
        return new TaskKeyMustNotBeSpelledRule(self::createReflectionProvider(), self::FIXTURE_ROOT . '/task-keys.json', self::FIXTURE_ROOT);
    }

    public function testFlagsEveryKeyOutsideItsDeclarationAndTheExemptions(): void
    {
        $this->analyse(
            [
                self::FIXTURE_ROOT . '/src/Tasks/DeclaredTask.php',
                self::FIXTURE_ROOT . '/src/Tasks/Registry.php',
                self::FIXTURE_ROOT . '/src/Tasks/Execution/TaskRegistry.php',
                self::FIXTURE_ROOT . '/src/Connections/Module.php',
                self::FIXTURE_ROOT . '/src/Web/Queries.php',
                self::FIXTURE_ROOT . '/src/Core/Database/Migration/Steps/V1Fixture.php',
                self::FIXTURE_ROOT . '/src/Core/Database/Schema/SchemaFixture.php',
                self::FIXTURE_ROOT . '/bin/run.php',
                self::FIXTURE_ROOT . '/Outside/Script.php',
            ],
            [
                [self::message('aaaa1111', 'declared-task'), 12],
                [self::message('bbbb2222', 'system-task'), 21],
                [self::message('eeee5555', 'removed-task'), 9],
                [self::message('bbbb2222', 'system-task'), 15],
                [self::message('aaaa1111', 'declared-task'), 11],
                [self::message('aaaa1111', 'declared-task'), 7],
                [self::message('eeee5555', 'removed-task'), 11],
                [self::message('bbbb2222', 'system-task'), 3],
            ],
        );
    }

    /** A renamed constructor parameter would turn an allowed declaration into a report. */
    public function testEachDeclaringParameterIsARealConstructorParameter(): void
    {
        foreach (TaskKeyMustNotBeSpelledRule::DECLARING_PARAMETERS as $class => $parameters) {
            $names = array_map(
                static fn(\ReflectionParameter $parameter): string => $parameter->getName(),
                (new \ReflectionMethod($class, '__construct'))->getParameters(),
            );
            foreach ($parameters as $parameter) {
                self::assertContains($parameter, $names, $class);
            }
        }
    }

    public function testTheRegistryHoldsTheRetiredConstant(): void
    {
        self::assertTrue((new \ReflectionClass(TaskRegistry::class))->hasConstant(TaskKeyMustNotBeSpelledRule::RETIRED_CONSTANT));
    }

    private static function message(string $key, string $name): string
    {
        return \sprintf(
            '"%s" spells the key of the task issued as %s. Name the task by its class through TaskRegistry::keyFor(), or by a role in TaskKeyRoles. See CODING_STANDARDS.md "Task identity".',
            $key,
            $name,
        );
    }
}
