<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\PresetShapeChange;
use App\Core\Database\Migration\PresetShapes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Presets\MadeUpColumnShape;

/** Covers {@see PresetShapes}, and holds each registered change to its folder, its order, and its migration step. */
final class PresetShapesTest extends TestCase
{
    private const string FOLDER = __DIR__ . '/../../../../../src/Core/Database/Migration';

    public function testAKindWithNoChangeIsAtTheFirstVersion(): void
    {
        $shapes = new PresetShapes([new MadeUpColumnShape()]);

        self::assertSame([2, 1], [$shapes->version('column'), $shapes->version('style')]);
        self::assertSame(1, (new PresetShapes([]))->version('column'));
    }

    public function testOnlyTheChangesAboveAConfigsVersionRunAndInOrder(): void
    {
        $third = self::createStub(PresetShapeChange::class);
        $third->method('kind')->willReturn('column');
        $third->method('version')->willReturn(3);
        $third->method('convert')->willReturnCallback(static fn(array $config): array => [...$config, 'after ' . (array_key_exists('key', (array) $config[0]) ? 'key' : 'made_up')]);
        $shapes = new PresetShapes([new MadeUpColumnShape(), $third]);
        $old = [['made_up' => 'x']];

        self::assertSame([['key' => 'x'], 'after key'], $shapes->converted('column', $old, 1));
        self::assertSame([['made_up' => 'x'], 'after made_up'], $shapes->converted('column', $old, 2));
        self::assertSame($old, $shapes->converted('column', $old, 3));
        self::assertSame($old, $shapes->converted('style', $old, 1));
    }

    public function testEveryRegisteredChangeHasItsFileItsOrderAndItsStep(): void
    {
        $files = array_map(static fn(string $file): string => basename($file, '.php'), glob(self::FOLDER . '/PresetShapes/*.php') ?: []);
        $steps = array_map(static fn(string $file): string => (string) file_get_contents($file), glob(self::FOLDER . '/Steps/*.php') ?: []);
        self::assertGreaterThan(50, count($steps));

        self::assertSame([], self::problems(PresetShapes::registered(), $files, $steps));
    }

    public function testTheCheckNamesAChangeWithoutThem(): void
    {
        $change = new MadeUpColumnShape();
        $step = 'return PresetShapeMigration::apply(new MadeUpColumnShape(), $db, $ddl, $logger);';

        self::assertSame([], self::problems([$change], ['MadeUpColumnShape'], [$step]));
        self::assertSame(['MadeUpColumnShape is not in PresetShapes/.'], self::problems([$change], [], [$step]));
        self::assertSame(['MadeUpColumnShape is run by 0 steps.'], self::problems([$change], ['MadeUpColumnShape'], []));
        self::assertSame(['MadeUpColumnShape is run by 2 steps.'], self::problems([$change], ['MadeUpColumnShape'], [$step, $step]));
        self::assertSame(['Other is not registered.'], self::problems([], ['Other'], []));
        self::assertContains('MadeUpColumnShape makes version 2 of column after version 2.', self::problems([$change, $change], ['MadeUpColumnShape'], [$step]));
    }

    /**
     * @param list<PresetShapeChange> $changes
     * @param list<string> $files The classes of the folder.
     * @param list<string> $steps The sources of the migration steps.
     * @return list<string>
     */
    private static function problems(array $changes, array $files, array $steps): array
    {
        $problems = [];
        $versions = [];
        $names = [];
        foreach ($changes as $change) {
            $names[] = $name = (new \ReflectionClass($change))->getShortName();
            $before = $versions[$change->kind()] ?? PresetShapes::FIRST;
            if ($change->version() !== $before + 1) {
                $problems[] = "{$name} makes version {$change->version()} of {$change->kind()} after version {$before}.";
            }
            $versions[$change->kind()] = $change->version();
            if (!in_array($name, $files, true)) {
                $problems[] = "{$name} is not in PresetShapes/.";
            }
            $runs = count(array_filter($steps, static fn(string $step): bool => str_contains($step, "PresetShapeMigration::apply(new {$name}()")));
            if ($runs !== 1) {
                $problems[] = "{$name} is run by {$runs} steps.";
            }
        }
        foreach (array_diff($files, $names) as $file) {
            $problems[] = "{$file} is not registered.";
        }

        return $problems;
    }
}
