<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * The compiled PHP the gate keeps in a tree's `var/local/opcache` is emptied at the start of a
 * landing or a check when it is older than a week or larger than its limit, because nothing
 * else removes it and a worktree's copy grew to 187 MB.
 */
final class GateCompiledTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int DAY = 86_400;

    private string $tree = '';
    private string $folder = '';

    protected function setUp(): void
    {
        $this->tree = str_replace('\\', '/', $this->createTemporaryDirectory('gate-compiled'));
        $this->folder = $this->tree . '/var/local/opcache';
    }

    public function testTheFolderIsTheTreesOwnUnderVarLocal(): void
    {
        self::assertSame($this->folder, \GateTests::compiledFolder($this->tree));
    }

    public function testAFreshFolderThatFitsIsKept(): void
    {
        $now = 1_800_000_000;
        $this->compiled(stampedAt: $now - 2 * self::DAY, bytes: 1024);

        self::assertNull(\GateTests::boundCompiled($this->tree, $now, 4096));
        self::assertFileExists($this->folder . '/abc/tools/file.php.bin');
    }

    public function testAFolderOlderThanAWeekIsEmptied(): void
    {
        $now = 1_800_000_000;
        $this->compiled(stampedAt: $now - 8 * self::DAY, bytes: 1024);

        $said = \GateTests::boundCompiled($this->tree, $now, 4096);

        self::assertNotNull($said);
        self::assertStringContainsString('older than 7 days', $said);
        self::assertFileDoesNotExist($this->folder . '/abc/tools/file.php.bin');
        self::assertDirectoryExists($this->folder, 'the folder stays for the next test process');
        self::assertNull(\GateTests::boundCompiled($this->tree, $now + self::DAY, 4096), 'the emptying starts the week again');
    }

    public function testAFolderLargerThanTheLimitIsEmptied(): void
    {
        $now = 1_800_000_000;
        $this->compiled(stampedAt: $now - self::DAY, bytes: 8192);

        $said = \GateTests::boundCompiled($this->tree, $now, 4096);

        self::assertNotNull($said);
        self::assertStringContainsString('larger than', $said);
        self::assertFileDoesNotExist($this->folder . '/abc/tools/file.php.bin');
    }

    public function testAFolderWithoutItsStampIsOfUnknownAgeAndIsEmptied(): void
    {
        $now = 1_800_000_000;
        $this->compiled(stampedAt: null, bytes: 16);

        self::assertNotNull(\GateTests::boundCompiled($this->tree, $now, 4096));
        self::assertFileDoesNotExist($this->folder . '/abc/tools/file.php.bin');
    }

    public function testATreeWithoutTheFolderHasNothingToEmptyAndGetsNoFolder(): void
    {
        self::assertNull(\GateTests::boundCompiled($this->tree, 1_800_000_000, 4096));
        self::assertDirectoryDoesNotExist($this->tree . '/var', 'a landing\'s tree may not be checked out yet, and the gate refuses a folder in its place');
    }

    public function testTheFolderTheFirstTestProcessMakesStartsItsWeek(): void
    {
        $now = 1_800_000_000;

        self::assertSame($this->folder, \GateTests::makeCompiledFolder($this->tree, $now));

        self::assertDirectoryExists($this->folder);
        self::assertNull(\GateTests::boundCompiled($this->tree, $now + 6 * self::DAY, 4096));
        self::assertNotNull(\GateTests::boundCompiled($this->tree, $now + 8 * self::DAY, 4096));
    }

    public function testTheLimitsAreAWeekAndThreeHundredMegabytes(): void
    {
        self::assertSame(7 * self::DAY, \GateTests::COMPILED_SECONDS);
        self::assertSame(300 * 1024 * 1024, \GateTests::COMPILED_BYTES);
    }

    /** Writes a folder of compiled PHP as OPcache lays it out, with the stamp of its last emptying. */
    private function compiled(?int $stampedAt, int $bytes): void
    {
        mkdir($this->folder . '/abc/tools', 0777, true);
        file_put_contents($this->folder . '/abc/tools/file.php.bin', str_repeat('x', $bytes));
        if ($stampedAt !== null) {
            file_put_contents($this->folder . '/emptied-at', (string) $stampedAt);
        }
    }
}
