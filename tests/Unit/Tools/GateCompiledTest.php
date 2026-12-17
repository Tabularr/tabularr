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

    /**
     * A process of fast classes keeps nothing of a file for each time it includes the file again.
     * With OPcache's file cache alone, PHP keeps a loaded copy of a file for every include until
     * the process ends, so EpisodeOrderCardDrawnTest, which draws the Episode Matching card about
     * 15,000 times, ran out of its 1 GB in every landing that put it among the fast classes, and
     * passed in a process of its own. A second process measures what 400 includes of a file that calls
     * functions and methods, as a view does, keep, with the flags the gate starts a group of fast
     * classes with.
     */
    public function testAProcessOfFastClassesKeepsNothingOfAFileItIncludesAgain(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('This PHP has no OPcache, so the gate starts its processes without the compiled folder.');
        }
        $work = $this->tree . '/work';
        mkdir($work, 0777, true);
        $unit = (new \GateTests($this->tree, $work, $work))->unit('fast tests 1', ['tests/Unit/A.php'], 1.0, cached: true);
        $flags = [];
        foreach ($unit->command as $index => $part) {
            if ($part === '-d' && str_starts_with($unit->command[$index + 1] ?? '', 'opcache.')) {
                array_push($flags, '-d', $unit->command[$index + 1]);
            }
        }
        self::assertContains('opcache.enable_cli=1', $flags, 'the group keeps its compiled PHP');
        // A group of 97 classes filled 128 MB and 8 MB of strings, and a full segment keeps a copy of each file it no longer caches.
        self::assertContains('opcache.memory_consumption=384', $flags);
        self::assertContains('opcache.interned_strings_buffer=32', $flags);
        // A view calls functions and methods, whose run-time cache PHP gives each loaded copy.
        file_put_contents($this->tree . '/view.php', "<?php\n\$list = new \\ArrayObject([1]);\n" . implode("\n", array_map(static fn(int $n): string => '$v' . $n . ' = $list->count() + strlen(str_repeat("x", ' . $n . ')); echo $v' . $n . ';', range(1, 120))) . "\n");
        file_put_contents($this->tree . '/draw.php', '<?php
            function draw(string $file): void { ob_start(); include $file; ob_end_clean(); }
            draw($argv[1]);
            $before = memory_get_usage();
            for ($i = 0; $i < 400; $i++) { draw($argv[1]); }
            echo intdiv(memory_get_usage() - $before, 400);');

        // OPcache keeps no file changed in the last two seconds, and the gate's source is older.
        touch($this->tree . '/view.php', time() - 60);
        touch($this->tree . '/draw.php', time() - 60);
        // The first process compiles the file into the folder, and a later one loads it from there, as the gate's processes do.
        $draw = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, ...$flags, $this->tree . '/draw.php', $this->tree . '/view.php']));
        shell_exec($draw);
        $kept = shell_exec($draw);

        self::assertIsString($kept);
        self::assertMatchesRegularExpression('/^\d+$/', trim($kept));
        self::assertLessThan(64, (int) trim($kept), 'Bytes kept for each include of the same file, with ' . implode(' ', $flags));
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
