<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins which preset options fit their task and the sentence each misfit gets. */
final class TaskPresetOptionsValidatorTest extends TestCase
{
    private static function definition(bool $sharedOptions = true): TaskDefinition
    {
        return new TaskDefinition('a1b2c3d4', self::class, 'Example Task', '', true, false, 1, 'user', [
            ['key' => 'merge', 'type' => 'checkbox', 'label' => 'Merge Lines'],
            ['key' => 'limit', 'type' => 'number', 'label' => 'Limit', 'min' => 1, 'max' => 10],
            ['key' => 'ratio', 'type' => 'number', 'label' => 'Ratio', 'step' => 0.1],
            ['key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'options' => [['value' => 'fast', 'label' => 'Fast'], ['value' => 'slow', 'label' => 'Slow']]],
            ['key' => 'flat', 'type' => 'select', 'label' => 'Flat', 'options' => ['any', 'all']],
            ['key' => 'free', 'type' => 'select', 'label' => 'Free'],
            ['key' => 'langs', 'type' => 'tag-input', 'label' => 'Languages'],
            ['key' => 'order', 'type' => 'ordered-list'],
            ['key' => 'folder', 'type' => 'folder', 'label' => 'Folder'],
            ['key' => 'note', 'label' => 'Note'],
        ], [], sharedOptions: $sharedOptions);
    }

    public function testOptionsThatFitTheirFieldsPassUnchanged(): void
    {
        $options = [
            'merge' => false, 'limit' => 10, 'ratio' => 0.5, 'mode' => 'slow', 'flat' => 'all', 'free' => 'anything',
            'langs' => ['en', 'ja'], 'order' => [], 'folder' => '/media', 'note' => '', 'dry_run' => true,
        ];

        $check = (new TaskPresetOptionsValidator())->check($options, self::definition());

        self::assertTrue($check->isValid(), implode("\n", $check->problems));
        self::assertSame($options, $check->options);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('misfits')]
    public function testAMisfitIsListedAndLeftOut(array $options, string $problem): void
    {
        $check = (new TaskPresetOptionsValidator())->check(['free' => 'kept', ...$options], self::definition());

        self::assertSame([$problem], $check->problems);
        self::assertSame(['free' => 'kept'], $check->options);
        self::assertFalse($check->isValid());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function misfits(): array
    {
        return [
            'unknown key' => [['bogus' => 1], '"bogus" is not an option of Example Task.'],
            'checkbox given text' => [['merge' => 'true'], 'Merge Lines (merge) takes on or off.'],
            'whole number given a fraction' => [['limit' => 2.5], 'Limit (limit) takes a whole number.'],
            'whole number given text' => [['limit' => '5'], 'Limit (limit) takes a whole number.'],
            'number under its minimum' => [['limit' => 0], 'Limit (limit) takes a number of at least 1.'],
            'number over its maximum' => [['limit' => 11], 'Limit (limit) takes a number of at most 10.'],
            'fraction given text' => [['ratio' => '0.5'], 'Ratio (ratio) takes a number.'],
            'select outside its choices' => [['mode' => 'medium'], 'Mode (mode) takes one of: fast, slow.'],
            'flat select outside its choices' => [['flat' => 'some'], 'Flat (flat) takes one of: any, all.'],
            'select given a number' => [['flat' => 3], 'Flat (flat) takes one of its choices.'],
            'list given text' => [['langs' => 'en'], 'Languages (langs) takes a list of text values.'],
            'list holding a number' => [['langs' => ['en', 3]], 'Languages (langs) takes a list of text values.'],
            'list keyed by name' => [['langs' => ['a' => 'en']], 'Languages (langs) takes a list of text values.'],
            'unlabeled field given a list' => [['order' => 'x'], '"order" takes a list of text values.'],
            'text given a number' => [['note' => 4], 'Note (note) takes text.'],
            'folder given a flag' => [['folder' => false], 'Folder (folder) takes text.'],
        ];
    }

    public function testAMasterOptionIsUnknownToATaskWithoutTheMasterSection(): void
    {
        $check = (new TaskPresetOptionsValidator())->check(['dry_run' => true], self::definition(sharedOptions: false));

        self::assertSame(['"dry_run" is not an option of Example Task.'], $check->problems);
    }
}
