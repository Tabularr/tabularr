<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\RowReference;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskOptionSchemaCheck;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each rule of the option schema check, on a definition built for it. */
final class TaskOptionSchemaCheckTest extends TestCase
{
    /**
     * @param array<int|string, mixed> $defaults
     * @param array<int|string, mixed> $schema
     * @param list<string> $hidden
     */
    private static function definition(array $defaults, array $schema, bool $sharedOptions = true, array $hidden = []): TaskDefinition
    {
        return TaskRegistry::fromAttribute('Tabularr\ScriptTasks\Fixture', new Task(
            key: '9e0c41aa',
            label: 'Fixture Task',
            writesFiles: false,
            defaults: $defaults,
            optionsSchema: $schema,
            sharedOptions: $sharedOptions,
            hiddenSharedOptions: $hidden,
        ));
    }

    public function testASchemaThatKeepsEveryRuleHasNoProblem(): void
    {
        $definition = self::definition(
            ['max_size_mb' => 300, 'audio_languages' => ['eng'], 'keep_small' => false, 'ratio' => 0.5, 'as_of' => '', 'library_ids' => [], 'connection_ids' => [], 'tmdb_id' => 0],
            [
                ['key' => 'max_size_mb', 'type' => 'number', 'label' => 'Size Limit', 'description' => 'Lists files under it.'],
                ['key' => 'audio_languages', 'type' => 'tag-input', 'label' => 'Languages', 'suggest' => ValueCatalog::AudioLanguage],
                ['key' => 'keep_small', 'type' => 'checkbox', 'label' => 'Keep Small Files'],
                ['key' => 'ratio', 'type' => 'number', 'label' => 'Ratio', 'step' => 0.05],
                ['key' => 'as_of', 'type' => 'date', 'label' => 'Date', 'min' => '2020-01-01'],
                ['key' => 'library_ids', 'type' => 'tag-input', 'label' => 'Libraries', RowReference::KEY => RowReference::Library],
                ['key' => 'connection_ids', 'type' => 'tag-input', 'label' => 'Connections', 'suggest' => ValueCatalog::Connection],
                ['key' => 'tmdb_id', 'type' => 'number', 'label' => 'TMDB Title'],
            ],
        );

        self::assertSame([], (new TaskOptionSchemaCheck())->problems($definition));
    }

