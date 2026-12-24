<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Fails on a text a person reads that writes "id" or "ids" where it means identifiers, because
 * Tabularr writes "ID" and "IDs", as in its labels "TMDB ID" and "IMDb ID". It reads the strings
 * of the PHP under src/, through the tokenizer so comments stay out, and the prose of the manual
 * and the guides, where code spans, fenced code, link targets, placeholders, and the front matter
 * but its description stay out, because a key, a parameter, or a column named `id` keeps its name.
 */
final class UserTextWritesIdsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** "id" or "ids" after a word and a space, as prose writes it, and not as part of a name such as `ids[]` or `tvmaze_id`. */
    private const string PROSE = "/[A-Za-z,] (?:[A-Za-z'\"]+ )*ids?\\b(?![_\\[=(:-])/";

    /**
     * "Id" or "Ids" as a word of a name or a sentence, as a label in Title Case writes it, such as
     * `Folder Id`, after a word and a space or at the start of a text. A string that is the word
     * alone, such as the `Id` key of a JSON answer, is a name and is left out.
     */
    private const string TITLE_CASE = "/[A-Za-z,] Ids?\\b(?![_\\[=(:-])|^['\"]Ids?\\b(?![_\\[=(:'\"-])/";

    /** A string that is a statement of SQL, or a piece of one such as `AS ids FROM`, whose `ids` is a name. */
    private const string SQL = "/^['\"]?\\s*(SELECT|INSERT|UPDATE|DELETE|WITH|CREATE)\\b|\\bAS ids?\\b/i";

    /**
     * A piece of SQL that does not start a statement, such as `' WHERE id = :id'` or `', id '` of an
     * ORDER BY, known by its keywords in capitals or a bound parameter, which prose never holds.
     */
    private const string SQL_PIECE = '/\b(WHERE|ORDER BY|RETURNING|SELECT|FROM|JOIN|GROUP BY|TRIGGER|NOT IN|BETWEEN|AND|LIMIT|INTEGER|PRIMARY KEY)\b|:\w+/';

    /**
     * Strings that keep "id" or "ids", each because no person reads it as prose: the names the
     * statement runner logs a query by, a search keyword that matches in any case, a query
     * parameter's name, a table's name, a security reason read by developers only, and a column
     * template's former name, which a migration step matches in the presets an install saved.
     */
    private const array KEPT = [
        "'Clear invalid artist ids'",
        "'mergeAll ids'",
        "'mapping remote tag ids'",
        "'watch history remote ids'",
        "'episode map server ids'",
        "'episode map listed ids'",
        "'metadata provider title ids'",
        "'metadata provider source ids'",
        "'all title ids'",
        "'work folder title ids'",
        "'external ids'",
        "'Name at least one catalog in ids.'",
        "'Live media_file ids in scope: '",
        "'POST because the selection is a list of ids too long for a query string.'",
        "'series of an id'",
        "'highest title id'",
        "'metadata provider titles by provider id'",
        "'metadata provider rows by provider id'",
        "'tryClaimFileForProcessing(along by id)'",
        "'stage id'",
        "'imdb id'",
        "'tvdb id'",
        "'tmdb id'",
        "'/System/Info/Public answered without an Id.'",
        "'External ids'",
        "'column|External ids'",
    ];

    /** The words of each language a subtitle is read by, which hold the Latin and the Maltese `id` and no text a person reads. */
    private const string WORD_LISTS = 'LanguageVocabulary.php';

    public function testNoStringUnderSrcWritesIds(): void
    {
        $found = [];
        $read = 0;
        foreach ($this->files(self::ROOT . '/src', 'php') as $file) {
            $source = (string) file_get_contents($file->getPathname());
            $read++;
            if ($file->getFilename() === self::WORD_LISTS || preg_match('/\b[iI]ds?\b/', $source) !== 1) {
                continue;
            }
            foreach (token_get_all($source) as $token) {
                if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    continue;
                }
                $text = $token[1];
                if (in_array(trim($text), self::KEPT, true) || preg_match(self::SQL, trim($text)) === 1 || preg_match(self::SQL_PIECE, $text) === 1) {
                    continue;
                }
                if (preg_match(self::PROSE, $text) === 1 || preg_match(self::TITLE_CASE, $text) === 1) {
                    $found[] = $this->relative($file) . ':' . $token[2] . ' ' . substr((string) preg_replace('/\s+/', ' ', $text), 0, 120);
                }
            }
        }

        self::assertGreaterThan(4000, $read, 'The test read too few files to mean anything.');
        self::assertSame([], $found, "These strings write \"id\" or \"ids\", which a person reads as \"ID\" or \"IDs\":\n" . implode("\n", $found));
    }

    /**
     * The browser modules write the texts of dialogs and tooltips, so their quoted strings follow the
     * same rule. Comments are dropped first, and a selector or a key in a string has no word and a
     * space before its `id`.
     */
    public function testNoStringOfTheBrowserModulesWritesIds(): void
    {
        $found = [];
        $read = 0;
        foreach ($this->files(self::ROOT . '/web/assets/js', 'js') as $file) {
            $read++;
            $source = (string) preg_replace_callback('#/\*.*?\*/#s', static fn(array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")), (string) file_get_contents($file->getPathname()));
            foreach (explode("\n", $source) as $index => $line) {
                if (str_starts_with(ltrim($line), '//')) {
                    continue;
                }
                preg_match_all('/"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|`(?:[^`\\\\]|\\\\.)*`/', $line, $strings);
                foreach ($strings[0] as $string) {
                    if (preg_match(self::PROSE, $string) === 1) {
                        $found[] = $this->relative($file) . ':' . ($index + 1) . ' ' . substr($string, 0, 120);
                    }
                }
            }
        }

        self::assertGreaterThan(200, $read, 'The test read too few modules to mean anything.');
        self::assertSame([], $found, "These strings write \"id\" or \"ids\", which a person reads as \"ID\" or \"IDs\":\n" . implode("\n", $found));
    }

    public function testNoManualOrGuidePageWritesIds(): void
    {
        $found = [];
        $read = 0;
        foreach (['manual', 'guides'] as $folder) {
            foreach ($this->files(self::ROOT . '/site/content/' . $folder, 'md') as $file) {
                $read++;
                foreach ($this->proseLines((string) file_get_contents($file->getPathname())) as $number => $line) {
                    if (preg_match('/(?<![\w$.\/-])(?:ids?|Ids?)\b(?![_\[=(:\/.-]\w)/', $line) === 1) {
                        $found[] = $this->relative($file) . ':' . $number . ' ' . substr($line, 0, 120);
                    }
                }
            }
        }

        self::assertGreaterThan(100, $read, 'The test read too few pages to mean anything.');
        self::assertSame([], $found, "These lines write \"id\" or \"ids\", which a person reads as \"ID\" or \"IDs\":\n" . implode("\n", $found));
    }

    /**
     * The topic docs under docs/ write "ID" in their prose too, because their reader is a developer
     * who reads the same word in the labels, while a key, a parameter, or a column named `id` keeps
     * its name in a code span.
     */
    public function testNoDeveloperDocWritesIds(): void
    {
        $found = [];
        $read = 0;
        foreach ($this->files(self::ROOT . '/docs', 'md') as $file) {
            $read++;
            foreach ($this->proseLines((string) file_get_contents($file->getPathname())) as $number => $line) {
                if (preg_match('/(?<![\w$.\/-])(?:ids?|Ids?)\b(?![_\[=(:\/.-]\w)/', $line) === 1) {
                    $found[] = $this->relative($file) . ':' . $number . ' ' . substr($line, 0, 120);
                }
            }
        }

        self::assertGreaterThan(50, $read, 'The test read too few docs to mean anything.');
        self::assertSame([], $found, "These lines write \"id\" or \"ids\", which a developer reads as \"ID\" or \"IDs\":\n" . implode("\n", $found));
    }

    /**
     * A page's lines a person reads as prose, by their line number, with code spans, link targets,
     * and placeholders taken out, and with fenced code and the front matter but its description left out.
     *
     * @return array<int, string>
     */
    private function proseLines(string $page): array
    {
        $lines = explode("\n", $page);
        $inFrontMatter = ($lines[0] ?? '') === '---';
        $fenced = false;
        $prose = [];
        foreach ($lines as $index => $line) {
            if ($index > 0 && $inFrontMatter && $line === '---') {
                $inFrontMatter = false;
                continue;
            }
            if ($inFrontMatter && !str_starts_with($line, 'description:')) {
                continue;
            }
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = !$fenced;
                continue;
            }
            if (!$fenced) {
                $prose[$index + 1] = (string) preg_replace('/`[^`]*`|\]\([^)]*\)|\{[^{}]*\}/', '', $line);
            }
        }

        return $prose;
    }

    /** @return list<SplFileInfo> */
    private function files(string $root, string $extension): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === $extension) {
                $files[] = $file;
            }
        }

        return $files;
    }

    private function relative(SplFileInfo $file): string
    {
        return str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT) + 1));
    }
}
