<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every path in `src/`, `bin/`, `web/`, `tools/` and `tests/` built by climbing from the
 * file's own folder names something that exists.
 *
 * A class that moves to a deeper or shallower folder keeps its `dirname(__DIR__, N)` or
 * `__DIR__ . '/..'` and silently points somewhere else. The migration runner resolved to
 * `src/bin/migrate.php` that way, so the web tier never started an upgrade. The test reads
 * each such expression with PHP's tokenizer, resolves it from the file's location, and fails
 * when the target is missing. A target holding `*` is a glob and passes when it matches.
 */
final class AppRelativePathsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Targets the app creates at run time, which a checkout does not hold. Each must still
     * resolve to exactly this path under the repository root.
     *
     * @var array<string, string> path under the root to why it is absent
     */
    private const array RUNTIME_TARGETS = [
        'archive/backups' => 'BackupService creates it on the first backup, and it is gitignored.',
        'var/visual-regression' => 'The visual suite creates it on its first run, and var/ is gitignored.',
        'var/visual-regression/tabularr.db' => 'The visual suite builds it from its fixture, and var/ is gitignored.',
    ];

    /** The folders scanned, each with the fewest paths that shows it was read. */
    private const array SCANNED_FOLDERS = ['src' => 20, 'bin' => 5, 'web' => 1, 'tools' => 20, 'tests' => 300];

    public function testEveryClimbingPathResolvesToAnExistingTarget(): void
    {
        $root = dirname(__DIR__, 3);
        $paths = [];
        foreach (self::SCANNED_FOLDERS as $folder => $fewest) {
            $found = $this->climbingPaths($root . '/' . $folder);
            self::assertGreaterThanOrEqual($fewest, count($found), 'The scan found too few paths to be reading ' . $folder . '/.');
            $paths = [...$paths, ...$found];
        }

        $missing = [];
        foreach ($paths as $path) {
            $resolved = $path['target'];
            if ($this->targetExists($resolved)) {
                continue;
            }
            $relative = ltrim(substr(str_replace('\\', '/', $resolved), strlen(str_replace('\\', '/', $root))), '/');
            if (isset(self::RUNTIME_TARGETS[$relative]) && str_starts_with(str_replace('\\', '/', $resolved), str_replace('\\', '/', $root) . '/')) {
                continue;
            }
            $missing[] = $path['file'] . ':' . $path['line'] . ' resolves to ' . $resolved;
        }

        self::assertSame([], $missing, 'Each of these paths names nothing. Recount its dirname levels or its ../ from where the file now lives.');
    }

    /** A path that climbs one level too many is reported, and a correct one is not. */
    public function testTheScanResolvesDirnameLevelsAndParentSegments(): void
    {
        $dir = $this->createTemporaryDirectory('app-relative-paths');
        mkdir($dir . '/src/Deep/Er', 0777, true);
        mkdir($dir . '/bin');
        touch($dir . '/bin/run.php');
        file_put_contents($dir . '/src/Deep/Er/Probe.php', <<<'PHP'
            <?php
            $good = dirname(__DIR__, 3) . '/bin/run.php';
            $bad = dirname(__DIR__, 2) . '/bin/run.php';
            $up = __DIR__ . '/../../../bin/run.php';
            PHP);

        $targets = array_map(
            static fn(array $path): string => str_replace('\\', '/', $path['target']),
            $this->climbingPaths($dir . '/src'),
        );

        $base = str_replace('\\', '/', $dir);
        self::assertSame([
            $base . '/bin/run.php',
            $base . '/src/bin/run.php',
            $base . '/src/Deep/Er/../../../bin/run.php',
        ], $targets);
        self::assertTrue($this->targetExists($base . '/bin/*.php'), 'A glob that matches a file names something.');
        self::assertFalse($this->targetExists($base . '/src/bin/*.php'), 'A glob that matches nothing is missing.');
    }

    /** Whether $target exists, or, when it holds `*`, whether the glob matches anything. */
    private function targetExists(string $target): bool
    {
        if (!str_contains($target, '*')) {
            return file_exists($target);
        }

        return (glob($target) ?: []) !== [];
    }

    /**
     * Each `dirname(__DIR__[, N])` and each `__DIR__ . '/..…'` under $dir, with the literal
     * concatenated straight after it, resolved from its file's folder.
     *
     * @return list<array{file: string, line: int, target: string}>
     */
    private function climbingPaths(string $dir): array
    {
        $paths = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, '__DIR__')) {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all($source),
                static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            foreach ($this->pathsInTokens($tokens, $file->getPath()) as [$line, $target]) {
                $paths[] = ['file' => $file->getPathname(), 'line' => $line, 'target' => $target];
            }
        }

        return $paths;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<array{0: int, 1: string}> line and resolved target
     */
    private function pathsInTokens(array $tokens, string $folder): array
    {
        $found = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_DIR) {
                continue;
            }

            $isDirname = is_array($tokens[$i - 2] ?? null) && strtolower($tokens[$i - 2][1]) === 'dirname' && ($tokens[$i - 1] ?? null) === '(';
            if ($isDirname) {
                $levels = 1;
                $next = $i + 1;
                if (($tokens[$next] ?? null) === ',' && is_array($tokens[$next + 1] ?? null) && $tokens[$next + 1][0] === T_LNUMBER) {
                    $levels = max(1, (int) $tokens[$next + 1][1]);
                    $next += 2;
                }
                if (($tokens[$next] ?? null) !== ')') {
                    continue;
                }
                $found[] = [$token[2], dirname($folder, $levels) . $this->literalAfter($tokens, $next + 1)];
                continue;
            }

            $literal = $this->literalAfter($tokens, $i + 1);
            if (str_starts_with($literal, '/..')) {
                $found[] = [$token[2], $folder . $literal];
            }
        }

        return $found;
    }

    /**
     * The string literal concatenated at $index, or an empty string when none is.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function literalAfter(array $tokens, int $index): string
    {
        $literal = $tokens[$index + 1] ?? null;
        if (($tokens[$index] ?? null) !== '.' || !is_array($literal) || $literal[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return '';
        }

        return stripcslashes(substr($literal[1], 1, -1));
    }
}
