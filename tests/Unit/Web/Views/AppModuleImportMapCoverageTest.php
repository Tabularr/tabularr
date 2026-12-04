<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * Every `app/…` module any other module imports is in the layout's import map.
 *
 * The map is a hand-written list in `layout.php`, and a browser resolves `app/x` only through
 * it. A module left out of the list does not fail quietly in its own corner: the import throws
 * `Failed to resolve module specifier`, which aborts the whole module graph, so `main.js` never
 * runs and every piece of page JavaScript stops. A new module added and wired correctly in every
 * other respect takes the application's front end down on the page that loads it.
 *
 * Nothing else catches it. A Vitest suite resolves `app/…` through its own alias, so it passes
 * on a module the browser could never load, and a PHP view test renders markup without running
 * a script.
 *
 * The list is read as source rather than by rendering the layout, because the layout wants a
 * request's worth of variables and this question is about a literal array in it.
 */
final class AppModuleImportMapCoverageTest extends TestCase
{
    private const string LAYOUT = __DIR__ . '/../../../../src/Web/Views/layout.php';

    private const string APP_JS_DIR = __DIR__ . '/../../../../web/assets/js/app';

    public function testEveryImportedModuleIsInTheImportMap(): void
    {
        $mapped = self::mappedModules();

        $missing = [];
        foreach (glob(self::APP_JS_DIR . '/*.js') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match_all('/["\']app\/([a-z0-9-]+)["\']/i', $source, $matches) < 1) {
                continue;
            }
            foreach ($matches[1] as $module) {
                if (!in_array($module, $mapped, true)) {
                    $missing[] = $module . ' (imported by ' . basename($file) . ')';
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)));
    }

    /** A mapped name that has no file resolves to a 404 at run time, which fails the same way. */
    public function testEveryMappedModuleExists(): void
    {
        $missing = [];
        foreach (self::mappedModules() as $module) {
            if (!is_file(self::APP_JS_DIR . '/' . $module . '.js')) {
                $missing[] = $module;
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * The module names the layout publishes, out of its `$mods` array.
     *
     * @return list<string>
     */
    private static function mappedModules(): array
    {
        $source = (string) file_get_contents(self::LAYOUT);
        if (preg_match('/\$mods = \[(?<list>.*?)\];/s', $source, $matches) !== 1) {
            self::fail('no $mods array in layout.php');
        }

        self::assertGreaterThan(0, preg_match_all("/'([a-z0-9-]+)'/i", $matches['list'], $names), 'no module names in $mods');

        return array_values(array_unique($names[1]));
    }
}
