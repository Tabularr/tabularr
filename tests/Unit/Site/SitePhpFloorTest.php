<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Holds the site's PHP to the floor `site/composer.json` declares, which is below the app's.
 *
 * PHPStan analyzes the site with the app's version, so it cannot see a function or class the
 * floor lacks. This test reads what each version adds from PHPStan's own stub map, and fails on
 * a site file that calls such a function, names such a class, or uses syntax newer than the floor.
 */
final class SitePhpFloorTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string STUB_MAP = 'phar://' . self::ROOT . '/vendor/phpstan/phpstan/phpstan.phar/vendor/phpstan/php-8-stubs/Php8StubsMap.php';

    /**
     * The sites' PHP: everything the web server runs, and the website's release builder. The
     * preset website's other code draws with the app, on the app's own PHP.
     */
    private const array SCANNED = [
        'site/src', 'site/templates', 'site/public', 'site/bin',
        'presets/src/Accounts', 'presets/src/Catalog', 'presets/src/Community', 'presets/src/Database', 'presets/src/Drawings', 'presets/src/GitHub', 'presets/src/Host', 'presets/src/Http', 'presets/src/Mail', 'presets/src/Releases', 'presets/src/Reviews', 'presets/src/Submissions', 'presets/src/Text', 'presets/src/View', 'presets/src/PresetApp.php', 'presets/src/AccountPages.php', 'presets/src/PageHandler.php', 'presets/src/ReviewPages.php', 'presets/src/SubmitPages.php',
        'presets/templates', 'presets/public', 'presets/autoload.php', 'presets/bin/check-host.php', 'presets/bin/hourly.php', 'presets/bin/nightly.php',
        'feedback/src/Form', 'feedback/src/Http', 'feedback/src/Limits', 'feedback/src/Mail', 'feedback/src/View', 'feedback/src/FeedbackApp.php', 'feedback/src/Shell.php',
        'feedback/templates', 'feedback/public', 'feedback/autoload.php',
    ];

    public function testNoSiteFileUsesWhatItsFloorLacks(): void
    {
        $floor = $this->floor();
        self::assertSame(80401, $floor, 'site/composer.json no longer declares PHP 8.4.1. Update this assertion with the floor.');

        [$functions, $classes] = $this->newerThan($floor);
        self::assertContains('array_first', $functions, 'The stub map lists no function PHP 8.5 added, so this test reads nothing.');

        $offenders = [];
        $files     = $this->phpFiles();
        self::assertGreaterThan(40, count($files), 'Too few site files found, so this test checks nothing.');
        foreach ($files as $file) {
            foreach ($this->newerUses((string) file_get_contents($file), $functions, $classes) as $use) {
                $offenders[] = substr($file, strlen(self::ROOT) + 1) . ': ' . $use;
            }
        }

        self::assertSame([], $offenders, "The site runs on PHP 8.4.1, which lacks these.\n" . implode("\n", $offenders));
    }

    public function testTheScanFindsEachNewerForm(): void
    {
        [$functions, $classes] = $this->newerThan(80401);
        $source = '<?php namespace Site; use Uri\Rfc3986\Uri; '
            . '$a = array_first($b); $c = \array_last($b); $d = $e |> trim(...); (void) f(); '
            . '$g = clone($h, ["x" => 1]); $i = new Uri("x"); $j = new \IntlListFormatter("en"); '
            . '#[\NoDiscard] function k() {} $l = clone $m; $n->array_first(); $o = strlen("p");';

        self::assertSame([
            'line 1 names Uri\Rfc3986\Uri',
            'line 1 calls array_first()',
            'line 1 calls array_last()',
            'line 1 uses the pipe operator',
            'line 1 uses a (void) cast',
            'line 1 passes properties to clone',
            'line 1 names IntlListFormatter',
            'line 1 names NoDiscard',
        ], $this->newerUses($source, $functions, $classes));
    }

    /**
     * The floor `site/composer.json` declares, as a version id such as 80401.
     */
    private function floor(): int
    {
        $manifest = json_decode((string) file_get_contents(self::ROOT . '/site/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $php      = is_array($manifest) && is_array($manifest['require'] ?? null) ? $manifest['require']['php'] ?? '' : '';
        self::assertIsString($php);
        if (preg_match('/^>=(\d+)\.(\d+)\.(\d+)$/', $php, $m) !== 1) {
            self::fail('site/composer.json requires PHP as ' . $php . ', not >=X.Y.Z.');
        }

        return (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) $m[3];
    }

    /**
     * The functions and classes that versions after `$floor` add, lowercased.
     *
     * The stub map adds each version's names in a block `if ($phpVersionId >= N)`. Its source is
     * read rather than run, because the class is internal to PHPStan.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function newerThan(int $floor): array
    {
        $source = (string) file_get_contents(self::STUB_MAP);
        $names  = ['functions' => [], 'classes' => []];
        foreach (preg_split('/if \(\$phpVersionId >= /', $source) ?: [] as $index => $block) {
            if ($index === 0 || (int) $block <= $floor) {
                continue;
            }
            foreach (array_keys($names) as $kind) {
                if (preg_match('/\$' . $kind . ' = \\\\array_merge\(\$' . $kind . ', \[(.*?)\]\);/s', $block, $list) === 1) {
                    preg_match_all("/'([^']+)' => /", $list[1], $keys);
                    $names[$kind] = [...$names[$kind], ...$keys[1]];
                }
            }
        }

        return [array_values(array_unique($names['functions'])), array_values(array_unique($names['classes']))];
    }

    /**
     * Every newer function call, class name and syntax in one PHP source, with its line.
     *
     * @param list<string> $functions
     * @param list<string> $classes
     * @return list<string>
     */
    private function newerUses(string $source, array $functions, array $classes): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn(\PhpToken $t): bool => !$t->isIgnorable()));
        $found  = [];
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            $next     = $tokens[$i + 1] ?? null;
            if ($token->is(T_PIPE)) {
                $found[] = sprintf('line %d uses the pipe operator', $token->line);
            } elseif ($token->is(T_VOID_CAST)) {
                $found[] = sprintf('line %d uses a (void) cast', $token->line);
            } elseif ($token->is(T_CLONE) && $next?->text === '(' && $this->hasSecondArgument($tokens, $i + 1)) {
                $found[] = sprintf('line %d passes properties to clone', $token->line);
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name     = ltrim($token->text, '\\');
                $isMember = $previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]);
                if (!$isMember && $next?->text === '(' && !$token->is(T_NAME_QUALIFIED) && in_array(strtolower($name), $functions, true) && $previous?->is(T_NEW) !== true) {
                    $found[] = sprintf('line %d calls %s()', $token->line, $name);
                } elseif (!$isMember && in_array(strtolower($name), $classes, true)) {
                    $found[] = sprintf('line %d names %s', $token->line, $name);
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * True when the parenthesis at `$open` holds a comma at its own depth.
     *
     * @param list<\PhpToken> $tokens
     */
    private function hasSecondArgument(array $tokens, int $open): bool
    {
        $depth = 0;
        for ($k = $open; isset($tokens[$k]); $k++) {
            $depth += match ($tokens[$k]->text) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return false;
            }
            if ($depth === 1 && $tokens[$k]->text === ',') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(): array
    {
        $files = [];
        foreach (self::SCANNED as $path) {
            if (is_file(self::ROOT . '/' . $path)) {
                $files[] = self::ROOT . '/' . $path;

                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', $file->getPathname());
                }
            }
        }

        return $files;
    }
}
