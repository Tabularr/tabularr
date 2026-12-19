<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SettingsBundle;

use App\Backup\SettingsBundle\DefaultLibrarySetting;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskRepository;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Rename\RenameFromTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Everything a settings file names by a library, a connection, or a preset lands on that same
 * thing on an installation whose row ids collide, and on nothing where it is missing.
 */
final class SettingsBundleNamedRowsTest extends ControllerDatabaseTest
{
    private const string PASSWORD = 'correct horse battery';

    /** Sealed files need a sealed group, and an empty one carries nothing. */
    private const array GROUPS = [
        SettingsBundleService::GROUP_SETTINGS,
        SettingsBundleService::GROUP_TASK_PRESETS,
        SettingsBundleService::GROUP_SCHEDULES,
        SettingsBundleService::GROUP_TRIGGERS,
        SettingsBundleService::GROUP_UI_PRESETS,
        SettingsBundleService::GROUP_TAGS,
    ];

    private bool $scriptTasksOn = true;

    protected function definitionOverrides(): array
    {
        $masterSwitch = self::createStub(ScriptTaskMasterSwitch::class);
        $masterSwitch->method('isOn')->willReturnCallback(fn(): bool => $this->scriptTasksOn);

        return [ScriptTaskMasterSwitch::class => $masterSwitch];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('libraries', ['id' => 2, 'name' => 'x', 'config_key' => 'x']);
        $this->insert('libraries', ['id' => 3, 'name' => 'y', 'config_key' => 'y']);
        $this->insert('connections', ['id' => 1, 'config_key' => 'x', 'name' => 'x', 'type' => 'sonarr']);
        $this->insert('connections', ['id' => 2, 'config_key' => 'y', 'name' => 'y', 'type' => 'radarr']);
        $this->libraries(['Movies', 'TV', 'Anime']);
        $this->connections(['Sonarr', 'Radarr']);
        $this->clear();
    }

    /** @return iterable<string, array{bool}> */
    public static function files(): iterable
    {
        yield 'a plain file' => [false];
        yield 'a sealed file' => [true];
    }

    #[DataProvider('files')]
    public function testEachKindLandsOnTheSameThingWhoseIdHereIsAnother(bool $sealed): void
    {
        $this->seed();
        $file = $this->export($sealed);

        $this->clear();
        $this->libraries(['Anime', 'Movies', 'TV']);
        $this->connections(['Radarr', 'Sonarr']);
        $this->renamePreset('Other', 1);
        $summary = $this->import($file, $sealed);

        self::assertSame([], $summary['skipped']);
        self::assertSame([
            'Rename' => ['preset_id' => (string) $this->renamePresetId('By season'), 'template' => ''],
            'Scan TV' => ['library_ids' => ['3'], 'run_all' => false],
            'Stats' => ['library_id' => 2],
            'Tags' => ['connection_ids' => ['2']],
        ], $this->optionsByPreset());
        self::assertSame(['library_ids' => ['2', '3'], 'run_all' => false], self::sorted($this->schedule('Own options')->options));
        self::assertSame('Scan TV', $this->presetName($this->schedule('By preset')->presetIds[0] ?? 0));
        self::assertSame($sealed, $this->schedule('Own options')->enabled, 'A plain file starts no work by itself.');
        self::assertSame(['2', '1'], $this->filterValues('Two libraries'));
        self::assertSame(['3'], $this->styleValues('TV icon'));
        self::assertSame(['3'], $this->tagRuleValues('From TV'));
        self::assertSame('2,3', $this->defaultLibrary());
        self::assertSame(1, $this->triggerCount());
    }

