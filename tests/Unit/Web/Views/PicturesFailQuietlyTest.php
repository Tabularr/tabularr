<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * No `<img>` that a view, a presenter or a script writes can show the browser's broken picture
 * icon or its alt text when its load fails.
 *
 * One rule covers every picture: app/picture-failure listens for `error` on `document` in the
 * capture phase and gives the failed image `is-picture-failed`, which interaction-states.css draws
 * with no opacity until another address loads at it. A picture escapes that rule in four ways,
 * and each test here closes one. The rule is missing from main.js or from the stylesheet. A
 * document that does not load main.js, which the sign-in page and the gate pages are, draws a
 * picture. A tag has no `src`, so no `error` is ever raised while the browser draws its alt
 * text. Or a stylesheet makes a picture visible with `!important`, which beats the rule from an
 * earlier layer.
 */
#[ReadsFolders('src/Web/Presenters', 'src/Web/Views')]
final class PicturesFailQuietlyTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    public function testMainJsInstallsTheRuleAndTheLastLayerHidesAFailedPicture(): void
    {
        $main = (string) file_get_contents(self::root() . '/web/assets/js/app/main.js');
        self::assertStringContainsString('from "app/picture-failure"', $main, 'main.js does not import app/picture-failure.');
        self::assertMatchesRegularExpression('/^installPictureFailure\(\);$/m', $main, 'main.js does not install the picture rule.');

        $css = (string) file_get_contents(self::root() . '/web/assets/css/app/interaction-states.css');
        self::assertMatchesRegularExpression('/img\.is-picture-failed\s*\{\s*opacity:\s*0;\s*\}/', $css);

        $layout = (string) file_get_contents(self::root() . '/src/Web/Views/layout.php');
        self::assertMatchesRegularExpression("/'states'\\s*=>\\s*\\[[^\\]]*'interaction-states'/", $layout, 'interaction-states.css is no longer in the last layer.');
    }

    public function testEveryPictureTagHasAnAddressAndNoInlineHandler(): void
    {
        $tags = self::pictureTags();
        self::assertGreaterThan(25, count($tags), 'The scan found too few <img> tags, so it no longer reads them.');

        $wrong = [];
        foreach ($tags as ['file' => $file, 'line' => $line, 'tag' => $tag]) {
            if (preg_match('/\ssrc=/', $tag) !== 1) {
                $wrong[] = "{$file}:{$line} has no src, so the browser draws its alt text and raises no error";
            }
            if (preg_match('/\son(error|load)\s*=/i', $tag) === 1) {
                $wrong[] = "{$file}:{$line} has an inline handler, which the Content Security Policy refuses";
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * The documents that do not load main.js draw no picture, nor does any page they show.
     */
    public function testEveryDocumentThatDrawsAPictureInstallsTheRule(): void
    {
        $documents = [];
        foreach (self::phpFiles(self::root() . '/src') as $file) {
            $text = (string) file_get_contents($file);
            if (stripos($text, '<!doctype html') !== false && !str_contains($text, 'main.js')) {
                $documents[] = $file;
            }
        }
        $documents[] = self::root() . '/web/index.php';
        self::assertGreaterThanOrEqual(5, count($documents), 'The scan no longer finds the documents without main.js.');

        $presenters = [];
        foreach (self::phpFiles(self::root() . '/src/Web/Presenters') as $file) {
            if (preg_match('/<img\s/', (string) file_get_contents($file)) === 1) {
                $presenters[] = basename($file, '.php');
            }
        }

        $wrong = [];
        foreach ($documents as $document) {
            $views = [$document];
            $layout = basename($document);
            foreach (self::phpFiles(self::root() . '/src') as $file) {
                $text = (string) file_get_contents($file);
                if (str_contains($text, "render('{$layout}'")) {
                    preg_match_all("/render\\('([^']+\\.php)'/", $text, $named);
                    foreach ($named[1] as $view) {
                        $views[] = self::root() . '/src/Web/Views/' . $view;
                    }
                }
            }
            foreach (self::withIncludes($views) as $view) {
                $text = (string) file_get_contents($view);
                if (preg_match('/<img\s/', $text) === 1) {
                    $wrong[] = self::relative($view) . ' draws a picture in ' . $layout . ', which does not load main.js';
                }
                foreach ($presenters as $presenter) {
                    if (preg_match('/\b' . $presenter . '::/', $text) === 1) {
                        $wrong[] = self::relative($view) . " uses {$presenter}, which draws a picture, in {$layout}, which does not load main.js";
                    }
                }
            }
        }

        self::assertSame([], $wrong);
    }

    public function testNoStylesheetMakesAPictureVisibleOverTheRule(): void
    {
        $wrong = [];
        foreach (glob(self::root() . '/web/assets/css/app/*.css') ?: [] as $file) {
            $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($file));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
            foreach ($rules as [, $selector, $body]) {
                if (preg_match('/\bimg\b/', $selector) === 1
                    && preg_match('/(opacity|visibility)\s*:[^;]*!important/', $body) === 1) {
                    $wrong[] = basename($file) . ': ' . trim($selector);
                }
            }
        }

        self::assertSame([], $wrong);
    }

    /**
     * Every `<img ...>` tag written in a PHP file under src/ or a module under web/assets/js/app,
     * read up to its closing `>` past the PHP and template expressions inside it.
     *
     * @return list<array{file: string, line: int, tag: string}>
     */
    private static function pictureTags(): array
    {
        $files = [...self::phpFiles(self::root() . '/src'), ...(glob(self::root() . '/web/assets/js/app/*.js') ?: [])];
        $found = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            preg_match_all('/<img\s/', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $start]) {
                $found[] = [
                    'file' => self::relative($file),
                    'line' => substr_count($text, "\n", 0, $start) + 1,
                    'tag' => self::tagFrom($text, $start),
                ];
            }
        }

        return $found;
    }

    /** The tag that starts at `$start`, ending at the first `>` that is not inside `<?= ?>` or `${}`, nor `->` or `=>`. */
    private static function tagFrom(string $text, int $start): string
    {
        $length = strlen($text);
        for ($i = $start + 4; $i < $length; $i++) {
            if (substr($text, $i, 2) === '<?') {
                $close = strpos($text, '?>', $i);
                $i = $close === false ? $length : $close + 1;
                continue;
            }
            if (substr($text, $i, 2) === '${') {
                $close = strpos($text, '}', $i);
                $i = $close === false ? $length : $close;
                continue;
            }
            if ($text[$i] === '>' && !in_array($text[$i - 1], ['-', '='], true)) {
                return substr($text, $start, $i - $start + 1);
            }
        }

        return substr($text, $start);
    }

    /**
     * The views given and every view they `require` or `include` by a path beside them.
     *
     * @param list<string> $views
     * @return list<string>
     */
    private static function withIncludes(array $views): array
    {
        $seen = [];
        while ($views !== []) {
            $view = (string) array_pop($views);
            $real = realpath($view);
            if ($real === false || isset($seen[$real])) {
                continue;
            }
            $seen[$real] = true;
            preg_match_all("~(?:require|include)(?:_once)?\\s*\\(?\\s*__DIR__\\s*\\.\\s*'([^']+\\.php)'~", (string) file_get_contents($real), $named);
            foreach ($named[1] as $path) {
                $views[] = dirname($real) . $path;
            }
        }

        return array_keys($seen);
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $path): string
    {
        return ltrim(str_replace('\\', '/', substr($path, strlen(self::root()))), '/');
    }
}
