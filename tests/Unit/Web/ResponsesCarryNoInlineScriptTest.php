<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No PHP outside the views builds a `<script>` tag into the HTML it returns.
 *
 * A response is not a document. The Content Security Policy names the nonce the page was
 * served with, so a script inside a fragment that arrives later carries a nonce the policy
 * has never heard of, or none at all, and the browser refuses it either way.
 * {@see \Tests\Unit\Web\Views\ViewsCarryTheCspNonceTest} holds the same line for the
 * partials, and for a while that was read as the whole population. It was not: the General
 * settings save appended
 *
 *     <script>document.documentElement.setAttribute("data-theme","dark")</script>
 *
 * from the controller, where no view scanner looks, and the theme a reader saved did not
 * reach the page they saved it from until the next navigation.
 *
 * The failure is invisible to everything but a browser console. The save answers "Settings
 * saved.", the setting really is stored, and the page is correct on the next request, so a
 * test that asserts what was written passes and a reader watching the page sees nothing
 * happen. A static scan is the instrument.
 *
 * What a swapped response may carry instead is data: an element with `data-*` attributes,
 * or a `type="application/json"` block, read by the module that owns the partial. The
 * General save's theme travels that way, on `#settings-applied-theme`.
 */
final class ResponsesCarryNoInlineScriptTest extends TestCase
{
    /**
     * The walk must never collapse to a handful of files.
     *
     * A scan that collects nothing passes every assertion below, which is the shape of guard
     * that reports clean on the day it stops working.
     */
    private const int MIN_PHP_FILES = 1000;

    /**
     * The views are the other population, and they are the one place a script may live.
     * A layout is rendered as a whole document with its own nonce, so it is allowed one.
     */
    private const string VIEW_ROOT = 'src/Web/Views';

    public function testTheWalkReachesTheWholeApplication(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_PHP_FILES,
            count(self::phpFiles()),
            'PHP discovery collapsed, so this gate would pass without reading anything.',
        );
    }

    public function testNoResponseBuildsAScriptTag(): void
    {
        $findings = [];
        foreach (self::phpFiles() as $file) {
            foreach (self::scriptTagLines($file) as $line) {
                $findings[] = substr($file, strlen(self::appRoot()) + 1) . ':' . $line;
            }
        }
        sort($findings);

        self::assertSame(
            [],
            $findings,
            "These build a <script> tag outside the views, so whatever fetches the response is\n"
            . "handed a script the Content Security Policy refuses. Send the value as data on an\n"
            . "element and read it from the module that owns the partial:\n  "
            . implode("\n  ", $findings),
        );
    }

    /**
     * The lines of one file whose PHP strings write a `<script` tag, comments excluded.
     *
     * The tokenizer is what excludes them. Half the matches in this tree are docblocks
     * explaining a script the layout carries or a `<program> -c '<script>'` command line,
     * and a text search would report every one of them.
     *
     * @return list<int>
     */
    private static function scriptTagLines(string $file): array
    {
        $kinds = [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML];
        $lines = [];
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (!is_array($token) || !in_array($token[0], $kinds, true)) {
                continue;
            }
            if (stripos($token[1], '<script') !== false) {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function phpFiles(): array
    {
        $viewRoot = dirname(self::appRoot()) . '/' . self::VIEW_ROOT;
        $files = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            self::appRoot(),
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));
        foreach ($walk as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            if (!str_ends_with($path, '.php') || str_starts_with($path, $viewRoot . '/')) {
                continue;
            }
            $files[] = $path;
        }
        sort($files);

        return $files;
    }

    private static function appRoot(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3)) . '/src';
    }
}