    /** @return iterable<string, array{TaskDefinition, string}> */
    public static function brokenDefinitions(): iterable
    {
        yield 'a master field restated' => [
            self::definition(['include_extensions' => ['mkv']], [['key' => 'include_extensions', 'type' => 'tag-input', 'label' => 'Extensions', 'suggest' => ValueCatalog::Extension]]),
            'include_extensions: restates a field the master section already renders, so the master copy wins',
        ];
        yield 'a field under the key of the run\'s target files' => [
            self::definition(['files' => 'removed'], [['key' => 'files', 'type' => 'select', 'label' => 'Files', 'options' => ['removed', 'current']]]),
            'files: is the key of the run\'s target paths, so the run reads its value as paths to process',
        ];
        yield 'a field with no default' => [
            self::definition([], [['key' => 'limit', 'type' => 'number', 'label' => 'Limit']]),
            'limit: has no entry in defaults, so the panel opens it empty while the task falls back to its own value',
        ];
        yield 'a fractional default with a whole step' => [
            self::definition(['ratio' => 0.025], [['key' => 'ratio', 'type' => 'number', 'label' => 'Ratio']]),
            'ratio: defaults to 0.025 but declares the whole step 1, so every value is rounded to an int',
        ];
        yield 'a hidden master option that does not exist' => [
            self::definition([], [], hidden: ['no_such_option']),
            'no_such_option: is hidden but is not a master option',
        ];
        yield 'a suggest that is no catalog' => [
            self::definition(['codes' => []], [['key' => 'codes', 'type' => 'tag-input', 'label' => 'Codes', 'suggest' => 'language']]),
            'codes: suggests a catalog that is not a ValueCatalog case',
        ];
        yield 'a row id with a lowest number' => [
            self::definition(['library_id' => 0], [['key' => 'library_id', 'type' => 'number', 'label' => 'Library', 'reference' => RowReference::Library, 'min' => 1]]),
            'library_id: holds a row ID and declares a lowest number, so an empty field would become that ID',
        ];
        yield 'row ids of a kind that is no case' => [
            self::definition(['shelf' => 0], [['key' => 'shelf', 'type' => 'number', 'label' => 'Shelf', 'reference' => 'library']]),
            'shelf: declares row IDs of a kind that is not a RowReference case',
        ];
        yield 'a library id with no kind' => [
            self::definition(['library_id' => 0], [['key' => 'library_id', 'type' => 'number', 'label' => 'Library']]),
            'library_id: holds row IDs of this installation and does not declare their kind, so a settings file could not carry them',
        ];
        yield 'a select without choices' => [
            self::definition(['mode' => 'a'], [['key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'options' => ['a' => 'A']]]),
            'mode: is a select that does not list its choices as strings or value and label pairs',
        ];
        yield 'a language list without a language catalog' => [
            self::definition(['keep_languages' => []], [['key' => 'keep_languages', 'type' => 'tag-input', 'label' => 'Languages']]),
            'keep_languages: is a list of languages that suggests no language catalog',
        ];
        yield 'an extension list without the extension catalog' => [
            self::definition(['sidecar_exts' => []], [['key' => 'sidecar_exts', 'type' => 'tag-input', 'label' => 'Sidecars']]),
            'sidecar_exts: is a list of extensions that does not suggest the extension catalog',
        ];
        yield 'a skipped field declared true' => [
            self::definition(['scope' => 'a'], [['key' => 'scope', 'type' => 'text', 'label' => 'Scope', 'showInTaskPicker' => true]]),
            'scope: declares showInTaskPicker as something other than false',
        ];
        yield 'a skipped field that is required' => [
            self::definition(['scope' => 'a'], [['key' => 'scope', 'type' => 'text', 'label' => 'Scope', 'showInTaskPicker' => false, 'required' => true]]),
            NameMark::fromStars('scope: is required but the *Run Task* panel skips it'),
        ];
        yield 'a skipped master field without a default' => [
            self::definition([], [['key' => 'include_extensions', 'type' => 'tag-input', 'label' => 'Extensions', 'suggest' => ValueCatalog::Extension, 'showInTaskPicker' => false]], hidden: ['include_extensions']),
            NameMark::fromStars('include_extensions: the *Run Task* panel skips it, so it needs a default'),
        ];
        yield 'a description that names an option key' => [
            self::definition(['max_size_mb' => 1], [['key' => 'max_size_mb', 'type' => 'number', 'label' => 'Size Limit', 'description' => 'Set max_size_mb to a size.']]),
            'max_size_mb: its description names the option key max_size_mb',
        ];
        yield 'a checkbox label of five words' => [
            self::definition(['keep' => false], [['key' => 'keep', 'type' => 'checkbox', 'label' => 'Keep All The Small Files']]),
            'keep: the checkbox label "Keep All The Small Files" has more than four words',
        ];
        yield 'a checkbox label without a verb' => [
            self::definition(['keep' => false], [['key' => 'keep', 'type' => 'checkbox', 'label' => 'Small Files']]),
            'keep: the checkbox label "Small Files" does not start with a verb',
        ];
        yield 'a checkbox label in sentence case' => [
            self::definition(['keep' => false], [['key' => 'keep', 'type' => 'checkbox', 'label' => 'Keep small files']]),
            'keep: the checkbox label "Keep small files" is not in title case, which reads Keep Small Files',
        ];
        yield 'a date whose default is no date' => [
            self::definition(['as_of' => 'today'], [['key' => 'as_of', 'type' => 'date', 'label' => 'Date']]),
            'as_of: is a date whose default is neither blank nor written YYYY-MM-DD',
        ];
        yield 'a date whose bound is no date' => [
            self::definition(['as_of' => ''], [['key' => 'as_of', 'type' => 'date', 'label' => 'Date', 'max' => '25 Oct 2026']]),
            'as_of: is a date whose max is not written YYYY-MM-DD',
        ];
    }

    #[DataProvider('brokenDefinitions')]
    public function testEachRuleNamesItsProblem(TaskDefinition $definition, string $problem): void
    {
        self::assertSame([$problem], (new TaskOptionSchemaCheck())->problems($definition));
    }

    /** A key from another task counts once it is passed, so the built-in test can hold every task to every key. */
    public function testALabelNamingAnotherTasksKeyIsAProblemOnlyWhenThatKeyIsPassed(): void
    {
        $definition = self::definition(['limit' => 1], [['key' => 'limit', 'type' => 'number', 'label' => 'Limit', 'description' => 'Like other_task_key.']]);

        self::assertSame([], (new TaskOptionSchemaCheck())->problems($definition));
        self::assertSame(
            ['limit: its description names the option key other_task_key'],
            (new TaskOptionSchemaCheck())->problems($definition, ['other_task_key']),
        );
    }

    /** A checkbox in the mode section is a mode switch rather than an action, so its label is free. */
    public function testAMasterSwitchMayNameTheFeatureItTurnsOn(): void
    {
        $schema = [
            ['key' => 'clean', 'type' => 'checkbox', 'label' => 'Subtitle Cleaning'],
            ['key' => 'ads', 'type' => 'checkbox', 'label' => 'Remove Ads', 'depends_on' => 'clean'],
            ['key' => 'notes', 'type' => 'checkbox', 'label' => 'Translator Notes'],
        ];

        self::assertSame(
            ['notes: the checkbox label "Translator Notes" does not start with a verb'],
            (new TaskOptionSchemaCheck())->problems(self::definition(['clean' => true, 'ads' => true, 'notes' => false], $schema)),
            'A checkbox no option depends on still starts with a verb.',
        );
    }

    public function testAModeCheckboxKeepsItsOwnLabel(): void
    {
        $definition = self::definition(['dry' => false], [['key' => 'dry', 'type' => 'checkbox', 'label' => 'a mode', 'section' => 'mode']]);

        self::assertSame([], (new TaskOptionSchemaCheck())->problems($definition));
    }
}
