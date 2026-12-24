<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/**
 * The compiled PHP the gate keeps in a tree's `var/local/opcache`, which the processes of fast classes
 * share, a later run reads again, and each start clears of what nobody reads.
 */
final class GateCompiledTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tree = '';
    private string $folder = '';

    protected function setUp(): void
    {
        $this->tree = str_replace('\\', '/', $this->createTemporaryDirectory('gate-compiled'));
        $this->folder = $this->tree . '/var/local/opcache';
    }

    /** The folders of the IDs are junctions, which a plain walk of the tree cannot remove. */
    protected function tearDown(): void
    {
        \GateCompiled::forget($this->tree);
    }

    /**
     * Two processes with IDs of their own read one copy of the compiled file, which only the first
     * compiled. With a random ID each, as an earlier gate gave them, each process on Windows got a
     * folder of its own, compiled the whole source again, and left a copy that nobody read.
     */
    public function testTheProcessesOfATreeReadOneCopyThroughIdsOfTheirOwn(): void
    {
        $this->needsOpcache();
        file_put_contents($this->tree . '/one.php', "<?php\nreturn 1;\n");
        file_put_contents($this->tree . '/main.php', "<?php\ninclude __DIR__ . '/one.php';\n\$said = opcache_get_status(false)['opcache_statistics'];\necho \$said['misses'];\n");
        foreach (['one.php', 'main.php'] as $file) {
            // OPcache keeps no file changed in the last two seconds.
            touch($this->tree . '/' . $file, time() - 60);
        }
        $first = \GateCompiled::take($this->tree);
        $second = \GateCompiled::take($this->tree);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($this->id($first), $this->id($second), 'two processes with one ID share their memory on Windows');

        self::assertSame(['2', '0'], [$this->misses($first), $this->misses($second)]);
        self::assertCount(1, $this->compiledFiles('one.php.bin'));

        $id = $this->id($first);
        unset($first);
        $third = \GateCompiled::take($this->tree);
        self::assertNotNull($third);
        self::assertSame($id, $this->id($third), 'an ID is free again once its process has ended');
    }

    public function testAStartKeepsWhatIsReadAndRemovesWhatNobodyReads(): void
    {
        $kept = $this->compiled('kept.php', true);
        $gone = $this->compiled('gone.php', false);

        self::assertNull(\GateCompiled::prune($this->tree));

        self::assertFileExists($kept);
        self::assertFileDoesNotExist($gone, 'its source is gone');
    }

    public function testAFolderPastItsLimitIsEmptied(): void
    {
        $kept = $this->compiled('kept.php', true, str_repeat('x', 3 * 1024 * 1024));

        self::assertNull(\GateCompiled::prune($this->tree, 4 * 1024 * 1024));
        $said = \GateCompiled::prune($this->tree, 2 * 1024 * 1024);

        self::assertStringContainsString('because it held 3 MB, more than its limit of 2 MB.', (string) $said);
        self::assertFileDoesNotExist($kept);
        self::assertDirectoryExists($this->folder);
    }

    public function testWhatAnotherPhpOrAnEarlierGateCompiledIsEmptied(): void
    {
        $this->compiled('kept.php', true);
        self::assertNotNull(\GateCompiled::prune($this->tree, php: '9.9.9'));
        self::assertNull(\GateCompiled::prune($this->tree, php: '9.9.9'));

        // An earlier gate wrote no name of its PHP and a folder for each process.
        unlink($this->folder . '/compiled-by');
        mkdir($this->folder . '/0123456789abcdef0123456789abcdef', 0o777, true);
        self::assertNotNull(\GateCompiled::prune($this->tree));
        self::assertDirectoryDoesNotExist($this->folder . '/0123456789abcdef0123456789abcdef');
    }

    public function testATreeWithoutTheFolderHasNothingToRemoveAndGetsNoFolder(): void
    {
        self::assertNull(\GateCompiled::prune($this->tree));
        self::assertDirectoryDoesNotExist($this->tree . '/var', 'a landing\'s tree may not be checked out yet, and the gate refuses a folder in its place');
    }

    public function testOnlyAProcessOfFastClassesReadsTheCompiledFiles(): void
    {
        $tests = new \GateTests($this->tree, $this->tree . '/work', $this->tree . '/work');

        self::assertTrue($tests->groups(['tests/Unit/A.php'])[0]->compiled);
        self::assertFalse($tests->unit('a slow class', ['tests/Unit/A.php'], 1.0)->compiled);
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
        $this->needsOpcache();
        $compiled = \GateCompiled::take($this->tree);
        self::assertNotNull($compiled);
        $flags = $compiled->arguments();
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

    private function needsOpcache(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('This PHP has no OPcache, so the gate starts its processes without the compiled folder.');
        }
    }

    private function id(\GateCompiled $compiled): string
    {
        return array_find($compiled->arguments(), static fn(string $argument): bool => str_starts_with($argument, 'opcache.cache_id=')) ?? '';
    }

    /** How many files a process that holds an ID had to compile. */
    private function misses(\GateCompiled $compiled): string
    {
        return trim((string) shell_exec(implode(' ', array_map(static fn(string $part): string => escapeshellarg($part), [PHP_BINARY, ...$compiled->arguments(), $this->tree . '/main.php']))));
    }

    /** @return list<string> the compiled files of a name in the folder the processes share */
    private function compiledFiles(string $name): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder . '/shared', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === $name) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }

    /** Writes the compiled file of a source of the tree as OPcache lays it out, and the source when it is there. */
    private function compiled(string $source, bool $there, string $holds = 'x'): string
    {
        if ($there) {
            file_put_contents($this->tree . '/' . $source, "<?php\n");
        }
        $path = $this->folder . '/shared/0123456789abcdef0123456789abcdef/' . ltrim(str_replace(':', '', $this->tree), '/') . '/' . $source . '.bin';
        @mkdir(dirname($path), 0o777, true);
        file_put_contents($path, $holds);
        file_put_contents($this->folder . '/compiled-by', PHP_VERSION);

        return $path;
    }
}