    /** What is not here is left out and named, and nothing takes its place. */
    #[DataProvider('files')]
    public function testWhatIsNotHereIsLeftOutAndNamed(bool $sealed): void
    {
        $this->seed();
        $file = $this->export($sealed);

        $this->clear();
        $this->libraries(['Anime', 'Kids', 'Cartoons']);
        $this->connections(['Lidarr', 'Whisparr']);
        $this->setting('ui.default_library', '1');
        $summary = $this->import($file, $sealed, [SettingsBundleService::GROUP_SETTINGS, SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES, SettingsBundleService::GROUP_TRIGGERS, SettingsBundleService::GROUP_TAGS]);

        self::assertSame([], $this->optionsByPreset());
        self::assertSame([], $this->schedules());
        self::assertSame(0, $this->triggerCount());
        self::assertSame('1', $this->defaultLibrary());
        self::assertSame([], $this->tagRuleValues('From TV'));
        self::assertStringContainsString('The rule "From TV" was left out. Rule 1 names the library “TV”, which is not here.', Cast::toString($summary['tags']));
        foreach ([
            NameMark::fromStars('*Default Library* keeps this installation\'s value. The file names the library “Movies”, which is not here, and the library “TV”, which is not here.'),
            'Task preset "Scan TV" was left out. Its Libraries to Cover option names the library “TV”, which is not here.',
            'Task preset "Stats" was left out. Its Library to Measure option names the library “Movies”, which is not here.',
            'Task preset "Tags" was left out. Its Connections to Sync option names the connection “Sonarr”, which is not here.',
            'Task preset "Rename" was left out. Its Template Preset option names the rename preset “By season”, which is not here.',
            'Schedule "By preset" was skipped. Its preset "Scan TV" of Library Scan was left out.',
            'Schedule "Own options" was skipped. Its Libraries to Cover option names the library “Movies”, which is not here, and the library “TV”, which is not here.',
            'Trigger "Scan TV now" was skipped. Its preset "Scan TV" of Library Scan was left out.',
        ] as $line) {
            self::assertContains($line, $summary['skipped'], implode("\n", $summary['skipped']));
        }
        $outcome = SettingsBundleService::outcomeOf($summary, []);
        self::assertCount(count($summary['skipped']), $outcome->notes, 'Import Complete lists each one.');

        $presets = $this->import($file, $sealed, [SettingsBundleService::GROUP_UI_PRESETS]);
        self::assertContains('Filter preset “Two libraries” was left out. Rule 1 names the library “Movies”, which is not here.', $presets['skipped']);
        self::assertContains('Style preset “TV icon” was left out. No style of this preset can be used. Style 1 names the library “TV”, which is not here.', $presets['skipped']);
        self::assertSame([], $this->filterValues('Two libraries'));
    }

    /** A list keeps the members that are here, and says which it came without. */
    public function testAListKeepsTheMembersThatAreHere(): void
    {
        $this->seed();
        $file = $this->export(false);

        $this->clear();
        $this->libraries(['Anime', 'Kids', 'TV']);
        $summary = $this->import($file, false);

        self::assertSame(['library_ids' => ['3'], 'run_all' => false], self::sorted($this->schedule('Own options')->options));
        self::assertSame('3', $this->defaultLibrary());
        self::assertContains('Schedule "Own options" was changed. Its Libraries to Cover option came without the library “Movies”, which is not here.', $summary['skipped']);
        self::assertContains(NameMark::fromStars('*Default Library* came without the library “Movies”, which is not here.'), $summary['skipped']);
    }

    /** A script declares its options as a built-in task does, and its declaration is stored as JSON. */
    #[DataProvider('files')]
    public function testAScriptTasksOptionsLandOnTheSameThings(bool $sealed): void
    {
        $script = $this->scriptTask();
        $options = ['connection_ids' => ['1', '2'], 'level' => 2, 'shelf' => 1, 'shelves' => ['2', '1']];
        $this->preset('Shelves', $script, $options);
        $this->ok($this->service(ScheduleRepository::class)->insertUserSchedule('Shelves nightly', $script, [], $options, [], new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, null), true, '2026-01-01 00:00:00'));
        $file = $this->export($sealed);

        $this->clear();
        $this->libraries(['Anime', 'Movies', 'TV']);
        $this->connections(['Radarr', 'Sonarr']);
        $summary = $this->import($file, $sealed);

        $here = ['connection_ids' => ['2', '1'], 'level' => 2, 'shelf' => 2, 'shelves' => ['3', '2']];
        self::assertSame([], $summary['skipped']);
        self::assertSame(['Shelves' => $here], $this->optionsByPreset());
        self::assertSame($here, self::sorted($this->schedule('Shelves nightly')->options));

        $this->clear();
        $this->libraries(['Anime', 'Kids', 'TV']);
        $summary = $this->import($file, $sealed);

