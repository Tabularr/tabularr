<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use PHPUnit\Framework\TestCase;

/**
 * `error_log()` is banned across the whole source tree. {@see \App\Core\Logging\BootError}
 * is the floor of the logging stack and the only correct answer when no Logger is reachable.
 *
 * This is not a style preference. PHP routes `error_log()` to the SAPI's error log, which
 * under FrankenPHP is the service's stderr. And this app's systemd unit sets
 * `StandardError=null`, so on a production server those lines go to /dev/null. A panic path that
 * logs nowhere is worse than one that does not log at all, because it *looks* covered in
 * review. BootError writes to app.log, the per-process log AND stderr, never throws, and
 * needs no container.
 *
 * Why a test rather than a PHPStan rule
 *
 * PHPStan analyzes `src` and `tests` only (see phpstan.neon `paths`). Every `error_log()`
 * this repo has actually shipped was in `web/index.php`. Outside that scope, which is
 * precisely why nothing caught them. A rule would fence the one place the mistake did not
 * happen. This scans the entry scripts too.
 *
 * `tests/` is deliberately not scanned here: PHPStan already covers it (via
 * {@see \Tests\PHPStan\Rules\NoCatchWithoutResultTranslationRule}, which refuses to accept
 * `error_log()` as surfacing an error), and its rule fixtures have to contain the literal
 * call in order to assert that it is rejected.
 */
final class NoErrorLogInSourceTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    /**
     * Every directory that ships executable PHP, with the floor of `.php` files each
     * must yield. `bin/` and `web/` are the point.
     *
     * The floors are what stop this gate from passing about a tree it never opened:
     * {@see phpFilesIn()} returns `[]` for a path it cannot resolve, so a moved test
     * file, a renamed directory, or a typo here would empty the scan, leave
     * `$offenders` empty, and report "clean". The same silent collapse that let a
     * `glob('')` gate elsewhere in this suite miss a third of its own scope.
     * Deliberately well under the real counts (src ~1030, bin 10, web 2) so ordinary
     * churn never trips them.
     */
    private const array SCANNED_DIRS = ['src' => 500, 'bin' => 5, 'web' => 2];

    public function testNothingInTheSourceTreeCallsErrorLog(): void
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root, 'repo root not resolvable');

        $offenders = [];

        foreach (self::SCANNED_DIRS as $dir => $floor) {
            $files = $this->phpFilesIn(self::REPO_ROOT . '/' . $dir);

            self::assertGreaterThanOrEqual(
                $floor,
                count($files),
                sprintf(
                    'Only %d .php file(s) found under %s/ — expected at least %d. The scan has '
                    . 'collapsed, so this gate is no longer reading the tree it claims to police. '
                    . 'Fix the path before trusting a green run.',
                    count($files),
                    $dir,
                    $floor,
                ),
            );

            foreach ($files as $path) {
                $source = file_get_contents($path);
                if ($source === false) {
                    continue;
                }

                foreach ($this->errorLogCallLines($source) as $line) {
                    $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
                    $offenders[] = $relative . ':' . $line;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "error_log() is banned — it writes to a stream this deployment discards.\n"
            . "Use App\\Core\\Logging\\BootError instead:\n"
            . "    BootError::capture(\$throwable, \$scriptName);            // with a stack trace\n"
            . "    BootError::log(\$message, \$scriptName, 'WARNING');       // plain message\n"
            . "Found:\n  " . implode("\n  ", $offenders),
        );
    }

    /**
     * The floors above prove the gate read the tree; this proves the gate can still
     * recognize the thing it is looking for. Without it, a detector that silently
     * stopped matching would look identical to a clean tree. Both report `[]`.
     */
    public function testTheDetectorRecognizesARealCallAndIgnoresLookalikes(): void
    {
        $source = <<<'PHP'
        <?php
        // error_log() named in a comment is documentation, not a call.
        $note = 'error_log() in a string is not a call either';
        $logger->error_log('a method of somebody own class');
        Legacy::error_log('a static method');
        error_log('THIS is the banned call');
        PHP;

        self::assertSame(
            [6],
            $this->errorLogCallLines($source),
            'Only the bare error_log( call on line 6 is the banned one.',
        );
    }

    /**
     * Line numbers of real `error_log(...)` calls.
     *
     * Tokenised rather than grepped, so the word may still be written in prose. This
     * test's own explanation, and BootError's docblock naming what it replaces, are
     * documentation, not calls. A text scan flags those and teaches people to stop
     * explaining the rule in the very files that enforce it.
     *
     * @return list<int>
     */
    private function errorLogCallLines(string $source): array
    {
        $tokens = token_get_all($source);
        $lines = [];

        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'error_log') {
                continue;
            }

            // `$obj->error_log(` and `Foo::error_log(` are somebody's own method, not the
            // native function; a `function error_log(` declaration is not a call either.
            $previous = $this->significantToken($tokens, $index, -1);
            if (is_array($previous)
                && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)
            ) {
                continue;
            }

            if ($this->significantToken($tokens, $index, 1) === '(') {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /**
     * The nearest token in $direction that is not whitespace or a comment.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function significantToken(array $tokens, int $from, int $direction): array|string|null
    {
        for ($i = $from + $direction; isset($tokens[$i]); $i += $direction) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $dir): array
    {
        // Canonical, so the failure message can name a path somebody can paste into an
        // editor rather than one threaded back out through this test's own directory.
        $resolved = realpath($dir);
        if ($resolved === false || !is_dir($resolved)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }
}
