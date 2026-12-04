<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The comment sweep's guard over its own git plumbing.
 *
 * `CommentOnlyDiffTest` reads {@see \CommentDiff} with two strings and no repository,
 * which is where the comparison lives. It cannot see how the base version is fetched, and
 * a base version fetched wrong makes the guard answer about a file git never stored. The
 * cases below run the real script against a real repository for that reason.
 *
 * The temporary tree carries its own copy of `tools/`, because the script resolves the
 * repository from its own location so that a worktree always measures itself.
 */
final class CommentOnlyDiffGitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<string> */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach ($this->scratch as $directory) {
            self::removeTree($directory);
        }

        $this->scratch = [];

        parent::tearDown();
    }

    /**
     * A trailing space inside an interpolated string is not a code change.
     *
     * The line ends in a space, and the interpolation splits the string, so that space is
     * the first character of a `T_ENCAPSED_AND_WHITESPACE` token. A base version read as
     * trimmed lines loses it, and the guard then reports a code change against a file
     * whose comments are all that moved.
     */
    public function testATrailingSpaceInsideAnInterpolatedStringSurvivesTheBaseRead(): void
    {
        $root = $this->repository(self::sourceWithTrailingSpace('Reads the row.'));

        $this->write($root, 'src/Demo.php', self::sourceWithTrailingSpace('Reads one row by path.'));

        [$status, $output] = $this->guard($root);

        self::assertSame(0, $status, 'the guard reported a code change: ' . $output);
    }

    /**
     * The same file with a changed literal still fails, so the case above is not a guard
     * that has stopped looking.
     */
    public function testAChangedLiteralInTheSameFileIsReported(): void
    {
        $root = $this->repository(self::sourceWithTrailingSpace('Reads the row.'));

        $changed = str_replace('WHERE path = :path', 'WHERE path = :other', self::sourceWithTrailingSpace('Reads one row by path.'));
        self::assertStringContainsString(':other', $changed, 'the fixture did not change');

        $this->write($root, 'src/Demo.php', $changed);

        [$status, $output] = $this->guard($root);

        self::assertSame(1, $status, 'the guard passed a changed literal: ' . $output);
        self::assertStringContainsString('src/Demo.php', $output);
    }

    /**
     * One source file whose SQL carries a trailing space after the interpolation.
     *
     * The docblock text is the only thing that differs between the two versions of it.
     */
    private static function sourceWithTrailingSpace(string $summary): string
    {
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'final class Demo',
            '{',
            '    private string $table = \'rows\';',
            '',
            '    /**',
            '     * ' . $summary,
            '     */',
            '    public function sql(): string',
            '    {',
            '        return "',
            '                SELECT id',
            '                FROM {$this->table} ',
            '                WHERE path = :path',
            '            ";',
            '    }',
            '}',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * A throwaway repository holding the guard and one committed source file.
     */
    private function repository(string $source): string
    {
        $root = $this->createTemporaryDirectory('comment-only-diff') . '/comment-only-diff';

        self::assertTrue(mkdir($root . '/tools', 0o777, true), 'could not create ' . $root);
        $this->scratch[] = $root;

        foreach (['comment-only-diff.php', 'comment-diff.php'] as $file) {
            self::assertTrue(
                copy(dirname(__DIR__, 3) . '/tools/' . $file, $root . '/tools/' . $file),
                'could not copy ' . $file,
            );
        }

        $this->write($root, 'src/Demo.php', $source);

        $this->git($root, ['init', '--quiet']);
        $this->git($root, ['add', '--all']);
        $this->git($root, [
            '-c', 'user.name=Comment Sweep Guard',
            '-c', 'user.email=guard@example.invalid',
            'commit', '--quiet', '--no-verify', '-m', 'base',
        ]);

        return str_replace('\\', '/', $root);
    }

    private function write(string $root, string $path, string $contents): void
    {
        $full = $root . '/' . $path;
        $directory = dirname($full);

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o777, true), 'could not create ' . $directory);
        }

        self::assertNotFalse(file_put_contents($full, $contents), 'could not write ' . $full);
    }

    /**
     * Runs the copied guard against HEAD.
     *
     * @return array{0: int, 1: string} the exit status and everything it printed
     */
    private function guard(string $root): array
    {
        return $this->execute($root, [PHP_BINARY, $root . '/tools/comment-only-diff.php', 'HEAD', 'src']);
    }

    /**
     * @param list<string> $argv
     */
    private function git(string $root, array $argv): void
    {
        [$status, $output] = $this->execute($root, array_merge(['git'], $argv));

        self::assertSame(0, $status, 'git ' . implode(' ', $argv) . ' failed: ' . $output);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function execute(string $root, array $argv): array
    {
        $process = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);

        if (!is_resource($process)) {
            self::fail('could not run ' . $argv[0]);
        }

        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    public static function setUpBeforeClass(): void
    {
        $process = proc_open(
            ['git', '--version'],
            [1 => ['file', self::nullDevice(), 'w'], 2 => ['file', self::nullDevice(), 'w']],
            $pipes,
        );

        if (!is_resource($process) || proc_close($process) !== 0) {
            self::markTestSkipped('git is not on PATH, and the guard is git plumbing.');
        }
    }

    private static function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
                continue;
            }

            @chmod($entry->getPathname(), 0o666);
            @unlink($entry->getPathname());
        }

        @rmdir($directory);
    }
}
