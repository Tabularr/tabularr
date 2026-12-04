<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Every item a row's right-click menu declares names a control that the list's own rows carry.
 *
 * `app/row-menus` runs an item by clicking the row's control marked with the same
 * `data-row-action`, and it leaves out an item whose control the row does not show. So an item
 * whose action no row of the list marks never appears, and nothing fails: New Subtitles
 * declared `edit-subtitles` while its rows marked the button `review`, so the menu had no
 * Review, and it declared nothing for Stop Ignoring.
 *
 * A list's rows are the views and the modules that name the list in `data-row-menu`, or through
 * `RowMenu::row()`, and each declared action must be marked in one of them.
 */
#[ReadsFolders('src/Web', 'web/assets/js/app')]
final class RowMenuItemsNameRowControlsTest extends TestCase
{
    private const string DECLARATIONS = __DIR__ . '/../../../../web/assets/js/app/row-menu-lists.js';

    /** @return iterable<string, array{string, string}> */
    public static function declaredItems(): iterable
    {
        $source = (string) file_get_contents(self::DECLARATIONS);
        // Each declaration runs from its own call to the next one.
        foreach (array_slice(explode('declareRowMenu(', $source), 1) as $declaration) {
            if (preg_match('/^"([^"]+)"/', $declaration, $name) !== 1) {
                continue;
            }
            $list = $name[1];
            preg_match_all('/\baction:\s*"([^"]+)"/', $declaration, $actions);
            foreach ($actions[1] as $action) {
                yield $list . ' offers ' . $action => [$list, $action];
            }
        }
    }

    public function testTheDeclarationsAreRead(): void
    {
        $items = iterator_to_array(self::declaredItems());

        self::assertArrayHasKey('new-subtitle offers review', $items);
        self::assertGreaterThan(10, count($items));
    }

    #[DataProvider('declaredItems')]
    public function testARowOfTheListMarksTheControlTheItemRuns(string $list, string $action): void
    {
        $rows = self::sourcesNaming($list);

        self::assertNotSame([], $rows, sprintf('No view or module draws a row of the "%s" list.', $list));
        $marked = array_filter($rows, static fn(string $source): bool => preg_match('/data-row-action(?:="|\', \'|=\\\\"|: ")' . preg_quote($action, '/') . '\b/', $source) === 1
            || str_contains($source, "'" . $action . "'") && str_contains($source, 'data-row-action'));
        self::assertNotSame([], $marked, sprintf(
            'The "%s" row menu offers "%s", but no row of that list marks a control with data-row-action="%s", so the item never shows.',
            $list,
            $action,
            $action,
        ));
    }

    /**
     * The sources that draw a row of the list, and the partials and modules beside them that
     * hold the row's controls.
     *
     * @return list<string>
     */
    private static function sourcesNaming(string $list): array
    {
        $root = dirname(__DIR__, 4);
        $sources = [];
        foreach ([$root . '/src/Web', $root . '/web/assets/js/app'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true) || $file->getFilename() === 'row-menu-lists.js') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (str_contains($source, 'data-row-action')) {
                    $sources[$file->getPathname()] = $source;
                }
            }
        }
        $naming = array_filter($sources, static fn(string $source): bool => str_contains($source, 'data-row-menu="' . $list . '"')
            || str_contains($source, "RowMenu::row('" . $list . "'")
            || str_contains($source, 'rowMenu: "' . $list . '"'));

        // A list whose rows are put together from several partials names itself in one of them
        // and marks its controls in the others, so every source that marks a control counts
        // once one source names the list.
        return $naming === [] ? [] : array_values($sources);
    }
}