        self::assertSame([[], []], [$this->optionsByPreset(), $this->schedules()]);
        self::assertContains('Task preset "Shelves" was left out. Its Shelf option names the library “Movies”, which is not here.', $summary['skipped']);
        self::assertContains('Schedule "Shelves nightly" was skipped. Its Shelf option names the library “Movies”, which is not here.', $summary['skipped']);
    }

    /** A script that is off here declares nothing, so its presets are left out rather than read as numbers. */
    public function testAScriptTasksOptionsAreLeftOutWhereTheScriptIsOff(): void
    {
        $script = $this->scriptTask();
        $this->preset('Shelves', $script, ['shelf' => 1]);
        $file = $this->export(true);

        $this->clear();
        $this->scriptTasksOn = false;
        $this->ok($this->service(CacheVersionRepository::class)->bump(CacheNamespace::SCRIPT_TASKS));
        $summary = $this->import($file, true);

        self::assertSame([], $this->optionsByPreset());
        self::assertContains('Task preset "Shelves" was left out. It names something by an option of a task that is not here.', $summary['skipped']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function listsOfPresetsNobodyCanRead(): iterable
    {
        yield 'names alone' => [['Scan TV']];
        yield 'a name' => ['Scan TV'];
        yield 'a number' => [7];
        yield 'an empty entry' => [[[]]];
        yield 'a blank name' => [[['name' => ' ', 'uid' => '']]];
        yield 'one that can be read and one that cannot' => [[['name' => 'Scan TV'], 'Scan TV']];
        yield 'one that can be read and a blank one' => [[['name' => 'Scan TV'], ['name' => ' ']]];
    }

    /** A schedule or trigger without one of its presets runs on the task's defaults, which is every library. */
    #[DataProvider('listsOfPresetsNobodyCanRead')]
    public function testAListOfPresetsThatCannotBeReadLeavesItsRowOut(mixed $presets): void
    {
        $this->seed();
        $file = $this->export(false);
        foreach (['schedules', 'triggers'] as $group) {
            $file[$group] = array_map(static fn(mixed $row): array => ['presets' => $presets] + Cast::toStringKeyedArray($row), Cast::toList($file[$group] ?? []));
        }
        $this->clear();

        $summary = $this->import($file, false);

        self::assertSame([[], 0], [$this->schedules(), $this->triggerCount()]);
        self::assertContains('Schedule "By preset" was skipped. Its list of presets cannot be read.', $summary['skipped']);
        self::assertContains('Trigger "Scan TV now" was skipped. Its list of presets cannot be read.', $summary['skipped']);
        self::assertCount(count($summary['skipped']), SettingsBundleService::outcomeOf($summary, [])->notes, 'Import Complete lists each one.');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function partsNobodyCanRead(): iterable
    {
        yield 'options that are text' => [['options' => 'library_ids=1'], 'Its options cannot be read.'];
        yield 'options that are a list' => [['options' => ['library_ids']], 'Its options cannot be read.'];
        yield 'what the options name' => [['references' => 'TV'], 'What its options name cannot be read.'];
        yield 'paths that are text' => [['target_paths' => '/media/tv'], 'Its paths cannot be read.'];
        yield 'blank paths alone' => [['target_paths' => ['  ']], 'Its paths cannot be read.'];
        yield 'a path that is no text' => [['target_paths' => ['/media/tv', ['path' => '/media/kids']]], 'Its paths cannot be read.'];
    }

    /** @param array<string, mixed> $part */
    #[DataProvider('partsNobodyCanRead')]
    public function testAPartThatCannotBeReadLeavesItsRowOut(array $part, string $why): void
    {
        $scan = TaskKeys::scan('scan');
        $summary = $this->import(['version' => SettingsBundleService::BUNDLE_VERSION,
            'task_presets' => [$part + ['preset_name' => 'Scan', 'task_key' => $scan, 'options' => []]],
            'schedules'    => [$part + ['schedule_name' => 'Scan', 'kind' => 'user', 'task_key' => $scan, 'options' => [], 'presets' => []]],
        ], false);

        self::assertSame([], $this->schedules());
        self::assertContains('Schedule "Scan" was skipped. ' . $why, $summary['skipped']);
        if (!isset($part['target_paths'])) {
            self::assertSame([], $this->optionsByPreset());
            self::assertContains('Task preset "Scan" was left out. ' . $why, $summary['skipped']);
        }
    }

    /** A rename preset of the same name that was here before renames another way. */
    public function testATaskPresetDoesNotTakeTheRenamePresetThatWasHere(): void
    {
        $this->renamePreset('By season', 5);
        $this->preset('Rename', TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '5', 'template' => '']);
        $file = $this->export(false);
        $file['ui_presets'] = array_map(static fn(mixed $row): mixed => ['config' => ['version' => 1, 'mode' => 'nothing']] + Cast::toStringKeyedArray($row), Cast::toList($file['ui_presets']));
        $this->db->exec('DELETE FROM task_presets');

        $summary = $this->import($file, false);

        self::assertSame([], $this->optionsByPreset());
        self::assertContains('Task preset "Rename" was left out. Its Template Preset option names the rename preset “By season”, which was left out.', $summary['skipped']);
    }

    /** An import that reports a preset gave this installation nothing to run, so no other preset takes its place. */
    public function testAScheduleOfAPresetThatIsBuiltInHereIsLeftOut(): void
    {
        $this->seed();
        $file = $this->export(true);
        $this->clear();
        $this->ok($this->service(TaskPresetRepository::class)->createPreset('Scan TV', TaskKeys::scan('scan'), '', ['run_all' => true]));
        $this->db->exec("UPDATE task_presets SET builtin_key = 'scan-tv', uid = NULL");

        $summary = $this->import($file, true, [SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES, SettingsBundleService::GROUP_TRIGGERS]);

        self::assertContains('Schedule "By preset" was skipped. Its preset "Scan TV" of Library Scan was left out.', $summary['skipped']);
        self::assertSame(['Own options'], array_map(static fn(Schedule $schedule): string => $schedule->scheduleName, $this->schedules()));
        self::assertSame(0, $this->triggerCount());
    }

    /** A preset of the same id that was here before holds other options, so a schedule does not fall onto it. */
    public function testAScheduleOfALeftOutPresetDoesNotTakeTheOneThatWasHere(): void
    {
        $this->seed();
        $file = $this->export(true);
        $uid = array_column(array_map(static fn(TaskPreset $preset): array => ['name' => $preset->presetName, 'uid' => $preset->uid], $this->presets()), 'uid', 'name')['Scan TV'];

        $this->clear();
        $this->libraries(['Anime', 'Kids', 'Cartoons']);
        $this->ok($this->service(TaskPresetRepository::class)->createPreset('Scan TV', TaskKeys::scan('scan'), '', ['library_ids' => ['2'], 'run_all' => false]));
        $this->db->exec("UPDATE task_presets SET uid = '" . $uid . "'");
        $this->import($file, true, [SettingsBundleService::GROUP_TASK_PRESETS, SettingsBundleService::GROUP_SCHEDULES, SettingsBundleService::GROUP_TRIGGERS]);

        self::assertSame(['library_ids' => ['2'], 'run_all' => false], $this->optionsByPreset()['Scan TV'] ?? null);
        self::assertSame([[], 0], [$this->schedules(), $this->triggerCount()]);
    }

    /** Two rename presets of one name name neither, and an export says so rather than choosing. */
    public function testTwoOfOneNameNameNeither(): void
    {
        $this->renamePreset('Twice', 6);
        $this->renamePreset('Twice', 7);
        $this->preset('Rename', TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '7', 'template' => '']);
        $file = $this->export(false);
        $this->db->exec('DELETE FROM ui_presets WHERE id = 6');
        $this->db->exec('DELETE FROM task_presets');

        $summary = $this->import($file, false, [SettingsBundleService::GROUP_TASK_PRESETS]);

        self::assertSame([], $this->optionsByPreset());
        self::assertContains('Task preset "Rename" was left out. Its Template Preset option names the rename preset “Twice”, and two had that name where the file was written.', $summary['skipped']);
    }

    /** The row ids of a file an earlier version wrote name whatever has them here, so none is used. */
    public function testAnOlderFilesRowIdsAreNeverUsed(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->setting('ui.default_library', '3');
        $summary = $this->import(['version' => 15,
            'settings'     => [['key' => 'ui.default_library', 'value' => '1']],
            'task_presets' => [['preset_name' => 'Scan', 'task_key' => $scan, 'options' => ['library_ids' => ['1']]]],
            'schedules'    => [['schedule_name' => 'Scan', 'kind' => 'user', 'task_key' => $scan, 'options' => ['library_ids' => ['1']], 'presets' => []]],
            'ui_presets'   => [['type' => 'filter', 'name' => 'One', 'version' => 1, 'config' => ['rules' => [self::rule(['1'])], 'additional_files' => 'matching']]],
            'tags'         => ['version' => 6, 'tags' => [], 'tag_definitions' => [self::tagRule('Old', ['1'])]],
        ], false);

        $byNumber = 'names a library by a number that means something only on the installation that wrote the file.';
        self::assertSame('3', $this->defaultLibrary());
        self::assertSame([[], [], [], []], [$this->optionsByPreset(), $this->schedules(), $this->filterValues('One'), $this->tagRuleValues('Old')]);
        self::assertContains(NameMark::fromStars("*Default Library* keeps this installation's value, because the file does not name the libraries."), $summary['skipped']);
        self::assertContains('Task preset "Scan" was left out. Its Libraries to Cover option ' . $byNumber, $summary['skipped']);
        self::assertContains('Schedule "Scan" was skipped. Its Libraries to Cover option ' . $byNumber, $summary['skipped']);
        self::assertContains('Filter preset “One” was left out. Rule 1 ' . $byNumber, $summary['skipped']);
        self::assertStringContainsString('The rule "Old" was left out. Rule 1 ' . $byNumber, Cast::toString($summary['tags']));
    }

    /** An installation's own file changes nothing here, so a plain one leaves its schedules on. */
    public function testAnInstallationsOwnFileChangesNothing(): void
    {
        $this->seed();
        $this->db->exec("UPDATE schedules SET options_json = '{\"library_ids\":[1,2],\"run_all\":false}' WHERE schedule_name = 'Own options'");
        $summary = $this->import($this->export(false), false);

        self::assertSame([], $summary['switched_off']);
        self::assertTrue($this->schedule('Own options')->enabled);
    }

    /** A setting that holds row ids travels by what they name, or not at all. */
    public function testEverySettingThatHoldsRowIdsIsCovered(): void
    {
        $holding = array_filter(
            array_keys(SettingsRegistry::definitions()),
            static fn(string $key): bool => SettingsRegistry::typeFor($key) !== 'bool' && preg_match('/(?:_ids?|default_library|preset(?:_ids?|s)?)$/', $key) === 1,
        );
        $uncovered = array_filter($holding, static fn(string $key): bool => !PresetSelectionSettings::isTranslated($key)
            && !SettingsBundleService::isNonPortableSettingKey($key)
            && $key !== DefaultLibrarySetting::key());

        self::assertContains('ui.default_library', $holding);
        self::assertSame([], array_values($uncovered));
    }

    /** A script task that is switched on, as a check of its file records it, and its key. */
    private function scriptTask(): string
    {
        $task = new Task(
            key: '5d117bce',
            label: 'Tidy Shelves',
            writesFiles: false,
            category: 'find',
            defaults: ['shelves' => [], 'shelf' => 0, 'connection_ids' => [], 'level' => 1],
            optionsSchema: [
                ['key' => 'shelves', 'type' => 'tag-input', 'label' => 'Shelves', RowReference::KEY => RowReference::Library],
                ['key' => 'shelf', 'type' => 'number', 'label' => 'Shelf', RowReference::KEY => RowReference::Library],
                ['key' => 'connection_ids', 'type' => 'tag-input', 'label' => 'Connections', 'suggest' => ValueCatalog::Connection],
                ['key' => 'level', 'type' => 'number', 'label' => 'Level'],
            ],
            mutatesFiles: false,
        );
        $scripts = $this->service(ScriptTaskRepository::class);
        $this->ok($scripts->recordProbe(new ScriptTaskProbeAnswer('TidyShelves.php', 'aa', new ScriptTaskDeclaration('Tabularr\ScriptTasks\TidyShelves', $task), null)));
        $this->ok($scripts->switchOn('TidyShelves.php', 'aa'));

        return '5d117bce';
    }

    private function seed(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->renamePreset('By season', 5);
        $this->preset('Scan TV', $scan, ['library_ids' => ['2'], 'run_all' => false]);
        $this->preset('Stats', TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), ['library_id' => 1]);
        $this->preset('Tags', TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => ['1']]);
        $this->preset('Rename', TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '5', 'template' => '']);
        $scanTv = array_values(array_filter($this->presets(), static fn(TaskPreset $preset): bool => $preset->presetName === 'Scan TV'))[0]->id;
        $schedules = $this->service(ScheduleRepository::class);
        $cadence = new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, null);
        $this->ok($schedules->insertUserSchedule('By preset', $scan, [$scanTv], [], [], $cadence, true, '2026-01-01 00:00:00'));
        $this->ok($schedules->insertUserSchedule('Own options', $scan, [], ['library_ids' => ['1', '2'], 'run_all' => false], [], $cadence, true, '2026-01-01 00:00:00'));
        $this->ok($this->service(TriggerRepository::class)->create('Scan TV now', 'script', $scan, [$scanTv], null, false));
        $repository = $this->service(UiPresetRepository::class);
        $this->ok($repository->saveFilterPreset('Two libraries', [self::rule(['1', '3'])]));
        $this->ok($repository->saveStylePreset('TV icon', ['version' => UiPreset::STYLE_VERSION, 'styles' => [[
            'id' => 's', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'library_id']], 'operator' => 'eq', 'values' => ['2'], 'when' => [],
            'decoration' => ['borderColor' => 'style-red'],
        ]]]));
        $tagRule = self::tagRule('From TV', ['2']);
        $this->insert('tag_definitions', ['kind' => 'rule', 'name' => $tagRule['name'], 'name_normalized' => $tagRule['name_normalized'], 'enabled' => 1, 'config_json' => $tagRule['config_json'], 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->setting('ui.default_library', '1,2');
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(array $values): array
    {
        return ['id' => 'r', 'source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => $values, 'enabled' => true, 'connector' => 'and'];
    }

    /**
     * @param list<string> $values
     * @return array{id: int, kind: string, name: string, name_normalized: string, enabled: int, config_json: string}
     */
    private static function tagRule(string $name, array $values): array
    {
        return ['id' => 9, 'kind' => 'rule', 'name' => $name, 'name_normalized' => strtolower($name), 'enabled' => 1, 'config_json' => (string) json_encode([
            'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [self::rule($values)],
        ])];
    }

    /** @param list<string> $names the name of each library, in id order */
    private function libraries(array $names): void
    {
        $this->db->exec("UPDATE libraries SET name = 'moving ' || id, config_key = 'moving-' || id");
        foreach ($names as $position => $name) {
            $this->db->exec("UPDATE libraries SET name = '" . $name . "', config_key = '" . strtolower($name) . "' WHERE id = " . ($position + 1));
        }
    }

    /** @param list<string> $names the name of each connection, in id order */
    private function connections(array $names): void
    {
        $this->db->exec("UPDATE connections SET config_key = 'moving-' || id");
        foreach ($names as $position => $name) {
            $this->db->exec("UPDATE connections SET name = '" . $name . "', config_key = '" . strtolower($name) . "', type = '" . strtolower($name) . "' WHERE id = " . ($position + 1));
        }
    }

    private function clear(): void
    {
        foreach (['app_settings', 'schedule_task_presets', 'schedules', 'trigger_task_presets', 'triggers', 'task_presets', 'ui_presets', 'tag_definition_tags', 'tag_definitions'] as $table) {
            self::assertTrue($this->db->exec('DELETE FROM ' . $table));
        }
    }

    private function renamePreset(string $name, int $id): void
    {
        $this->insert('ui_presets', ['id' => $id, 'kind' => 'rename', 'name' => $name, 'config_json' => '{"version":1,"mode":"template","rules":[],"template":"{Series Title}"}']);
    }

    private function renamePresetId(string $name): int
    {
        return Cast::toInt($this->db->querySingle("SELECT id FROM ui_presets WHERE kind = 'rename' AND name = '" . $name . "'"));
    }

    /** @param array<string, mixed> $options */
    private function preset(string $name, string $task, array $options): void
    {
        $this->ok($this->service(TaskPresetRepository::class)->createPreset($name, $task, '', $options));
    }

    private function setting(string $key, string $value): void
    {
        $this->ok($this->service(AppSettingsRepository::class)->upsertRaw($key, $value));
    }

    private function defaultLibrary(): string
    {
        return Cast::toString($this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'ui.default_library'"));
    }

    /** @return list<TaskPreset> */
    private function presets(): array
    {
        $presets = $this->service(TaskPresetRepository::class)->listAll();
        self::assertTrue($presets->isSuccess(), $presets->getMessage());

        return array_values(array_filter($presets->getValue(), static fn(TaskPreset $preset): bool => !$preset->isBuiltIn()));
    }

    /** @return array<string, array<string, mixed>> */
    private function optionsByPreset(): array
    {
        $options = [];
        foreach ($this->presets() as $preset) {
            $options[$preset->presetName] = self::sorted($preset->options);
        }
        ksort($options);

        return $options;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function sorted(array $options): array
    {
        ksort($options);

        return $options;
    }

    private function presetName(int $id): string
    {
        return Cast::toString($this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = ' . $id));
    }

    /** @return list<Schedule> */
    private function schedules(): array
    {
        $schedules = $this->service(ScheduleRepository::class)->listAll();
        self::assertTrue($schedules->isSuccess(), $schedules->getMessage());

        return array_values($schedules->getValue());
    }

    private function schedule(string $name): Schedule
    {
        $found = array_values(array_filter($this->schedules(), static fn(Schedule $schedule): bool => $schedule->scheduleName === $name));
        self::assertCount(1, $found);

        return $found[0];
    }

    private function triggerCount(): int
    {
        return Cast::toInt($this->db->querySingle('SELECT COUNT(*) FROM triggers'));
    }

    /** @return list<string> */
    private function filterValues(string $name): array
    {
        return $this->values("SELECT json_extract(config_json, '$.rules[0].values') FROM ui_presets WHERE kind = 'filter' AND name = '" . $name . "'");
    }

    /** @return list<string> */
    private function styleValues(string $name): array
    {
        return $this->values("SELECT json_extract(config_json, '$.styles[0].values') FROM ui_presets WHERE kind = 'style' AND name = '" . $name . "'");
    }

    /** @return list<string> */
    private function tagRuleValues(string $name): array
    {
        return $this->values("SELECT json_extract(config_json, '$.conditions[0].values') FROM tag_definitions WHERE name = '" . $name . "'");
    }

    /** @return list<string> */
    private function values(string $sql): array
    {
        $json = $this->db->querySingle($sql);

        return Cast::toStringList(is_string($json) ? json_decode($json, true) : []);
    }

    /** @return array<string, mixed> */
    private function export(bool $sealed): array
    {
        $service = $this->service(SettingsBundleService::class);
        $exported = $sealed
            ? $service->exportSealedBundle(self::GROUPS, [SettingsBundleService::GROUP_SECRETS], self::PASSWORD)
            : $service->exportBundle(self::GROUPS);
        self::assertTrue($exported->isSuccess(), $exported->getMessage());

        return Cast::toStringKeyedArray(json_decode((string) json_encode($exported->getValue()), true));
    }

    /**
     * @param array<string, mixed> $file
     * @param list<string> $groups
     * @return array{skipped: list<string>, switched_off: list<mixed>, tags: string}&array<string, mixed>
     */
    private function import(array $file, bool $sealed, array $groups = self::GROUPS): array
    {
        $imported = $this->service(SettingsBundleService::class)->importBundle($file, $groups, $sealed ? self::PASSWORD : '');
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $summary = $imported->getValue();
        // A narrowed import says what it left out, which is not what these tests ask.
        $summary['skipped'] = array_values(array_filter($summary['skipped'], static fn(string $line): bool => !str_starts_with($line, 'Left out at your request')));

        return $summary;
    }

    /** @param Result<mixed> $result */
    private function ok(Result $result): void
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }
}
