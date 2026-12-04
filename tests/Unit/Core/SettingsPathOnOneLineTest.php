<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Fails on a "Settings →" that a person reads and that is written outside the one shared way
 * of writing it, because a hand-written path can end a line at "Settings →" and put the page's
 * name on the next line.
 *
 * Tabularr's PHP writes a path through `App\Core\Utils\SettingsPath`, its JavaScript through
 * `settingsPath()` and `navigationPath()` in `web/assets/js/app/core.js`, the desktop shell
 * through `settings_path()` in `desktop/src/text.rs`, and the website through
 * `Site\Markdown\NavigationPaths`. Each of those holds the path on one line with no-break
 * spaces. A path spelled with its own no-break spaces counts as hand-written too, so the
 * spacing has one owner. PHP goes through the tokenizer, so a comment or a docblock may name a
 * page as prose does, and the other languages skip a line that opens with a comment.
 */
#[ReadsFolders('desktop/src', 'site/src', 'site/templates', 'web/assets/js/app')]
final class SettingsPathOnOneLineTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** "Settings" and an arrow with any spacing between them, in every spelling a file can hold. */
    private const string HAND_WRITTEN = '/Settings(?:\s|\x{00A0}|&nbsp;|&#160;|\\\u\{0*a0\}|\\\u00a0)*(?:→|&rarr;|&#8594;|\\\u\{2192\}|\\\u2192)/iu';

    /** What a `SettingsPath` value reads as inside a run of strings, so an arrow written after it is found. */
    private const string PATH_VALUE = '<SettingsPath>';

    /** The files that write the path for everything else. */
    private const array OWNERS = [
        'src/Core/Utils/SettingsPath.php',
        'web/assets/js/app/core.js',
        'desktop/src/text.rs',
        'site/src/Markdown/NavigationPaths.php',
    ];

    /**
     * The owners that spell the held path out, in their values or their own tests, so the scan
     * passes them by. `core.js` builds its path from parts, so it is read like any module.
     */
    private const array UNREAD = [
        'src/Core/Utils/SettingsPath.php',
        'desktop/src/text.rs',
        'site/src/Markdown/NavigationPaths.php',
    ];

    /** Folders whose PHP files are read, with the floor of files each must yield. */
    private const array PHP_FOLDERS = ['src' => 1500, 'site/src' => 50, 'site/templates' => 10];

    /** Folders read line by line: the extension, the floor, and what opens a comment line. */
    private const array TEXT_FOLDERS = [
        'web/assets/js/app' => ['extension' => 'js', 'floor' => 200, 'comments' => ['//', '/*', '*']],
        'desktop/src' => ['extension' => 'rs', 'floor' => 5, 'comments' => ['//', '/*', '*']],
    ];

    public function testEverySettingsPathAPersonReadsIsWrittenTheSharedWay(): void
    {
        $offenders = [];
        foreach (self::PHP_FOLDERS as $folder => $floor) {
            $files = $this->filesIn($folder, 'php');
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->handWrittenInPhp($this->read($file)) as $line) {
                    $offenders[] = $file . ':' . $line;
                }
            }
        }
        foreach (self::TEXT_FOLDERS as $folder => $rule) {
            $files = $this->filesIn($folder, $rule['extension']);
            self::assertGreaterThanOrEqual($rule['floor'], count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->handWrittenInText($this->read($file), $rule['comments']) as $line) {
                    $offenders[] = $file . ':' . $line;
                }
            }
        }

        self::assertSame([], $offenders, "Write a Settings page's name through SettingsPath in PHP, settingsPath() in JavaScript, or settings_path() in Rust, so no line ends at \"Settings →\":\n" . implode("\n", $offenders));
    }

    public function testEachOwnerStillExists(): void
    {
        foreach (self::OWNERS as $owner) {
            self::assertFileExists(self::ROOT . '/' . $owner);
        }
    }

    public function testThePhpScanFindsEverySpellingAndSkipsComments(): void
    {
        $source = <<<'PHP'
            <?php
            // Settings → Comment
            /** Settings → Docblock */
            $a = 'Open Settings → Libraries.';
            $b = "Open Settings\u{00A0}→\u{00A0}Libraries.";
            $c = 'Open Settings'
                . ' → Joined.';
            $d = SettingsPath::Libraries->value;
            $e = 'Open Settings &rarr; Entity.';
            $f = 'Check ' . SettingsPath::Connections->value . ' '
                . '→ Path Mappings.';
            $g = 'Check ' . SettingsPath::Connections->then('Path Mappings') . '.';
            ?>
            <span>Open Settings → Markup.</span>
            <span>Open the Settings page.</span>
            PHP;

        self::assertSame([4, 5, 6, 9, 10, 14], $this->handWrittenInPhp($source));
    }

    public function testTheTextScanSkipsCommentLines(): void
    {
        $text = "// Settings → Comment\n"
            . " * Settings → Docblock\n"
            . "toast(\"Open Settings → Libraries.\");\n"
            . "toast(\"Open Settings\\u00A0→\\u00A0Libraries.\");\n"
            . 'toast(`Open ${settingsPath("Libraries")}.`);' . "\n";

        self::assertSame([3, 4], $this->handWrittenInText($text, ['//', '/*', '*']));
    }

    /**
     * The line of each string run in PHP source that writes the path by hand. Pieces joined with
     * a dot read as one, so a path split across two strings is still found, and so is a later
     * step written by hand after a `SettingsPath` value, which `then()` writes instead.
     *
     * @return list<int>
     */
    private function handWrittenInPhp(string $source): array
    {
        $runs = [];
        $run = '';
        $runLine = 0;
        $inPath = false;
        foreach (token_get_all($source) as $token) {
            [$id, $text, $line] = is_array($token) ? $token : [0, $token, 0];
            if ($id === T_STRING && $text === 'SettingsPath') {
                $runLine = $run === '' ? $line : $runLine;
                $run .= self::PATH_VALUE;
                $inPath = true;
                continue;
            }
            if ($inPath && ($id === T_DOUBLE_COLON || $id === T_OBJECT_OPERATOR || $id === T_STRING)) {
                $inPath = $text !== 'value';
                continue;
            }
            $inPath = false;
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML) {
                $runLine = $run === '' ? $line : $runLine;
                $run .= $id === T_CONSTANT_ENCAPSED_STRING ? substr($text, 1, -1) : $text;
                continue;
            }
            if ($id === T_WHITESPACE || $text === '.' || $text === '"') {
                continue;
            }
            $runs[] = [$runLine, $run];
            $run = '';
        }
        $runs[] = [$runLine, $run];

        $lines = [];
        foreach ($runs as [$line, $text]) {
            if (preg_match(self::HAND_WRITTEN, $text) === 1 || preg_match('/' . self::PATH_VALUE . '\s*→/u', $text) === 1) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The number of each line outside a comment that writes the path by hand.
     *
     * @param list<string> $comments What opens a comment line.
     * @return list<int>
     */
    private function handWrittenInText(string $text, array $comments): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            foreach ($comments as $comment) {
                if (str_starts_with($trimmed, $comment)) {
                    continue 2;
                }
            }
            if (preg_match(self::HAND_WRITTEN, $line) === 1) {
                $lines[] = $index + 1;
            }
        }

        return $lines;
    }

    /**
     * Every file under the folder with the extension, relative to the repository, without the unread owners.
     *
     * @return list<string>
     */
    private function filesIn(string $folder, string $extension): array
    {
        $root = self::ROOT . '/' . $folder;
        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== $extension) {
                continue;
            }
            $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (!in_array($relative, self::UNREAD, true)) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $file);
    }
}
