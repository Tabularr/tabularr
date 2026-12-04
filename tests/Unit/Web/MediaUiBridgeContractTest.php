<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Ensures every window.mediaUi.X() call (in PHP partials and JS-generated HTML)
 * has a matching window.mediaUi.X = assignment in main.js.
 *
 * This is the machine gate for the rule that only main.js touches `window`. A missing
 * assignment produces "window.mediaUi.X is not a function" at click time.
 *
 * The views used to be most of the population, because an inline `onclick` named a bridge
 * key directly. WO1 item 6 moved that behavior into the modules, so a control names a
 * `data-action` and the bridge is reached from JavaScript alone, plus the
 * `data-modal-dismiss` attribute a modal backdrop carries, which resolves its value against
 * the bridge by name. Both populations are scanned, and `ViewActionsAreRegisteredTest` is
 * the same gate for the attribute that replaced the calls.
 *
 * File discovery is recursive and self-checked.
 *
 * PHP's `glob()` has no `**` operator. The two stars collapse to one, matching
 * one directory level. `glob('src/Web/Views/​**​/*.php')` scanned 69 of 104 view
 * files and skipped both the two layouts at the root and everything nested deeper,
 * including every builder modal: `column-builder-modal.php`,
 * `filter-builder-modal.php`, `style-builder-modal.php`, `task-picker-modal.php`.
 * At the time that was the densest `onclick="mediaUi.…"` surface in the app, worth 39
 * distinct keys the gate could never have seen, and a green run proved nothing about them.
 *
 * A partial scan fails open, so the recursion is paired with floor assertions on the
 * file counts and on the number of call sites found. If a future move or rename
 * makes the walk collect nothing, this test fails loudly instead of passing on an
 * empty set.
 */
