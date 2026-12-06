<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Prose\IsolatedValueEchoes;
use Tests\Support\ReadsFolders;

/**
 * A view writes each name it shows through `ViewEscape::name()` and each path it shows as the disk
 * has it through `ViewEscape::shownPath()`, so a right-to-left name, or one that holds a direction
 * override, never turns the words or the number beside it around, as "סדרות 4K" would read
 * "4 סדרותK", and never turns the rest of its sentence or its path around.
 *
 * A name is a value whose expression ends in a word such as name, title, folder, file, tag, library,
 * or connection, wherever the view shows it as text: in a sentence, or alone, as a library chip or
 * a group header. Text inside an option of a select is passed, because an option holds text alone
 * and no `<bdi>` element. A path is a value that
 * goes through `$showPath()`, `$showHostPath()`, or `PathNormalizer::forDisplay()`, or whose
 * expression ends in path or dir, wherever the page shows it. An echo that only looks like one, such
 * as a count of files, is allowed by an entry of `data/isolated-value-exceptions.php`, which says why.
 * `tests/js/names-and-paths-are-isolated.test.js` holds the scripts to the same rule.
 */
#[ReadsFolders('src/Web/Views')]
final class NamesAndPathsAreIsolatedTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    private const string EXCEPTIONS = __DIR__ . '/data/isolated-value-exceptions.php';

    /** An expression that ends in the name of a thing a person names, which is not an app constant. */
    private const string NAME = '/^(?:basename|ListWords::joined)\(|(?<![A-Z_]::)(?:\$|->|\[\')\w*?(?:name|title|folder|file|filename|tag|library|connection)s?(?:\'\])?(?:\(\))?$|\$tag\w*->label$/i';

    /** An expression that shows a path, through a path display helper or by its name. */
    private const string PATH = '/^(?:\$show(?:Host)?Path|PathNormalizer::forDisplay|dirname)\(|(?:\$|->|\[\')\w*?(?:path|dir|directory)(?:\'\])?$/i';

    public function testEveryShownNameAndPathIsIsolated(): void
    {
        $exceptions = self::exceptions();
        $used = [];
        $findings = [];
        foreach (self::views() as $relative => $source) {
            foreach (self::echoesOf($source) as $echo) {
                $key = $relative . ' ' . $echo['value'];
                if (isset($exceptions[$key])) {
                    $used[$key] = true;
                    continue;
                }
                $findings[] = $relative . ':' . $echo['line'] . ' ' . $echo['finding'] . ': ' . $echo['value'];
            }
        }

        self::assertSame([], $findings, 'Write a shown name with ViewEscape::name(), a name in an option with ViewEscape::textName(), a shown file name with FileNameText::name(), and a shown path with ViewEscape::shownPath(). A value that is neither goes into tests/Unit/Web/Views/data/isolated-value-exceptions.php with why.');
        self::assertSame([], array_keys(array_diff_key($exceptions, $used)), 'These exceptions allow a value no view echoes any more, so remove them.');
    }

    /**
     * The guard reads a file name drawn by `FileNameText::html()` as a name, passes a name the view
     * writes inside a `<bdi>` element, whole or in parts, asks for `ViewEscape::textName()` in an
     * option, and passes the text of a textarea, which the person edits.
     */
    public function testTheGuardFindsAShownNameAndAShownPath(): void
    {
        $source = "<p>Tabularr has not scanned the <?= ViewEscape::escape(\$names) ?> libraries.</p>\n"
            . "<p>In <strong><?= ViewEscape::escape(\$library->name) ?></strong></p>\n"
            . "<td><?= ViewEscape::escape(\$row['name']) ?></td>\n"
            . "<div title=\"Open <?= ViewEscape::escape(\$title) ?>\"><?= ViewEscape::escape(\$showPath(\$file)) ?></div>\n"
            . "<p>The details are in <?= ViewEscape::shownPath(\$showHostPath(\$logPath)) ?>, from <?= ViewEscape::name(\$appName) ?>.</p>\n"
            . "<?php \$folderLabel = \$folder !== '' ? \$showPath(\$folder) : ''; ?>\n"
            . "<span class=\"dir\"><?= ViewEscape::escape(\$folderLabel) ?></span>\n"
            . "<span class=\"chip\"><?= ViewEscape::escape(\$library->name) ?></span>\n"
            . "<select><option value=\"<?= ViewEscape::escape(\$code) ?>\"><?= ViewEscape::escape(\$languageName) ?></option></select>\n"
            . "<span class=\"chip\"><?= \$name !== '' ? ViewEscape::escape(\$name) : '<em>Untitled library</em>' ?></span>\n"
            . "<td><?= FileNameText::html(\$line['result']) ?></td>\n"
            . "<span class=\"sm-fn\"><bdi><?= FileNameText::html(\$stem) ?><b><?= FileNameText::html(\$suffix) ?></b></bdi></span>\n"
            . "<td><bdi><?= ViewEscape::escape(\$row['title']) ?></bdi> <?= ViewEscape::escape(\$row['name']) ?></td>\n"
            . "<select><option value=\"1\"><?= ViewEscape::textName(\$file['name']) ?></option></select>\n"
            . "<textarea name=\"note\"><?= ViewEscape::escape(\$name) ?></textarea>\n";

        self::assertSame(
            [
                [1, 'shows a name without ViewEscape::name()', '$names'],
                [2, 'shows a name without ViewEscape::name()', '$library->name'],
                [3, 'shows a name without ViewEscape::name()', "\$row['name']"],
                [4, 'shows a path without ViewEscape::shownPath()', '$showPath($file)'],
                [7, 'shows a path without ViewEscape::shownPath()', '$folderLabel'],
                [8, 'shows a name without ViewEscape::name()', '$library->name'],
                [9, 'shows a name in an option or a title without ViewEscape::textName()', '$languageName'],
                [10, 'shows a name without ViewEscape::name()', '$name'],
                [11, 'shows a file name without FileNameText::name()', "\$line['result']"],
                [13, 'shows a name without ViewEscape::name()', "\$row['name']"],
            ],
            array_map(static fn(array $echo): array => [$echo['line'], $echo['finding'], $echo['value']], self::echoesOf($source)),
        );
    }

    /**
     * @return list<array{line: int, value: string, finding: string}>
     */
    private static function echoesOf(string $source): array
    {
        return IsolatedValueEchoes::in($source, self::NAME, self::PATH);
    }

    /** @return array<string, string> Each view's source, keyed by its path under the views folder. */
    private static function views(): array
    {
        $views = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with($path, '.php')) {
                $views[substr($path, strlen(str_replace('\\', '/', self::VIEWS)) + 1)] = (string) file_get_contents($path);
            }
        }
        ksort($views);

        return $views;
    }

    /** @return array<string, string> Each exception's why, keyed by its view and its value. */
    private static function exceptions(): array
    {
        $exceptions = [];
        /** @var list<array{view: string, value: string, why: string}> $entries */
        $entries = require self::EXCEPTIONS;
        foreach ($entries as $entry) {
            $exceptions[$entry['view'] . ' ' . $entry['value']] = $entry['why'];
        }

        return $exceptions;
    }
}
