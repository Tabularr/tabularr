<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ScriptTaskApiOnlyRule;

/**
 * Pins the rule on a fixture folder of scripts and on a file outside every listed folder.
 *
 * @extends RuleTestCase<ScriptTaskApiOnlyRule>
 */
final class ScriptTaskApiOnlyRuleTest extends RuleTestCase
{
    private const string FIXTURES = __DIR__ . '/../../PHPStan/data/script-task-api-only';

    protected function getRule(): Rule
    {
        return new ScriptTaskApiOnlyRule(self::createReflectionProvider(), ['scripts'], self::FIXTURES);
    }

    public function testAScriptNamesBuiltInsThePublicSetAndItsOwnFolder(): void
    {
        $this->analyse([self::FIXTURES . '/scripts/Passing.php', self::FIXTURES . '/scripts/Sibling.php'], []);
    }

    public function testAScriptNamingAnyOtherClassOrFunctionIsReported(): void
    {
        $this->analyse([self::FIXTURES . '/scripts/Failing.php'], [
            ['App\Core\Utils\RowCast is not in the public set of script tasks. A script names PHP built-ins, classes marked #[ScriptTaskApi] and classes in its own folder.', 16],
            ['PhpParser\Node\Name is not in the public set of script tasks. A script names PHP built-ins, classes marked #[ScriptTaskApi] and classes in its own folder.', 14],
            ['The function DI\string is not a PHP built-in, and a script task calls built-in functions only.', 16],
        ]);
    }

    public function testAFileOutsideTheListedFoldersIsNotChecked(): void
    {
        $this->analyse([self::FIXTURES . '/Outside.php'], []);
    }

    /** The example script is the first proof folder, so the rule checks it on every run. */
    public function testTheExampleFolderIsListed(): void
    {
        self::assertContains('examples/script-tasks', ScriptTaskApiOnlyRule::FOLDERS);
        self::assertDirectoryExists(__DIR__ . '/../../../examples/script-tasks');
    }

    /** The Find folder proves that built-in tasks hold to the same contract as a script. */
    public function testTheFindFolderIsListed(): void
    {
        self::assertContains('src/Tasks/User/Find', ScriptTaskApiOnlyRule::FOLDERS);
        self::assertDirectoryExists(__DIR__ . '/../../../src/Tasks/User/Find');
    }
}