final class MediaUiBridgeContractTest extends TestCase
{
    /** Trip-wires: the gate must never shrink to a handful of files. */
    private const int MIN_VIEW_FILES = 90;
    private const int MIN_JS_FILES = 60;
    /**
     * The floor is the JavaScript's own use of the bridge.
     *
     * It was 60 while the views carried 157 inline handlers naming bridge keys. Those are
     * gone, and what is left is what a module reaches for through the bridge rather than
     * through an import, so the floor sits under that rather than under the old markup.
     *
     * The three preset comboboxes' footer buttons took three more with them. Each held a
     * line of JavaScript naming a bridge key, compiled when the button was pressed, and it
     * names a registered action now.
     *
     * The floor is 1 because the population is 1. The eight names left after the footer
     * buttons were the `on*=` handlers the modules were still writing into the markup they
     * build, and they name a `data-action` now too. What the bridge is still for is a
     * console session, the desktop shell and `data-modal-dismiss`, and none of those is a
     * call site in this tree, so a floor under them is not available to be written. The
     * guard that remains here is the diff below, which is what a called-but-unassigned key
     * fails on, plus `testEveryModalDismissNameResolves` and `tests/js/main.test.js`.
     */
    private const int MIN_CALL_SITES = 1;

    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = dirname(__DIR__, 3);
    }

    /**
     * Every file with $extension under $relativePath, at any depth.
     *
     * @return list<string>
     */
    private function filesUnder(string $relativePath, string $extension): array
    {
        $dir = $this->projectRoot . '/' . $relativePath;
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private function readAllFiles(array $files): array
    {
        $contents = [];
        foreach ($files as $file) {
            $data = file_get_contents($file);
            if ($data !== false) {
                $contents[] = $data;
            }
        }
        return $contents;
    }

    public function testViewAndScriptDiscoveryCoversTheWholeTree(): void
    {
        // Guards the gate itself: a scan that collects (almost) nothing would make
        // every assertion below vacuously true.
        $views = $this->filesUnder('src/Web/Views', 'php');
        $js = $this->filesUnder('web/assets/js/app', 'js');

        self::assertGreaterThanOrEqual(
            self::MIN_VIEW_FILES,
            count($views),
            'View discovery collapsed — the mediaUi gate would pass without checking anything.',
        );
        self::assertGreaterThanOrEqual(
            self::MIN_JS_FILES,
            count($js),
            'JS module discovery collapsed — assignments cannot be verified.',
        );

        // The nested builder modals are the reason this walk must recurse.
        $names = array_map('basename', $views);
        foreach (['column-builder-modal.php', 'filter-builder-modal.php', 'style-builder-modal.php', 'task-picker-modal.php'] as $modal) {
            self::assertContains($modal, $names, "Nested view $modal must be in scope.");
        }
    }

    public function testEveryMediaUiCallHasAnAssignment(): void
    {
        $viewFiles = $this->filesUnder('src/Web/Views', 'php');
        $jsFiles = $this->filesUnder('web/assets/js/app', 'js');

        // ----- Collect every mediaUi.X() call site -----
        $calledNames = [];
        $jsContents = $this->readAllFiles($jsFiles);
        foreach ([...$this->readAllFiles($viewFiles), ...$jsContents] as $content) {
            $this->collectMediaUiCalls($content, $calledNames);
        }

        $calledNames = array_values(array_unique($calledNames));
        sort($calledNames);

        self::assertGreaterThanOrEqual(
            self::MIN_CALL_SITES,
            count($calledNames),
            'Far fewer mediaUi.* call sites than expected — the regex or the scan is broken.',
        );

        // ----- Collect every window.mediaUi.X = assignment -----
        $assignedNames = [];
        foreach ($jsContents as $content) {
            $this->collectMediaUiAssignments($content, $assignedNames);
        }

        $assignedNames = array_values(array_unique($assignedNames));
        sort($assignedNames);

        // ----- Diff: called but not assigned = bug -----
        $missing = array_diff($calledNames, $assignedNames);

        self::assertEmpty(
            $missing,
            sprintf(
                "These window.mediaUi.* keys are called but never assigned in main.js:\n  - %s\n\n"
                . "Add the missing import + window.mediaUi.<name> = <name>; assignment to\n"
                . "web/assets/js/app/main.js.",
                implode("\n  - ", $missing),
            ),
        );
    }

    /**
     * Every name a modal backdrop hands to `data-modal-dismiss` resolves to something.
     *
     * The attribute holds a function name rather than an action name, and
     * `executeModalDismissAction` in app/context-menus looks it up in a table of its own
     * first and on the bridge second. A name in neither is a modal that cannot be closed by
     * clicking away from it, and nothing reports one.
     */
    public function testEveryModalDismissNameResolves(): void
    {
        $named = [];
        foreach ($this->readAllFiles($this->filesUnder('src/Web/Views', 'php')) as $content) {
            if (preg_match_all('/data-modal-dismiss="([A-Za-z0-9_]+)"/', $content, $m)) {
                foreach ($m[1] as $name) {
                    $named[$name] = true;
                }
            }
        }

        self::assertNotSame([], $named, 'No data-modal-dismiss attributes found, so the scan is broken.');

        $resolvable = [];
        $bridge = [];
        foreach ($this->readAllFiles($this->filesUnder('web/assets/js/app', 'js')) as $content) {
            // The built-in table in executeModalDismissAction, whose entries read `name: () => `.
            if (preg_match_all('/([A-Za-z0-9_]+): \\(\\) => /', $content, $m)) {
                foreach ($m[1] as $name) {
                    $resolvable[$name] = true;
                }
            }
            // The bridge, which is the fallback that same function reaches for.
            $this->collectMediaUiAssignments($content, $bridge);
        }
        foreach ($bridge as $name) {
            $resolvable[$name] = true;
        }

        $missing = array_diff(array_keys($named), array_keys($resolvable));

        self::assertEmpty(
            $missing,
            sprintf(
                "These modal backdrops name a dismiss handler that does not exist, so clicking away\n"
                . "from the dialog does nothing:\n  - %s",
                implode("\n  - ", $missing),
            ),
        );
    }

    /**
     * @param list<string> $into
     */
    private function collectMediaUiCalls(string $content, array &$into): void
    {
        // Matches: window.mediaUi.foo( or mediaUi.foo(
        // Avoids matches inside string literals like "mediaUi.bitmapSubtitleMode"
        // by requiring the opening paren after optional whitespace.
        if (preg_match_all('/mediaUi\.([A-Za-z0-9_]+)\s*\(/', $content, $m)) {
            foreach ($m[1] as $name) {
                $into[] = $name;
            }
        }
    }

    /**
     * @param list<string> $into
     */
    private function collectMediaUiAssignments(string $content, array &$into): void
    {
        // Matches: window.mediaUi.foo = or mediaUi.foo =
        // Negative lookahead (?!=) avoids matching == / ===
        if (preg_match_all('/mediaUi\.([A-Za-z0-9_]+)\s*=(?!=)/', $content, $m)) {
            foreach ($m[1] as $name) {
                $into[] = $name;
            }
        }
    }
}
