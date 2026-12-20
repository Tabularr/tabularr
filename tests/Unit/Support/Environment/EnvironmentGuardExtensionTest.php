<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Environment;

use App\Config\Cli\RunEnvironment;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * A variable a test leaves in the environment is gone before the next test, because a hundred
 * classes share one process in a landing, and a task reads which run it is from the environment.
 */
final class EnvironmentGuardExtensionTest extends TestCase
{
    private const string KEPT = 'TABULARR_TEST_KEPT_BY_THE_CLASS';

    public static function setUpBeforeClass(): void
    {
        putenv(self::KEPT . '=class');
    }

    public static function tearDownAfterClass(): void
    {
        putenv(self::KEPT);
    }

    public function testATestLeavesVariablesBehind(): void
    {
        putenv('TASK_ID=70f261a3');
        putenv('TASK_HANDLE=import-files');
        putenv(RunEnvironment::WRITES_LOG_FILE . '=0');
        putenv(self::KEPT . '=changed by a test');

        self::assertSame('70f261a3', getenv('TASK_ID'));
    }

    #[Depends('testATestLeavesVariablesBehind')]
    public function testTheNextTestFindsNoneOfThem(): void
    {
        self::assertFalse(getenv('TASK_ID'));
        self::assertFalse(getenv('TASK_HANDLE'));
        self::assertFalse(getenv(RunEnvironment::WRITES_LOG_FILE));
        self::assertSame('class', getenv(self::KEPT), 'What the class set for its tests stays.');
    }
}
