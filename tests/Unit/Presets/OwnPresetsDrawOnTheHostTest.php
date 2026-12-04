<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use PresetSite\Drawer\DrawerFactory;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\StrictLogger;
use PresetSite\Release\DrawerTree;
use PresetSite\Release\PresetTree;
use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\PresetHost;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds that every preset that comes with Tabularr draws on the preset website's host, where the folder that draws
 * holds only the classes of Tabularr that drawing the made up presets of `DrawingCorpus` loads.
 *
 * The test builds a tree as `presets/bin/build.php` does and runs the build's last step, `check-drawer.php`, over
 * it, so a template or a class that newly needs a class the made up presets never load fails here, in the gate,
 * and not first in a build before an upload.
 */
final class OwnPresetsDrawOnTheHostTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    public function testEveryPresetThatComesWithTabularrDrawsWithTheClassesTheHostHolds(): void
    {
        $root = (string) realpath(self::ROOT);
        $tree = $this->createTemporaryDirectory('presets-own-on-host');
        foreach ((new PresetTree($root))->files() as $path => $source) {
            self::put($tree . '/' . $path, (string) file_get_contents($source));
        }
        DrawingTree::write($tree);
        $record = self::runScript([$root . '/presets/bin/record-drawing.php', $root, $tree . '/' . DrawerFactory::FOLDER], $tree);
        self::assertIsArray($record['files'] ?? null);
        $closure = array_values(array_filter($record['files'], is_string(...)));
        foreach ((new DrawerTree($root, $root))->files($closure) as $path => $source) {
            self::put($tree . '/' . $path, (string) file_get_contents($source));
        }
        $built = CatalogBuilderFactory::create($root . '/presets', $root, new StrictLogger(), PresetHost::NOW)->build('0.1.0-beta', '/preview-assets/0123456789', []);
        foreach ($built['drawings'] as $path => $html) {
            self::put($tree . '/' . Catalog::PREVIEW_DIR . '/' . $path, $html);
        }
        self::put($tree . '/' . Catalog::DATA_FILE, "<?php\n\nreturn " . var_export($built['data'], true) . ";\n");

        $drawn = self::runScript([$root . '/presets/bin/check-drawer.php', $tree], $tree);

        self::assertSame([], $drawn['problems'] ?? null, 'A preset that comes with Tabularr is drawn otherwise, or not at all, on the host.');
        self::assertGreaterThan(400, $drawn['drawings'] ?? 0, 'Fewer drawings than the presets that come with Tabularr make were compared.');
    }

    /**
     * Runs a script of the build in a process of its own, as the build does, and returns what it prints as JSON.
     *
     * @param list<string> $arguments
     * @return array<array-key, mixed>
     */
    private static function runScript(array $arguments, string $tree): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'memory_limit=1G', ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', $tree . '/errors', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $code   = proc_close($process);
        self::assertSame(0, $code, basename($arguments[0]) . ' ended with an error: ' . file_get_contents($tree . '/errors') . $output);

        return (array) json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function put(string $file, string $bytes): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), recursive: true);
        }
        file_put_contents($file, $bytes);
    }
}
