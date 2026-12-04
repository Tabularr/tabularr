<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * An `hx-include` selector must name a container, never a bare input.
 *
 * htmx resolves `hx-include` against the whole document, not against the element's
 * subtree. So `input[name='page_size']` matches every such input on the page, including
 * the ones inside a modal's backdrop, a partial that HTMX swapped in somewhere else, or
 * the page still sitting behind an open dialog. The request then goes out carrying the
 * parameter twice and the server reads whichever copy the parser kept.
 *
 * It reads correctly right up until it does not, which is what makes it worth a build
 * gate rather than a review note. The task-monitor modal shipped exactly this: its filter
 * bar carried a bare `input[name='page_size']`, which also matched the task dashboard's
 * own per-page selector sitting behind the modal. Every request went out with two
 * `page_size` values and worked anyway. The modal is appended last, and PHP keeps the
 * final duplicate of a repeated key. A reordering of the markup, or a second such control
 * appearing anywhere on the page, would have silently repaged the monitor to whatever the
 * page behind it happened to be set to. The fix was to scope it:
 * `#tmr-per-page-combo input[name='page_size']`.
 *
 * So every comma-separated component of an `hx-include` must start with an anchor:
 *
 *  - an id (`#task-monitor-filters`) or a class (`.settings-form`). The normal answer,
 *    and the one to reach for: name the bar, and htmx collects every input inside it,
 *    with unchecked boxes contributing nothing, which is the wanted shape anyway;
 *  - one of htmx's relative keywords (`closest `, `find `, `next `, `previous `, `this`),
 *    which are resolved from the element rather than from the document and so cannot
 *    reach behind a dialog by construction.
 *
 * An attribute or tag selector may follow an anchor as a descendant
 * (`#tmr-per-page-combo input[name='page_size']`); it may not lead.
 *
 * Naming siblings by id one at a time is *permitted* by this test but is still the worse
 * pattern. The task monitor used to do it, and adding a filter then meant editing every
 * other control's include list, where forgetting one silently dropped that filter from
 * the request the moment the user touched a different control. Name the container.
 */
final class HxIncludeMustTargetAContainerTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * htmx's document-relative anchors. Everything else must start with `#` or `.`.
     *
     * @var list<string>
     */
    private const array RELATIVE_KEYWORDS = ['closest ', 'find ', 'next ', 'previous ', 'this'];

    /** @return array<string, array{string}> */
    public static function viewFileProvider(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS_DIR));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'hx-include')) {
                continue;
            }

            $relative = substr($path, strpos($path, 'src/Web/Views/') ?: 0);
            $files[$relative] = [$path];
        }

        self::assertNotSame([], $files, 'no view carries an hx-include — has the scan path moved?');

        return $files;
    }

    #[DataProvider('viewFileProvider')]
    public function testEveryHxIncludeSelectorIsAnchoredToAContainer(string $path): void
    {
        $source = (string) file_get_contents($path);

        foreach ($this->includeValues($source, $path) as [$line, $value]) {
            foreach (explode(',', $value) as $component) {
                $component = trim($component);
                if ($component === '') {
                    continue;
                }

                self::assertTrue(
                    $this->isAnchored($component),
                    sprintf(
                        "%s:%d — hx-include component \"%s\" does not name a container.\n"
                        . "htmx resolves hx-include against the WHOLE document, so a bare input "
                        . "selector also matches the identically-named input on the page behind a "
                        . "modal, in another swapped-in partial, or anywhere else it happens to "
                        . "appear — and the request goes out carrying the parameter twice.\n"
                        . "Start the component with an id (#the-filter-bar), a class, or one of "
                        . "htmx's relative keywords (closest/find/next/previous/this). An "
                        . "attribute selector may FOLLOW an anchor as a descendant — "
                        . "\"#tmr-per-page-combo input[name='page_size']\" — it may not lead.",
                        $path,
                        $line,
                        $component,
                    ),
                );
            }
        }
    }

    #[DataProvider('escapedSelectorProvider')]
    public function testDirectEscapingPreservesSelectorInspection(string $selector, bool $anchored): void
    {
        $source = '<?php $include = ' . var_export($selector, true) . '; ?>'
            . '<button hx-include="<?= ViewEscape::escape($include) ?>"></button>';
        $values = $this->includeValues($source, 'fixture.php');

        self::assertSame([[1, $selector]], $values);
        self::assertSame($anchored, $this->isAnchored($values[0][1]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function escapedSelectorProvider(): iterable
    {
        yield 'container' => ['#filters input[name=page_size]', true];
        yield 'bare input' => ['input[name=page_size]', false];
    }

    /**
     * The `hx-include` values in one view, keyed by line number. Covers both spellings:
     * the attribute in markup, and the `'hx-include' => '…'` entry in the attribute arrays
     * the button/link partials take.
     *
     * A value written as a lone PHP echo of a variable is resolved against that variable's
     * literal assignment in the same file. The task-monitor modal builds its selector
     * that way so it can carry the reasoning in a docblock beside it. Anything else
     * dynamic fails the test rather than being skipped: a selector this guard cannot read
     * is a selector nobody is checking.
     *
     * @return list<array{int, string}>
     */
    private function includeValues(string $source, string $path): array
    {
        // Both spellings, with a backreferenced delimiter so a value may legally contain
        // the OTHER quote. `hx-include="… input[name='page_size']"` is the whole point.
        $pattern = '/hx-include(?:\s*=\s*|["\']\s*=>\s*)(["\'])(.*?)\1/s';
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        $values = [];
        foreach ($matches[2] as [$value, $offset]) {
            $line = substr_count(substr($source, 0, (int) $offset), "\n") + 1;
            $values[] = [$line, $this->resolve($value, $source, $path, $line)];
        }

        return $values;
    }

    /**
     * Turns `<?= $esc($filterInclude) ?>` into the literal `$filterInclude` was assigned
     * in the same file.
     */
    private function resolve(string $value, string $source, string $path, int $line): string
    {
        if (!str_contains($value, '<?')) {
            return $value;
        }

        if (preg_match('/^<\?=\s*(?:(?:\$\w+|ViewEscape::escape)\()?\s*\$(\w+)\s*\)?\s*\?>$/', trim($value), $echo) !== 1) {
            self::fail(sprintf(
                '%s:%d — hx-include is built by an expression this guard cannot read ("%s"). '
                . 'Assign the selector to a variable as a string literal in the same file so the '
                . 'container it names stays checkable.',
                $path,
                $line,
                $value,
            ));
        }

        $assignment = '/\$' . preg_quote($echo[1], '/') . '\s*=\s*(["\'])(.*?)\1\s*;/s';
        if (preg_match($assignment, $source, $literal) !== 1) {
            self::fail(sprintf(
                '%s:%d — hx-include echoes $%s, which has no string-literal assignment in this '
                . 'file. Assign the selector as a literal so the container it names stays '
                . 'checkable.',
                $path,
                $line,
                $echo[1],
            ));
        }

        return $literal[2];
    }

    private function isAnchored(string $component): bool
    {
        if (str_starts_with($component, '#') || str_starts_with($component, '.')) {
            return true;
        }

        foreach (self::RELATIVE_KEYWORDS as $keyword) {
            if (str_starts_with($component, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
