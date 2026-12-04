<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\IsWritableMustNotDecideRule;

/** @extends RuleTestCase<IsWritableMustNotDecideRule> Pins both spellings, the global call, and each allowlisted caller. */
final class IsWritableMustNotDecideRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'Ask App\Core\Files\DirectoryWriteProbe whether the app may write here. '
        . 'is_writable() answers no for a folder on a Windows share that takes writes.';

    protected function getRule(): Rule
    {
        return new IsWritableMustNotDecideRule(
            self::getContainer()->getByType(ReflectionProvider::class),
            str_replace('\\', '/', dirname(__DIR__, 2) . '/PHPStan/data/is-writable'),
        );
    }

    public function testEveryCallInTheSourceTreeFires(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/is-writable/src/Feature/Checker.php'], [
            [self::MESSAGE, 9], [self::MESSAGE, 10], [self::MESSAGE, 11],
        ]);
    }

    public function testTheAllowlistAndFilesOutsideTheSourceTreeDoNotFire(): void
    {
        $root = __DIR__ . '/../../PHPStan/data/is-writable/';
        $this->analyse([
            $root . 'src/Core/Database/SqliteConnectionFactory.php',
            $root . 'src/Core/Process/ToolPathTrust.php',
            $root . 'outside.php',
        ], []);
    }

    /** Each allowlisted path names a real source file with a reason. */
    public function testTheAllowlistNamesRealSourceFiles(): void
    {
        $repository = dirname(__DIR__, 3);
        /** @var array<string, string> $allowlist */
        $allowlist = (new \ReflectionClassConstant(IsWritableMustNotDecideRule::class, 'ALLOWLIST'))->getValue();
        foreach ($allowlist as $path => $reason) {
            self::assertFileExists($repository . '/src/' . $path);
            self::assertNotSame('', trim($reason), $path);
        }
    }
}
