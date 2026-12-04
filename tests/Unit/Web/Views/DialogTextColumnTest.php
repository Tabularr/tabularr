<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A dialog's text is one column, which starts in its body. Its header holds the title, the
 * buttons beside it, and at most one `modal-header__subtitle` line, and a sentence that says
 * what the dialog does is the body's first `modal-description`. A sentence in the header sits
 * beside the close button at the header's width, so it lines up with nothing below it.
 * `css-dialog-text-column.test.js` holds the stylesheets to the rule, and the visual suite
 * measures the open dialogs.
 */
final class DialogTextColumnTest extends TestCase
{
    /** The header's one-line captions: a subtitle, and the art header's name and facts. */
    private const string LINES = 'modal-header__subtitle|modal-art__name|modal-art__meta';

    public function testNoDialogHeaderAViewDrawsHoldsAParagraph(): void
    {
        $offenders = [];
        foreach ($this->files('src/Web/Views', 'php') as $path => $source) {
            $offenders = [...$offenders, ...$this->paragraphsInHeaders($path, $source)];
        }

        self::assertSame([], $offenders, 'Move the sentence into the body as its first <p class="modal-description">.');
    }

    public function testNoDialogHeaderAScriptDrawsHoldsAParagraph(): void
    {
        $offenders = [];
        foreach ($this->files('web/assets/js/app', 'js') as $path => $source) {
            $offenders = [...$offenders, ...$this->paragraphsInHeaders($path, $source)];
        }

        self::assertSame([], $offenders, 'Move the sentence into the body as its first <p class="modal-description">.');
    }

    /** Proves the scan finds a sentence in a header and passes a subtitle line. */
    public function testTheScanFindsAParagraphInAHeader(): void
    {
        $sentence = '<div class="modal-header"><div><h2>Export</h2><p>Writes the parts you choose.</p></div><button>x</button></div><div class="modal-body"></div>';
        $subtitle = '<div class="modal-header"><div><h2>Edit</h2><p class="modal-header__subtitle">Aster Station</p></div></div><div class="modal-body"><p>Body.</p></div>';

        self::assertSame(['new.php:1'], $this->paragraphsInHeaders('new.php', $sentence));
        self::assertSame([], $this->paragraphsInHeaders('new.php', $subtitle));
    }

    /** @return list<string> each header paragraph that is not a subtitle line, as "path:line" */
    private function paragraphsInHeaders(string $path, string $source): array
    {
        $offenders = [];
        if (preg_match_all('~class=\\\\?["\']modal-header(?:[\s"\'\\\\])~', $source, $headers, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        foreach ($headers[0] as [, $offset]) {
            $header = substr($source, $offset, $this->headerLength($source, $offset));
            if (preg_match_all('~<p\b(?![^>]*(?:' . self::LINES . '))~', $header, $paragraphs, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($paragraphs[0] as [, $at]) {
                $offenders[] = $path . ':' . (substr_count(substr($source, 0, $offset + $at), "\n") + 1);
            }
        }

        return $offenders;
    }

    /** How far the header's own `<div>` runs from `$offset`, to its matching close. */
    private function headerLength(string $source, int $offset): int
    {
        $depth = 1;
        if (preg_match_all('~<div\b|</div>~', $source, $tags, PREG_OFFSET_CAPTURE, $offset) === false) {
            return strlen($source) - $offset;
        }
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                return $at - $offset;
            }
        }

        return strlen($source) - $offset;
    }

    /** @return array<string, string> */
    private function files(string $directory, string $extension): array
    {
        $root = dirname(__DIR__, 4);
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
