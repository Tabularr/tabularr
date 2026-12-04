<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The app has no bundler: `layout.php` hand-writes an import map from a literal
 * `$mods` list, and every `import … from "app/x"` in the ES modules resolves
 * through it. That makes the list a second copy of the module inventory, and a
 * hand-maintained copy always drifts. A new module that is imported but never
 * added to `$mods` throws
 *
 *     Failed to resolve module specifier "app/x"
 *
 * at load time, which takes down `window.mediaUi` and therefore every inline
 * onclick on the page. Nothing else catches it: PHPUnit does not run the
 * modules, and Vitest resolves `app/*` through its own alias, so the map is
 * never consulted there.
 *
 * The gate compares the map against the imports the modules actually declare.
 */
final class ImportMapCoversEveryModuleTest extends TestCase
{
    private const string LAYOUT = __DIR__ . '/../../../../src/Web/Views/layout.php';

    private const string APP_JS_DIR = __DIR__ . '/../../../../web/assets/js/app';

    /** Trip-wire: a discovery that finds nothing must fail, not pass vacuously. */
    private const int MIN_MODULES = 60;

    public function testEveryImportedModuleIsInTheImportMap(): void
    {
        $mapped = $this->mappedModules();
        $imported = $this->importedModules();

        $this->assertGreaterThanOrEqual(self::MIN_MODULES, count($mapped), 'The $mods list scan found almost nothing.');
        $this->assertGreaterThanOrEqual(self::MIN_MODULES, count($imported), 'The import scan found almost nothing.');

        $missing = array_values(array_diff($imported, $mapped));
        sort($missing);

        $this->assertSame([], $missing, sprintf(
            'These modules are imported as "app/…" but missing from $mods in layout.php, so the browser '
            . 'cannot resolve them: %s',
            implode(', ', $missing),
        ));
    }

    /**
     * A relative `./x.js` import resolves without the map, so it loads with no `?v=` stamp
     * and a browser keeps the old copy after an upgrade.
     */
    public function testNoModuleImportsAnotherByARelativePath(): void
    {
        $relative = [];
        foreach (glob(self::APP_JS_DIR . '/*.js') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/(?:from\s*|import\s*\(\s*)["\'](\.{1,2}\/[^"\']+\.js)["\']/', $source, $paths);
            foreach ($paths[1] as $path) {
                $relative[] = basename($file) . ' imports ' . $path;
            }
        }

        $this->assertSame([], $relative, 'Import app modules as "app/x" so the import map versions them.');
    }

    /**
     * An import with attributes, such as a JSON module, needs Firefox 138 and Safari 17.2, above
     * CODING_STANDARDS "The browser floor", and an older browser fails to parse the graph.
     */
    public function testNoModuleImportsWithAttributes(): void
    {
        $withAttributes = [];
        foreach (glob(self::APP_JS_DIR . '/*.js') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match('/(?:\bfrom\s*["\'][^"\']+["\']|\bimport\s*\([^)]*?,)\s*(?:with|assert)\s*\{/', $source) === 1) {
                $withAttributes[] = basename($file);
            }
        }

        $this->assertSame([], $withAttributes, 'Export the data from a module and import it as "app/x" instead.');
    }

    public function testEveryMappedModuleExistsOnDisk(): void
    {
        $missing = [];
        foreach ($this->mappedModules() as $module) {
            if (!is_file(self::APP_JS_DIR . '/' . $module . '.js')) {
                $missing[] = $module;
            }
        }

        $this->assertSame([], $missing, sprintf(
            'The import map points at modules that do not exist (renamed or deleted): %s',
            implode(', ', $missing),
        ));
    }

    /**
     * The module names listed in layout.php's `$mods` array.
     *
     * @return list<string>
     */
    private function mappedModules(): array
    {
        $layout = (string) file_get_contents(self::LAYOUT);
        if (preg_match('/\$mods\s*=\s*\[(.*?)\];/s', $layout, $match) !== 1) {
            $this->fail('Could not find the $mods list in layout.php — this gate needs updating.');
        }

        preg_match_all("/'([a-z0-9\-]+)'/", $match[1], $names);

        /** @var list<string> $modules */
        $modules = array_values(array_unique($names[1]));

        return $modules;
    }

    /**
     * Every `app/x` specifier the app's own ES modules import.
     *
     * @return list<string>
     */
    private function importedModules(): array
    {
        $specifiers = [];
        foreach (glob(self::APP_JS_DIR . '/*.js') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            // Static `from "app/x"` and dynamic `import("app/x")` alike.
            preg_match_all('/["\']app\/([a-z0-9\-]+)["\']/', $source, $names);
            foreach ($names[1] as $name) {
                $specifiers[$name] = true;
            }
        }

        return array_keys($specifiers);
    }
}
