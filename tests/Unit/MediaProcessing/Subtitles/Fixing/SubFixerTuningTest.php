<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTuning;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The numeric SubFixer tunables reach the pipeline from a task run, and the three lists in
 * {@see SubFixerTuning} name the same keys.
 */
final class SubFixerTuningTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function tunableKeys(): array
    {
        $keys = [];
        foreach (array_keys(SubFixerTuning::TUNABLES) as $key) {
            $keys[$key] = [$key];
        }
        return $keys;
    }

    public function testTheThreeListsNameTheSameTunablesWithTheSameDefaults(): void
    {
        $schemaKeys = array_column(SubFixerTuning::SCHEMA, 'key');
        self::assertSame(array_keys(SubFixerTuning::TUNABLES), $schemaKeys, 'the schema lists every tunable in order');
        self::assertSame(array_keys(SubFixerTuning::TUNABLES), array_keys(SubFixerTuning::DEFAULTS));
        foreach (SubFixerTuning::TUNABLES as $key => [, , $default]) {
            if ($key === 'wrap_above_chars') {
                continue;
            }
            self::assertSame($default, SubFixerTuning::DEFAULTS[$key], $key);
        }
    }

    /** A task wraps only a row longer than any official subtitle holds, and the pipeline at its own length. */
    public function testATaskWrapsLaterThanThePipeline(): void
    {
        self::assertSame(SubFixerOptions::DEFAULT_TASK_TOO_MANY_CHARS_BREAK, SubFixerTuning::DEFAULTS['wrap_above_chars']);
        self::assertSame(SubFixerOptions::DEFAULT_TOO_MANY_CHARS_BREAK, SubFixerTuning::TUNABLES['wrap_above_chars'][2]);
        $mapped = (new SubFixerTaskOptionsMapper())->map([]);
        self::assertSame(SubFixerOptions::DEFAULT_TASK_TOO_MANY_CHARS_BREAK, $mapped->TOO_MANY_CHARS_BREAK);
    }

    public function testFixSubtitleFilesDeclaresEveryTunableWithItsDefault(): void
    {
        $task = (new \ReflectionClass(FixSubtitleFiles::class))->getAttributes(Task::class)[0]->newInstance();
        $schemaKeys = array_column($task->optionsSchema, 'key');
        foreach (SubFixerTuning::DEFAULTS as $key => $default) {
            self::assertContains($key, $schemaKeys);
            self::assertSame($default, $task->defaults[$key] ?? null, $key);
        }
    }

    public function testEveryFractionalTunableDeclaresAFractionalStep(): void
    {
        foreach (SubFixerTuning::SCHEMA as $field) {
            [, $type] = SubFixerTuning::TUNABLES[$field['key']];
            if ($type === 'float') {
                self::assertIsFloat($field['step'] ?? null, $field['key'] . ' would run as an integer without a step');
            }
        }
    }

    /**
     * A tunable moves one pipeline property and nothing else, and it is the property its flag
     * names.
     */
    #[DataProvider('tunableKeys')]
    public function testEachTunableMovesExactlyItsOwnProperty(string $key): void
    {
        [$flag, $type, $default] = SubFixerTuning::TUNABLES[$key];
        $value = $type === 'float' ? $default + 0.25 : $default + 7;

        $mapper = new SubFixerTaskOptionsMapper();
        $baseline = $mapper->map([]);
        $fromTask = $mapper->map([$key => $value]);

        $changed = [];
        foreach (get_object_vars($baseline) as $property => $before) {
            if ($fromTask->$property !== $before) {
                $changed[] = $property;
            }
        }
        // Wrap Length Threshold is also the longest row the wrap allows in a cue of several
        // rows, so it moves that limit with it, to the same value.
        if ($key === 'wrap_above_chars') {
            self::assertEquals($value, $fromTask->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK);
            $changed = array_values(array_diff($changed, ['TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK']));
        }
        self::assertCount(1, $changed, $key . ' moved ' . implode(', ', $changed));
        self::assertEquals($value, $fromTask->{$changed[0]});
        self::assertEquals(SubFixerTuning::DEFAULTS[$key], $baseline->{$changed[0]}, 'no option keeps the task default');

        self::assertEquals($value, (new SubFixerOptions([$flag => (string) $value]))->{$changed[0]});
    }

    public function testANonNumericValueKeepsTheDefault(): void
    {
        $options = (new SubFixerTaskOptionsMapper())->map(['target_chars_per_second' => 'fast']);

        self::assertSame(SubFixerOptions::DEFAULT_TARGET_CHAR_PER_SEC, $options->TARGET_CHAR_PER_SEC);
    }
}
