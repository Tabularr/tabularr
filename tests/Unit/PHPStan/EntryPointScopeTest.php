<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPUnit\Framework\TestCase;
use Tests\PHPStan\Rules\EntryPointScope;
use Tests\PHPStan\Rules\SourceTree;

final class EntryPointScopeTest extends TestCase
{
    private const array DIRECTORIES = ['web', 'bin'];

    public function testTheEntryPointsAreInScope(): void
    {
        self::assertTrue(EntryPointScope::containsFile('/repo/bin/run.php', self::DIRECTORIES, '/repo'));
        self::assertTrue(EntryPointScope::containsFile('/repo/web/index.php', self::DIRECTORIES, '/repo'));
    }

    public function testApplicationCodeIsOutOfScope(): void
    {
        self::assertFalse(EntryPointScope::containsFile('/repo/src/Web/WebKernel.php', self::DIRECTORIES, '/repo'));
        self::assertFalse(EntryPointScope::containsFile('/repo/tests/Unit/FooTest.php', self::DIRECTORIES, '/repo'));
        self::assertFalse(EntryPointScope::containsFile('/repo/src/Web/Views/layout.php', self::DIRECTORIES, '/repo'));
    }

    public function testACheckoutInsideAFolderNamedWebOrBinPutsOnlyItsEntryPointsInScope(): void
    {
        foreach (['/home/me/web/repo', '/opt/bin/repo'] as $root) {
            self::assertFalse(EntryPointScope::containsFile($root . '/src/Core/Result.php', self::DIRECTORIES, $root));
            self::assertFalse(EntryPointScope::containsFile($root . '/tests/Unit/FooTest.php', self::DIRECTORIES, $root));
            self::assertTrue(EntryPointScope::containsFile($root . '/bin/run.php', self::DIRECTORIES, $root));
            self::assertTrue(EntryPointScope::containsFile($root . '/web/index.php', self::DIRECTORIES, $root));
        }
    }

    public function testSurroundingSlashesAndWindowsSeparatorsAreIgnored(): void
    {
        self::assertTrue(EntryPointScope::containsFile('C:\\repo\\bin\\run.php', ['/bin/'], 'C:/repo'));
        self::assertTrue(EntryPointScope::containsFile('/repo/web/index.php', [DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR], '/repo'));
    }

    public function testNoDirectoriesPutNothingInScope(): void
    {
        self::assertFalse(EntryPointScope::containsFile('/repo/bin/run.php', [], '/repo'));
        self::assertFalse(EntryPointScope::containsFile('/repo/bin/run.php', ['', '/'], '/repo'));
    }

    public function testTheDefaultRootIsThisRepository(): void
    {
        self::assertTrue(EntryPointScope::containsFile(SourceTree::repositoryRoot() . '/bin/run.php', self::DIRECTORIES));
        self::assertFileExists(SourceTree::repositoryRoot() . '/bin/run.php');
        self::assertFileExists(SourceTree::repositoryRoot() . '/web/index.php');
    }
}
