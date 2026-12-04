<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ProcessEnvironmentWriteMustBeOwnedRule;

/**
 * @extends RuleTestCase<ProcessEnvironmentWriteMustBeOwnedRule>
 */
final class ProcessEnvironmentWriteMustBeOwnedRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'putenv() is reserved for the classes that own the process environment. '
        . 'A run\'s state travels through its job row and TaskRunOptions, because every '
        . 'child inherits the environment and a worker keeps it across jobs. '
        . 'See CODING_STANDARDS.md "The process environment".';

    protected function getRule(): Rule
    {
        return new ProcessEnvironmentWriteMustBeOwnedRule(
            ['App\Fixture\ProcessEnvironment\EnvironmentOwner'],
        );
    }

    public function testFlagsAWriteOutsideAnOwnerInEverySpelling(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/process-environment-write-must-be-owned.php'],
            [
                [self::MESSAGE, 19],
                [self::MESSAGE, 20],
                [self::MESSAGE, 31],
            ],
        );
    }

    public function testLeavesCodeOutsideTheConfiguredNamespacesAlone(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/process-environment-write-outside-app.php'],
            [],
        );
    }
}
