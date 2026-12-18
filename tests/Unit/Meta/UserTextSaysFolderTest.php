<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Fails on text a person reads that says "directory" or "directories" where Tabularr says "folder".
 *
 * The names a program reads keep the word, so the scan reads the word only where it is prose. A
 * string with no white space in it is a name, such as a setting key, a column, a log context key,
 * or the `Directory` element of a Plex answer. The word joined to a name by a hyphen, an
 * underscore, a dot, a slash, a pipe, or an equals sign is part of that name, such as
 * `data-directory-picker`, `/settings/validate-directory`, `mf.directory`, `inode/directory`, a
 * command-line value list such as `single|season|directory`, and a log line's `directories=`. A
 * PHP string that holds SQL is a query, not prose. A noun passed to `CountFormatter::withNoun()`
 * is read even as one word, because it is shown with its count.
 *
 * PHP goes through the tokenizer, so comments and docblocks stay out, and pieces joined with a dot
 * read as one string. A script goes through a small tokenizer that keeps the strings and template
 * literals and drops comments, so a variable named `directories` is never read. Markdown is read
 * line by line without its code spans, fenced blocks, and comments. JSON is read by its string
 * values. CODING_STANDARDS "Prose — text the user reads" states the rule.
 */
#[ReadsFolders(
    'deploy/debian',
    'deploy/linux',
    'deploy/windows',
    'desktop/src',
    'site/content',
    'site/public/assets',
    'site/src',
    'site/templates',
    'web/assets/js/app',
    'web/assets/templates',
)]
final class UserTextSaysFolderTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The word as prose: not joined to a name, and not part of a longer word. */
    private const string WORD = '~(?<![\w./\\\\|$:=-])director(?:y|ies)(?![\w|=/-])~i';

    /**
     * A PHP string that holds a query rather than prose, or a piece of one that a variable split
     * off, such as ` (directory TEXT NOT NULL` or ` AND directory < `.
     */
    private const string SQL = '/\b(?:SELECT|INSERT INTO|UPDATE|DELETE FROM|CREATE (?:TEMP )?(?:TABLE|INDEX)|WHERE|GROUP BY|ORDER BY|JOIN|NOT NULL|IS NULL)\b'
        . '|\(director(?:y|ies)[\s,]|\bdirector(?:y|ies)\s*(?:[=<>]|IN \()/';

    /** The two nouns a count is shown with, which are read even as one word each. */
    private const string COUNTED_NOUNS = "/::withNoun\\([^;]*?,\\s*'([^']*)',\\s*'([^']*)'\\)/";

    /** Folders whose PHP files are read, with the floor of files each must yield. */
    private const array PHP_FOLDERS = [
        'src' => 4000,
        'bin' => 15,
        'web' => 2,
        'site/src' => 100,
        'site/templates' => 15,
    ];

    /** Folders whose scripts are read by the script tokenizer, with the floor of files each must yield. */
    private const array SCRIPT_FOLDERS = [
        'web/assets/js/app' => 200,
        'site/public/assets' => 2,
    ];

    /** Markdown read line by line, with the floor of files each folder must yield. */
    private const array MARKDOWN = [
        'site/content' => 250,
        'README.md' => 1,
    ];

    /** JSON whose every string value a person reads, with the floor of files each must yield. */
    private const array JSON = [
        'site/content' => 1,
        'site/data/app-names.json' => 1,
        'site/data/tasks.json' => 1,
        'web/assets/templates' => 50,
    ];

    /**
     * Folders read line by line where only a quoted string counts: the desktop shell and the
     * scripts an installer runs on a user's machine. A line that opens with one of the comment
     * markers is skipped, and the rest of a Rust file from its `#[cfg(test)]` module on is tests.
     */
    private const array QUOTED_FOLDERS = [
        'desktop/src' => ['extensions' => ['rs'], 'floor' => 25, 'comments' => ['//', '/*', '*']],
        'deploy/windows' => ['extensions' => ['ps1', 'cs', 'iss'], 'floor' => 35, 'comments' => ['#', '<#', '//', '/*', '*', ';']],
        'deploy/debian' => ['extensions' => ['', 'sh'], 'floor' => 3, 'comments' => ['#']],
        'deploy/linux' => ['extensions' => ['sh'], 'floor' => 3, 'comments' => ['#']],
    ];

    /** Files in those folders that build or check a package on a maintainer's machine, with why. */
    private const array DEVELOPER_FILES = [
        'deploy/windows/installer/build-installer.ps1' => 'Builds setup.exe on a maintainer\'s machine.',
        'deploy/windows/installer/verify-install.ps1' => 'The maintainer\'s check of an installed copy on a lab machine.',
        'deploy/windows/shell/build-shell.ps1' => 'Builds the tray program on a maintainer\'s machine.',
        'deploy/windows/sqlite/build-sqlite.ps1' => 'Builds the bundled SQLite on a maintainer\'s machine.',
        'deploy/linux/stage-payload.sh' => 'Stages a package payload on a build machine.',
        'deploy/linux/verify-install.sh' => 'The maintainer\'s check of an installed copy on a lab machine.',
    ];

    /** Folders left out, with why. */
    private const array SKIPPED_FOLDERS = [
        'src/Core/Database/Migration' => 'A migration step matches the words an earlier release stored, so its old words stay.',
    ];

    /** Uses that stay, keyed by file and the words as written, with the reason each stays. */
    private const array ALLOWED = [
        'src/Library/References/ReferenceDirectory.php: directory' => 'A directory of references is a list of them, not a folder.',
        'src/Library/Watch/Kernel32DirectoryChanges.php: directory' => 'A parameter name in the C declarations of a Windows function.',
        'src/Core/Files/FileSystemErrorKind.php: directory' => 'The error messages Linux, macOS, and Windows write, which Tabularr reads and never shows.',
        'src/Tasks/Batch/Processors/BatchProcessor.php: directory' => 'The batch mode named directory, a value the command line takes.',
        'src/Web/About/ProjectCredits.php: Directory' => 'Directory Opus is the name of a program.',
        'site/content/credits.json: Directory' => 'Directory Opus is the name of a program.',
        'README.md: Directory' => 'Directory Opus is the name of a program, in the credits tools/export-site-credits.php writes.',
        'src/Web/Config/SettingsSearchKeywords.php: directory' => 'A search keyword, so a person who types the word directory still finds the setting.',
        'src/Core/Process/ExecutableSearch.php: directory' => 'The error text an operating system gives for a missing program, quoted as a shell shows it.',
    ];

    public function testNoTextAPersonReadsSaysDirectory(): void
    {
        $found = [];
        foreach (self::PHP_FOLDERS as $folder => $floor) {
            $files = $this->filesIn($folder, ['php']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->wordsInPhp($this->read($file)) as [$line, $word]) {
                    $found[] = [$file, $line, $word];
                }
            }
        }
        foreach (self::SCRIPT_FOLDERS as $folder => $floor) {
            $files = $this->filesIn($folder, ['js']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach (self::stringsOfScript($this->read($file)) as [$line, $text]) {
                    foreach ($this->wordsIn($text, $line) as [$at, $word]) {
                        $found[] = [$file, $at, $word];
                    }
                }
            }
        }
        foreach (self::MARKDOWN as $folder => $floor) {
            $files = $this->filesIn($folder, ['md']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->wordsInMarkdown($this->read($file)) as [$line, $word]) {
                    $found[] = [$file, $line, $word];
                }
            }
        }
        foreach (self::JSON as $folder => $floor) {
            $files = $this->filesIn($folder, ['json']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach (self::stringsOf(json_decode($this->read($file), true, flags: JSON_THROW_ON_ERROR), '') as [$pointer, $text]) {
                    foreach ($this->wordsIn($text, 0) as [, $word]) {
                        $found[] = [$file, ' ' . $pointer, $word];
                    }
                }
            }
        }
        foreach (self::QUOTED_FOLDERS as $folder => $rule) {
            $files = array_values(array_diff($this->filesIn($folder, $rule['extensions']), array_keys(self::DEVELOPER_FILES)));
            self::assertGreaterThanOrEqual($rule['floor'], count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->wordsInQuotedLines($this->read($file), $rule['comments']) as [$line, $word]) {
                    $found[] = [$file, $line, $word];
                }
            }
        }

        $offenders = [];
        $used = [];
        foreach ($found as [$file, $line, $word]) {
            $key = $file . ': ' . $word;
            if (array_key_exists($key, self::ALLOWED)) {
                $used[$key] = true;
                continue;
            }
            $offenders[] = $file . ':' . $line . ' writes ' . $word;
        }

        self::assertSame([], $offenders, "Say folder, as the rest of Tabularr does:\n" . implode("\n", $offenders));
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($used))), 'These allowed uses are gone, so their entries go too.');
        self::assertSame([], array_values(array_filter(array_keys(self::DEVELOPER_FILES), static fn(string $file): bool => !is_file(self::ROOT . '/' . $file))), 'These developer files are gone, so their entries go too.');
        self::assertSame([], array_values(array_filter(array_keys(self::SKIPPED_FOLDERS), static fn(string $folder): bool => !is_dir(self::ROOT . '/' . $folder))), 'These skipped folders are gone, so their entries go too.');
    }

    /** A label, a sentence, and markup are read, and a name a program reads is not. */
    public function testTheWordIsReadAsProseAndNotAsAName(): void
    {
        self::assertSame(
            [[1, 'Directory'], [1, 'directory'], [1, 'directories']],
            $this->wordsIn('Backup Directory. Choose directory. Measured 7 data directories.', 1),
        );
        self::assertSame([], $this->wordsIn(
            'data-directory-picker /settings/validate-directory mf.directory inode/directory single|season|directory|all '
            . 'Scope: directories=3 settings-directory-control $directory db_dir directory_count working-directory',
            1,
        ));
    }

    public function testThePhpScanReadsStringsAndMarkupButNotNamesQueriesOrComments(): void
    {
        $source = <<<'PHP'
            <?php
            // The backup directory in a comment.
            /** The temp directory in a docblock. */
            $a = 'The trash directory cannot be written.';
            $b = ['directory' => $path, 'directories' => 3];
            $c = 'SELECT mf.directory AS directory FROM media_files mf';
            $d = 'Measured the data'
                . ' directories.';
            $e = 'Directory';
            $f = CountFormatter::withNoun($count, 'directory', 'directories');
            $g = 'CREATE TEMP TABLE ' . $groups . ' (directory TEXT NOT NULL)';
            ?>
            <div class="settings-directory-control" data-directory-control>
                <strong>Log Directory</strong>
                <button data-directory-picker title="Choose directory"></button>
            </div>
            PHP;

        self::assertSame(
            [[4, 'directory'], [7, 'directories'], [10, 'directory'], [10, 'directories'], [14, 'Directory'], [15, 'directory']],
            $this->wordsInPhp($source),
        );
    }

    public function testTheScriptScanReadsStringsAndTemplatesButNotCodeOrComments(): void
    {
        $script = "// The directory picker in a comment.\n"
            . "const directories = rows.map((r) => r.dataset.dir);\n"
            . "/* a block about the directory */\n"
            . "toast.error(\"The directory picker could not be opened.\");\n"
            . "const html = `\n"
            . "    <section aria-label=\"Choose a Directory\">\n"
            . "        \${modalTitleHtml('Choose a Directory', {extra: 'x'})}\n"
            . "        <p>Every directory \${directories.length}</p>\n"
            . "    </section>`;\n"
            . "const selector = '[data-directory-picker]';\n"
            . "const keywords = ['folder', 'directory'];\n";

        $found = [];
        foreach (self::stringsOfScript($script) as [$line, $text]) {
            foreach ($this->wordsIn($text, $line) as [$at, $word]) {
                $found[] = [$at, $word];
            }
        }

        self::assertSame([[4, 'directory'], [6, 'Directory'], [7, 'Directory'], [8, 'directory']], $found);
    }

    public function testTheMarkdownScanSkipsCodeSpansFencesAndComments(): void
    {
        $page = "---\n"
            . "description: Measures the data directories.\n"
            . "covers:\n"
            . "  - web/assets/js/app/settings-directory-picker.js\n"
            . "---\n"
            . "The Log Directory shows where logs go.\n"
            . "Set `db_dir` or `the directory` in a span.\n"
            . "```\n"
            . "mkdir a directory in a fence\n"
            . "```\n"
            . "<!-- a directory in a comment -->\n"
            . "<!-- fold Which directory holds it? -->\n";

        self::assertSame([[2, 'directories'], [6, 'Directory'], [12, 'directory']], $this->wordsInMarkdown($page));
    }

    public function testTheQuotedScanReadsOnlyTheStringsOfALine(): void
    {
        $script = "# The data directory in a comment\n"
            . "New-Item -ItemType Directory -Path \$dir\n"
            . "Write-Log \"Could not create the data directory \$dir\"\n"
            . "return Err(\"This program is not in a directory.\".into());\n";

        self::assertSame([[3, 'directory'], [4, 'directory']], $this->wordsInQuotedLines($script, ['#']));
    }

    /**
     * Each use of the word in a PHP string or in markup, with the line its string starts on.
     *
     * @return list<array{int, string}>
     */
    private function wordsInPhp(string $source): array
    {
        $words = [];
        $run = '';
        $runLine = 0;
        $flush = function () use (&$run, &$runLine, &$words): void {
            if (preg_match('/\s/', trim($run)) === 1 && preg_match(self::SQL, $run) !== 1) {
                array_push($words, ...$this->wordsIn($run, $runLine));
            }
            $run = '';
        };
        preg_match_all(self::COUNTED_NOUNS, $source, $counted, PREG_OFFSET_CAPTURE);
        foreach ($counted[0] as $index => [, $offset]) {
            $line = substr_count($source, "\n", 0, $offset) + 1;
            foreach ([$counted[1][$index][0], $counted[2][$index][0]] as $noun) {
                array_push($words, ...$this->wordsIn($noun, $line));
            }
        }
        foreach (token_get_all($source) as $token) {
            [$id, $text, $line] = is_array($token) ? $token : [0, $token, 0];
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $text = substr($text, 1, -1);
            }
            if ($id === T_INLINE_HTML) {
                $text = (string) preg_replace('~^[ \t]*//.*$~m', '', $text);
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML) {
                $runLine = $run === '' ? $line : $runLine;
                $run .= $text;
                continue;
            }
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $text === '.' || $text === '"') {
                continue;
            }
            $flush();
        }
        $flush();
        usort($words, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $words;
    }

    /**
     * Each use of the word in a Markdown page outside its code and comments, in the title and the
     * description of its front matter, and in the label of a fold or a tab, which are shown text.
     *
     * @return list<array{int, string}>
     */
    private function wordsInMarkdown(string $text): array
    {
        $words = [];
        $fence = null;
        $frontMatter = false;
        $comment = false;
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $trimmed = trim($line);
            if ($index === 0 && $trimmed === '---') {
                $frontMatter = true;
                continue;
            }
            if ($frontMatter) {
                $frontMatter = $trimmed !== '---';
                if (preg_match('/^(?:title|description):\s*(.+)$/', $trimmed, $shown) === 1) {
                    array_push($words, ...$this->wordsIn($shown[1], $index + 1));
                }
                continue;
            }
            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $opens) === 1) {
                $fence = $fence === null ? substr($opens[1], 0, 3) : (str_starts_with($trimmed, $fence) ? null : $fence);
                continue;
            }
            if ($fence !== null) {
                continue;
            }
            if (preg_match('/^<!--\s+(?:fold|tab)\s+(.+?)\s*-->/', $trimmed, $label) === 1) {
                array_push($words, ...$this->wordsIn($label[1], $index + 1));
                continue;
            }
            if ($comment) {
                $comment = !str_contains($line, '-->');
                continue;
            }
            if (str_starts_with($trimmed, '<!--')) {
                $comment = !str_contains($trimmed, '-->');
                continue;
            }
            array_push($words, ...$this->wordsIn((string) preg_replace('/(`+).+?\1/', '', $line), $index + 1));
        }

        return $words;
    }

    /**
     * Each use of the word in a double-quoted string on a line outside a comment.
     *
     * @param list<string> $comments What opens a comment line.
     * @return list<array{int, string}>
     */
    private function wordsInQuotedLines(string $text, array $comments): array
    {
        $words = [];
        $block = false;
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '#[cfg(test)]') {
                break;
            }
            if ($block) {
                $block = !str_contains($line, '#>') && !str_contains($line, '*/');
                continue;
            }
            foreach ($comments as $comment) {
                if (str_starts_with($trimmed, $comment)) {
                    $block = in_array($comment, ['<#', '/*'], true) && !str_contains($trimmed, $comment === '<#' ? '#>' : '*/');
                    continue 2;
                }
            }
            preg_match_all('/"(?:[^"\\\\]|\\\\.)*"/', $line, $strings);
            foreach ($strings[0] as $string) {
                array_push($words, ...$this->wordsIn(substr($string, 1, -1), $index + 1));
            }
        }

        return $words;
    }

    /**
     * The strings and template-literal text of a script, each with the line it starts on. A
     * comment is dropped, the code inside a template literal's `${}` is read as code, and a string
     * with no white space is a name and left out.
     *
     * @return list<array{int, string}>
     */
    private static function stringsOfScript(string $source): array
    {
        $strings = [];
        $length = strlen($source);
        $line = 1;
        $modes = ['code'];
        $braces = [0];
        $text = '';
        $start = 0;
        $emit = static function () use (&$strings, &$text, &$start): void {
            if (preg_match('/\s/', trim($text)) === 1) {
                $strings[] = [$start, $text];
            }
            $text = '';
        };
        for ($at = 0; $at < $length; $at++) {
            $char = $source[$at];
            $mode = $modes[count($modes) - 1];
            if ($mode === 'code') {
                if ($char === "\n") {
                    $line++;
                } elseif ($char === '/' && ($source[$at + 1] ?? '') === '/') {
                    $end = strpos($source, "\n", $at);
                    $at = ($end === false ? $length : $end) - 1;
                } elseif ($char === '/' && ($source[$at + 1] ?? '') === '*') {
                    $end = strpos($source, '*/', $at + 2);
                    $end = $end === false ? $length : $end + 2;
                    $line += substr_count($source, "\n", $at, $end - $at);
                    $at = $end - 1;
                } elseif ($char === '"' || $char === "'" || $char === '`') {
                    $modes[] = $char;
                    $start = $line;
                } elseif ($char === '{') {
                    $braces[count($braces) - 1]++;
                } elseif ($char === '}') {
                    if ($braces[count($braces) - 1] === 0 && count($modes) > 1) {
                        array_pop($modes);
                        array_pop($braces);
                        $start = $line;
                    } else {
                        $braces[count($braces) - 1]--;
                    }
                }
                continue;
            }
            if ($char === '\\') {
                $text .= $source[$at + 1] ?? '';
                $line += ($source[$at + 1] ?? '') === "\n" ? 1 : 0;
                $at++;
                continue;
            }
            if ($char === "\n") {
                $line++;
            }
            if ($char === $mode) {
                $emit();
                array_pop($modes);
                continue;
            }
            if ($mode === '`' && $char === '$' && ($source[$at + 1] ?? '') === '{') {
                $emit();
                $modes[] = 'code';
                $braces[] = 0;
                $at++;
                continue;
            }
            if ($mode !== '`' && $char === "\n") {
                $emit();
                array_pop($modes);
                continue;
            }
            $text .= $char;
        }

        return $strings;
    }

    /**
     * Each string value under the decoded JSON value, with its JSON pointer.
     *
     * @return list<array{string, string}>
     */
    private static function stringsOf(mixed $value, string $pointer): array
    {
        if (is_string($value)) {
            return preg_match('/\s/', trim($value)) === 1 ? [[$pointer, $value]] : [];
        }
        if (!is_array($value)) {
            return [];
        }
        $strings = [];
        foreach ($value as $key => $item) {
            array_push($strings, ...self::stringsOf($item, $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key)));
        }

        return $strings;
    }

    /**
     * Each use of the word in the text, with the line it stands on when the text starts on the given line.
     *
     * @return list<array{int, string}>
     */
    private function wordsIn(string $text, int $line): array
    {
        preg_match_all(self::WORD, $text, $found, PREG_OFFSET_CAPTURE);

        return array_map(
            static fn(array $match): array => [$line + substr_count($text, "\n", 0, $match[1]), $match[0]],
            $found[0],
        );
    }

    /**
     * Every file under the folder with one of the extensions, relative to the repository. An empty
     * extension takes a file that has none.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    private function filesIn(string $folder, array $extensions): array
    {
        $root = self::ROOT . '/' . $folder;
        if (is_file($root)) {
            return [$folder];
        }
        if (!is_dir($root)) {
            return [];
        }

        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['node_modules', 'target', 'vendor'], true),
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($directories) as $file) {
            if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach (array_keys(self::SKIPPED_FOLDERS) as $skipped) {
                if (str_starts_with($relative, $skipped . '/')) {
                    continue 2;
                }
            }
            $files[] = $relative;
        }
        sort($files);

        return $files;
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $file);
    }
}
