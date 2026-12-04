<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every dialog that covers the page says `aria-modal="true"`, on its `.modal-content` or on
 * its `.modal-backdrop`. That attribute is what `app/modal-focus` keys on to keep Tab inside the
 * dialog, make the page behind it inert, and give the focus back when it closes, so a dialog
 * without it would leave all three out.
 */
final class DialogsSayAriaModalTest extends TestCase
{
    /** An opening tag, whose quoted attribute values may hold a `>`. */
    private const string TAG = '~<[a-z][a-z0-9-]*\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>~i';

    private const string SAYS_IT = '~aria-modal=\\\\?"true\\\\?"~';

    public function testEveryDialogAViewDrawsSaysAriaModal(): void
    {
        $offenders = [];
        foreach ($this->files('src/Web/Views', 'php') as $path => $source) {
            $offenders = [...$offenders, ...$this->dialogsWithoutIt($path, (string) preg_replace('~<\?(?:php|=)?.*?\?>~s', 'PHP', $source))];
        }

        self::assertSame([], $offenders, 'Give each dialog role="dialog" and aria-modal="true" on its .modal-content.');
    }

    public function testEveryDialogAScriptDrawsSaysAriaModal(): void
    {
        $offenders = [];
        foreach ($this->files('web/assets/js/app', 'js') as $path => $source) {
            $setsItOnABackdrop = preg_match('~\.setAttribute\(\s*["\']aria-modal["\']\s*,\s*["\']true["\']~', $source) === 1;
            if (!$setsItOnABackdrop) {
                $offenders = [...$offenders, ...$this->dialogsWithoutIt($path, $source)];
            }
            if (preg_match_all('~(\w+)\.className\s*=\s*["\'`][^"\'`]*\bmodal-backdrop\b~', $source, $built) === false) {
                continue;
            }
            foreach (array_unique($built[1]) as $element) {
                $setsIt = preg_match('~\b' . preg_quote($element, '~') . '\.setAttribute\(\s*["\']aria-modal["\']\s*,\s*["\']true["\']~', $source) === 1;
                if (!$setsIt && preg_match(self::SAYS_IT, $source) !== 1) {
                    $offenders[] = $path . ': ' . $element;
                }
            }
        }

        self::assertSame([], $offenders, 'A script that builds a .modal-backdrop sets aria-modal="true" on it or on its .modal-content.');
    }

    /** Proves the scan reads a dialog without the attribute, and one that has it on the backdrop. */
    public function testTheScanFindsADialogWithoutIt(): void
    {
        $without = '<div class="modal-backdrop" hidden><div class="modal-content modal-size--md" role="dialog">x</div></div>';
        $onBackdrop = '<div class="modal-backdrop" role="dialog" aria-modal="true" hx-on="a => b"><div class="modal-content">x</div></div>';

        self::assertCount(1, $this->dialogsWithoutIt('new.php', $without));
        self::assertSame([], $this->dialogsWithoutIt('new.php', $onBackdrop));
    }

    /**
     * The `.modal-content` tags in a source that neither say it nor sit in a backdrop that does.
     *
     * @return list<string>
     */
    private function dialogsWithoutIt(string $path, string $source): array
    {
        $offenders = [];
        $backdropSaysIt = false;
        if (preg_match_all(self::TAG, $source, $tags) === false) {
            return [];
        }
        foreach ($tags[0] as $tag) {
            $classes = preg_match('~class=\\\\?"([^"\\\\]*)~', $tag, $class) === 1 ? ' ' . $class[1] . ' ' : '';
            if (str_contains($classes, ' modal-backdrop ')) {
                $backdropSaysIt = preg_match(self::SAYS_IT, $tag) === 1;
            }
            if (str_contains($classes, ' modal-content ') && !$backdropSaysIt && preg_match(self::SAYS_IT, $tag) !== 1) {
                $offenders[] = $path . ': ' . substr($tag, 0, 120);
            }
        }

        return $offenders;
    }

    /**
     * Every file of one extension below a folder of the repository, by its path.
     *
     * @return array<string, string>
     */
    private function files(string $folder, string $extension): array
    {
        $root = dirname(__DIR__, 4);
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $files[substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
