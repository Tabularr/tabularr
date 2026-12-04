<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Execution\Models\BuiltInTaskPreset;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\TaskPresets\BuiltInPresetFixtureTask;

/**
 * Holds every built-in preset of every task to the contract of `#[Task(builtInPresets: …)]`:
 * a kebab key unique to its task, a name unique among its task's built-ins ignoring case, a
 * description, options that pass TaskPresetOptionsValidator, and replaced keys that no
 * built-in of the task still declares. A task that declares
 * built-ins is checked here with no test of its own.
 *
 * The fixture task runs through the same checks beside the real built-ins.
 */
final class BuiltInPresetContractTest extends TestCase
{
    public static function fixtureDefinition(): TaskDefinition
    {
        $attribute = (new TaskClassScanner())->getAttribute(BuiltInPresetFixtureTask::class);
        self::assertNotNull($attribute);

        return TaskRegistry::fromAttribute(BuiltInPresetFixtureTask::class, $attribute);
    }

    public function testTheAttributeCarriesBuiltInsToTheDefinition(): void
    {
        $presets = self::fixtureDefinition()->getBuiltInPresets();

        self::assertSame(['standard', 'one-line'], array_map(static fn(BuiltInTaskPreset $preset): string => $preset->key, $presets));
        self::assertSame('f1c7e0a1:one-line', $presets[1]->storedKey());
        self::assertSame('Fixture One Line', $presets[1]->name);
        self::assertSame('Shapes each subtitle toward one wide line.', $presets[1]->description);
        self::assertSame(BuiltInPresetFixtureTask::BUILT_IN_PRESETS[1]['options'], $presets[1]->options);
    }

    public function testEveryBuiltInPresetKeepsTheContract(): void
    {
        $definitions = [...array_values((new TaskRegistry())->all()), self::fixtureDefinition()];
        $validator = new TaskPresetOptionsValidator();
        $checked = 0;
        foreach ($definitions as $definition) {
            $keys = [];
            $names = [];
            $replacedKeys = [];
            foreach ($definition->getBuiltInPresets() as $preset) {
                $where = $definition->getLabel() . ' built-in "' . $preset->key . '"';
                self::assertMatchesRegularExpression(BuiltInTaskPreset::KEY_PATTERN, $preset->key, $where . ' needs a kebab-case key.');
                self::assertNotContains($preset->key, $keys, $where . ' repeats a key of its task.');
                $keys[] = $preset->key;

                self::assertSame(trim($preset->name), $preset->name, $where . ' has spaces around its name.');
                self::assertNotSame('', $preset->name, $where . ' needs a name.');
                $folded = mb_strtolower($preset->name);
                self::assertArrayNotHasKey($folded, $names, $where . ' shares its name with ' . ($names[$folded] ?? '') . '.');
                $names[$folded] = $where;

                self::assertNotSame('', trim($preset->description), $where . ' needs a description, which every preset menu shows.');

                $check = $validator->check($preset->options, $definition);
                self::assertSame([], $check->problems, $where . ' has options its task does not take.');
                foreach ($preset->replaces as $replaced) {
                    self::assertMatchesRegularExpression(BuiltInTaskPreset::KEY_PATTERN, $replaced, $where . ' replaces a key that is not kebab case.');
                    self::assertNotContains($replaced, $replacedKeys, $where . ' replaces a key another built-in of its task replaces too.');
                    $replacedKeys[] = $replaced;
                }
                $checked++;
            }
            // A replaced built-in left the code, so no built-in of the task still declares it.
            self::assertSame([], array_values(array_intersect($replacedKeys, $keys)), $definition->getLabel() . ' replaces a built-in it still declares.');
        }

        self::assertGreaterThanOrEqual(10, $checked, 'The built-ins of the fixture task and both Fix tasks are checked.');
    }
}
