<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPresetImport;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\TaskPresets\BuiltInPresetFixtureTask;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Tasks\BuiltInPresetContractTest;

/** Pins the task preset JSON string: its shape, the checks an import runs and the name it takes. */
final class TaskPresetTransferTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TASK = 'f1c7e0a1';

    private const string RULE_ID = '11111111-1111-4111-8111-111111111111';

    private SqliteConnection $db;

    private MainDatabase $library;

    private TaskPresetRepository $repository;

    private TaskPresetTransfer $transfer;

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('task-preset-transfer');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($directory);
        $previous = getenv('TABULARR_DB_PATH');
        try {
            putenv('TABULARR_DB_PATH');
            $this->library = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        } finally {
            putenv($previous === false ? 'TABULARR_DB_PATH' : 'TABULARR_DB_PATH=' . $previous);
        }
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->library,
            $logger,
            new RuntimeDatabase($logger, $directory),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();
        $this->db->exec('DELETE FROM task_presets');

        $real = new TaskRegistry();
        $fixture = BuiltInPresetContractTest::fixtureDefinition();
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturnCallback(static fn(string $key) => $key === self::TASK ? $fixture : $real->get($key));
        $registry->method('labelFor')->willReturnCallback(static fn(string $key): string => $key === self::TASK ? $fixture->getLabel() : $real->labelFor($key));
        $registry->method('keyFor')->willReturnCallback(static fn(string $class): string => $real->keyFor($class));

        $resultHandler = new ResultHandler($logger);
        $this->repository = new TaskPresetRepository($this->library, new SqliteRunnerFactory(), $logger, resultHandler: $resultHandler, taskRegistry: $registry);
        $this->transfer = new TaskPresetTransfer(
            $this->repository,
            $registry,
            new TaskPresetOptionsValidator(),
            new LaunchOptionSanitizer($logger),
            new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser()),
            new \App\Tasks\Execution\TaskOptionReferences($registry),
            new \App\Library\References\ReferenceDirectory($this->library, $logger, new SqliteRunnerFactory()),
            $resultHandler,
            $logger,
        );
    }

    /** A library, a connection, and a rename preset leave by name, and land on the one of that name or refuse the preset. */
    public function testAPresetNamesItsRowsAndLandsOnTheOneOfThatName(): void
    {
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'movies', 'Movies')");
        $created = $this->repository->createPreset('Scan', TaskKeys::scan('scan'), '', ['library_ids' => ['1'], 'run_all' => false]);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $json = $this->transfer->export($created->getValue());
        self::assertTrue($json->isSuccess(), $json->getMessage());
        self::assertStringContainsString('"options":{"run_all":false},"references":{"library_ids":[{"name":"Movies"}]}', $json->getValue());

        $this->db->exec('DELETE FROM libraries');
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'tv', 'TV'), (2, 'cinema', 'movies')");
        $read = $this->transfer->read($json->getValue());
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([[], ['2']], [$read->getValue()->problems, $read->getValue()->options['library_ids'] ?? null]);

        $this->db->exec('DELETE FROM libraries WHERE id = 2');
        $refused = $this->transfer->read($json->getValue());
        self::assertSame([true, 'The preset cannot be used here. Its Libraries to Cover option names the library “Movies”, which is not here.'], [$refused->isInvalidArgumentFailure(), $refused->getMessage()]);
    }

    public function testAPresetThatHoldsARowIdIsRefused(): void
    {
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'movies', 'Movies')");

        $refused = $this->transfer->read(self::json(['task_key' => TaskKeys::scan('scan'), 'options' => ['library_ids' => ['1']]]));

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('The preset cannot be used here. Its Libraries to Cover option names a library by a number that means something only on the installation that wrote the file.', $refused->getMessage());
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    /** @param array<string, mixed> $fields the JSON's fields over a valid fixture preset */
    private static function json(array $fields = []): string
    {
        return Json::encodeValue([
            'format'      => 'task-preset',
            'version'     => TaskPresetTransfer::VERSION,
            'task_key'    => self::TASK,
            'task'        => 'Fixture Built-In Task',
            'name'        => 'Wide Lines',
            'description' => 'Merges lines into wide rows.',
            'options'     => ['merge_lines' => true, 'line_length' => 60, 'shape' => 'wide'],
            ...$fields,
        ]) ?? '';
    }

    private function read(string $json): TaskPresetImport
    {
        $read = $this->transfer->read($json);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    private function presetCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM task_presets');
    }

    public function testExportCarriesTheFormatTheTaskAndEveryOption(): void
    {
        $id = $this->repository->createPreset('Wide Lines', self::TASK, 'Merges lines.', ['merge_lines' => true, 'languages' => ['en', 'ja']])->getValue();

        $exported = $this->transfer->export($id);

        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame(
            '{"format":"task-preset","version":5,"task_key":"f1c7e0a1","task":"Fixture Built-In Task","name":"Wide Lines","description":"Merges lines.","options_version":' . TaskOptionHistory::VERSION . ',"options":{"merge_lines":true,"languages":["en","ja"]}}',
            $exported->getValue(),
        );
    }

    /** A preset written before the option keys were renamed is read once by its old keys. */
    public function testAnOlderPresetIsReadUnderTheNewKeys(): void
    {
        $preset = $this->read(self::json([
            'version'  => 1,
            'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class),
            'options'  => ['force' => true, 'delay' => 3, 'include_exts' => ['mkv'], 'black_min_duration' => 0.2],
        ]));

        self::assertSame([], $preset->problems);
        self::assertSame(['allow_unconfirmed_cuts' => true, 'delay_seconds' => 3, 'include_extensions' => ['mkv'], 'black_min_seconds' => 0.2], $preset->options);
    }

    /** A preset that holds Search for Weaker Signs, which the split does by itself now, arrives without it and lists no problem. */
    public function testAPresetThatHoldsTheWeakerSignsOptionArrivesWithoutIt(): void
    {
        $preset = $this->read(self::json([
            'task_key'        => TaskKeys::of(SplitMultiEpisodeFile::class),
            'options_version' => TaskOptionHistory::VERSION,
            'options'         => ['search_for_weaker_signs' => true, 'allow_unconfirmed_cuts' => true],
        ]));

        self::assertSame([], $preset->problems);
        self::assertSame(['allow_unconfirmed_cuts' => true], $preset->options);
    }

    /** A preset from before Write to Log File decided for a run holds the old default, off, which is read as on. */
    public function testAPresetFromBeforeTheLogFileOptionDecidedKeepsItsLogFile(): void
    {
        $find = (new TaskRegistry())->keyFor(\App\Tasks\User\Find\FindMixedResolution::class);

        $older = $this->read(self::json(['version' => 3, 'task_key' => $find, 'options' => ['write_log_file' => false]]));
        $current = $this->read(self::json(['task_key' => $find, 'options' => ['write_log_file' => false]]));

        self::assertSame(['write_log_file' => true], $older->options);
        self::assertSame(['write_log_file' => false], $current->options);
    }

    /** A preset from before Finished Output holds the Auto-accept Output switch, which arrives as Finished Output, off as Always Wait. */
    public function testAPresetFromBeforeFinishedOutputArrivesWithIt(): void
    {
        $split = (new TaskRegistry())->keyFor(\App\Tasks\User\Manage\SplitMultiEpisodeFile::class);

        $older = $this->read(self::json(['version' => 4, 'task_key' => $split, 'options' => ['auto_accept' => false]]));
        $current = $this->read(self::json(['task_key' => $split, 'options' => ['finished_output' => 'wait-when-unsure']]));

        self::assertSame(['finished_output' => 'always-wait'], $older->options);
        self::assertSame(['finished_output' => 'wait-when-unsure'], $current->options);
    }

    /**
     * A preset written before seven tasks turned their extra work off by default ran with that
     * work on where it left the option out, so it arrives with the option on, as schema step V326
     * gave the stored presets. A current preset that leaves it out takes today's default.
     */
    public function testAnOlderPresetKeepsTheExtraWorkItLeftToTheOldDefault(): void
    {
        $check = TaskKeys::of(CheckSubtitleLanguages::class);
        $older = $this->read(self::json(['version' => 2, 'task_key' => $check, 'options' => ['preview_lines' => 3]]));
        $current = $this->read(self::json(['task_key' => $check, 'options' => ['preview_lines' => 3]]));
        $chosen = $this->read(self::json(['version' => 2, 'task_key' => $check, 'options' => ['backup_to_trash' => false]]));

        self::assertSame(['preview_lines' => 3, 'backup_to_trash' => true], $older->options);
        self::assertSame(['preview_lines' => 3], $current->options);
        self::assertSame(['backup_to_trash' => false], $chosen->options, 'A value the older preset holds stays.');
    }

    /** A current preset that names an old key is told so, and the key is left out. */
    public function testACurrentPresetWithAnOldKeyListsIt(): void
    {
        $preset = $this->read(self::json(['task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'options' => ['force' => true]]));

        self::assertSame([], $preset->options);
        self::assertSame(['"force" is not an option of Split Multi-Episode Files.'], $preset->problems);
    }

    public function testExportWritesEmptyOptionsAsAnObject(): void
    {
        $id = $this->repository->createPreset('Defaults', self::TASK)->getValue();

        self::assertStringEndsWith('"options":{}}', $this->transfer->export($id)->getValue());
    }

    public function testExportOfAnUnknownPresetIsNotFound(): void
    {
        self::assertSame(ResultSubtype::FileNotFoundFailure, $this->transfer->export(999)->getSubtype());
    }

    public function testAnExportImportsAsANewUserPresetUnderASuffixedName(): void
    {
        $this->db->exec("INSERT INTO task_presets (preset_name, task_key, description, options_json, builtin_key) VALUES ('Fixture Standard', 'f1c7e0a1', 'Repairs only.', '{\"merge_lines\":false,\"line_length\":42}', 'f1c7e0a1:standard')");
        $builtInId = (int) $this->db->lastInsertRowID();

        $imported = $this->transfer->import($this->transfer->export($builtInId)->getValue());

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $preset = $imported->getValue();
        self::assertSame('Fixture Standard (2)', $preset->finalName);
        self::assertTrue($preset->isRenamed());
        self::assertSame([], $preset->problems);
        $saved = $this->repository->getById($preset->presetId)->getValue();
        self::assertSame('Fixture Standard (2)', $saved->presetName);
        self::assertSame(self::TASK, $saved->taskKey);
        self::assertSame('Repairs only.', $saved->description);
        self::assertSame(['merge_lines' => false, 'line_length' => 42], $saved->options);
        self::assertFalse($saved->isBuiltIn());
    }

    /** The string carries no portable id, so importing it where it came from makes a copy with its own. */
    public function testAnImportIsACopyWithItsOwnPortableId(): void
    {
        self::assertTrue($this->repository->createPreset('Wide Lines', self::TASK, '', ['merge_lines' => true])->isSuccess());
        $source = $this->repository->listAll()->getValue()[0];
        $json = $this->transfer->export($source->id)->getValue();

        $imported = $this->transfer->import($json);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertStringNotContainsString('uid', $json);
        $copy = $this->repository->getById($imported->getValue()->presetId)->getValue();
        self::assertSame('Wide Lines (2)', $copy->presetName);
        self::assertNotNull($copy->uid);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $copy->uid);
        self::assertNotSame($source->uid, $copy->uid);
    }

    /**
     * A preset saved with no name is named after its task, so an import gives it the task's name
     * here and keeps it one Tabularr made, while a name taken here and given a free suffix is
     * the person's to keep.
     */
    public function testANameTabularrMadeTakesTheTaskNameHere(): void
    {
        $first = $this->transfer->import(self::json(['name' => 'Preset - A Former Name - 20261201-080000']));
        $made = $this->transfer->import(self::json(['name' => 'Preset - Fixture Built-In Task - 20261201-080000']));
        $taken = $this->transfer->import(self::json(['name' => 'Preset - Fixture Built-In Task - 20261201-080000']));

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($made->isSuccess(), $made->getMessage());
        self::assertTrue($taken->isSuccess(), $taken->getMessage());
        self::assertSame('Preset - A Former Name - 20261201-080000', $first->getValue()->finalName, 'A label the task never had is a name a person gave.');
        self::assertNull($this->repository->getById($first->getValue()->presetId)->getValue()->generatedName);
        $saved = $this->repository->getById($made->getValue()->presetId)->getValue();
        self::assertSame('Preset - Fixture Built-In Task - 20261201-080000', $saved->presetName);
        self::assertSame(' - 20261201-080000', $saved->generatedName?->suffix);
        self::assertFalse($made->getValue()->isRenamed());
        self::assertSame('Preset - Fixture Built-In Task - 20261201-080000 (2)', $taken->getValue()->finalName);
        self::assertTrue($taken->getValue()->isRenamed());
        self::assertNull($this->repository->getById($taken->getValue()->presetId)->getValue()->generatedName);
    }

    public function testAFreeNameIsKept(): void
    {
        $preset = $this->read(self::json());

        self::assertSame('Wide Lines', $preset->finalName);
        self::assertFalse($preset->isRenamed());
        self::assertSame('Fixture Built-In Task', $preset->taskLabel);
        self::assertSame('Merges lines into wide rows.', $preset->description);
        self::assertSame(['merge_lines' => true, 'line_length' => 60, 'shape' => 'wide'], $preset->options);
    }

    public function testATakenNameCountsUpIgnoringCase(): void
    {
        self::assertTrue($this->repository->createPreset('wide lines', self::TASK)->isSuccess());
        self::assertTrue($this->repository->createPreset('Wide Lines (2)', self::TASK)->isSuccess());

        self::assertSame('Wide Lines (3)', $this->read(self::json())->finalName);
    }

    public function testReadingWritesNothing(): void
    {
        $this->read(self::json());

        self::assertSame(0, $this->presetCount());
    }

    public function testUnknownKeysAndWrongTypesAreListedAndDropped(): void
    {
        $preset = $this->read(self::json([
            'description' => 7,
            'options'     => ['merge_lines' => 'yes', 'line_length' => 500, 'shape' => 'round', 'tint' => 'red', 'languages' => ['en'], 'dry_run' => true],
        ]));

        self::assertSame(['languages' => ['en'], 'dry_run' => true], $preset->options);
        self::assertSame('', $preset->description);
        self::assertSame([
            'The description is not text, so it is left out.',
            'Merge Lines (merge_lines) takes on or off.',
            'Line Length (line_length) takes a number of at most 80.',
            'Shape (shape) takes one of: wide, tall.',
            '"tint" is not an option of Fixture Built-In Task.',
        ], $preset->problems);
    }

    public function testAnImportSavesOnlyTheOptionsThatFit(): void
    {
        $imported = $this->transfer->import(self::json(['options' => ['line_length' => 30, 'tint' => 'red']]));

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['line_length' => 30], $this->repository->getById($imported->getValue()->presetId)->getValue()->options);
        self::assertSame(1, $this->presetCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedJson(): iterable
    {
        yield 'not JSON' => ['{"format":', 'The text is not a task preset JSON string.'];
        yield 'a JSON list' => ['[1, 2]', 'The text is not a task preset JSON string.'];
        yield 'another format' => [self::json(['format' => 'column-preset']), 'The JSON is not a task preset, because its format is not "task-preset".'];
        yield 'a newer version' => [self::json(['version' => TaskPresetTransfer::VERSION + 1]), 'A newer version of Tabularr wrote this preset, in format version ' . (TaskPresetTransfer::VERSION + 1) . '.'];
        yield 'no version' => [self::json(['version' => '1']), 'The preset JSON has no format version Tabularr reads.'];
        yield 'an unknown task' => [self::json(['task_key' => 'deadbeef', 'task' => 'Gone Task']), 'Tabularr has no task "Gone Task" with the key "deadbeef".'];
        yield 'no name' => [self::json(['name' => '  ']), 'The preset JSON has no name.'];
        yield 'options as a list' => [self::json(['options' => [true]]), 'The preset options are not a JSON object.'];
    }

    #[DataProvider('refusedJson')]
    public function testRefusedJsonSavesNothing(string $json, string $message): void
    {
        $imported = $this->transfer->import($json);

        self::assertTrue($imported->isInvalidArgumentFailure());
        self::assertSame($message, $imported->getMessage());
        self::assertSame(0, $this->presetCount());
    }

    public function testAnEditTracksRecipeKeepsItsRulesUnderNewIds(): void
    {
        $recipe = ['version' => 2, 'custom_rules' => [[
            'id'      => self::RULE_ID,
            'enabled' => true,
            'match'   => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [['kind' => 'condition', 'field' => 'format', 'operator' => 'equals', 'value' => 'E-AC-3']]],
            'edits'   => ['disposition' => 'remove'],
        ]]];
        $json = self::json(['task_key' => (new TaskRegistry())->keyFor(EditTracks::class), 'options' => ['track_recipe' => $recipe, 'skip_processed' => true]]);

        $preset = $this->read($json);

        self::assertSame([], $preset->problems);
        self::assertTrue($preset->options['skip_processed']);
        $recipe = $preset->options['track_recipe'] ?? null;
        self::assertIsArray($recipe);
        $rules = $recipe['custom_rules'] ?? null;
        self::assertIsArray($rules);
        self::assertCount(1, $rules);
        $rule = $rules[0] ?? null;
        self::assertIsArray($rule);
        self::assertNotSame(self::RULE_ID, $rule['id'] ?? null);
        $edits = $rule['edits'] ?? null;
        self::assertIsArray($edits);
        self::assertSame('remove', $edits['disposition'] ?? null);
    }

    public function testAnEditTracksRecipeTheParserRefusesRefusesTheImport(): void
    {
        $json = self::json(['task_key' => (new TaskRegistry())->keyFor(EditTracks::class), 'options' => ['track_recipe' => ['version' => 99]]]);

        $imported = $this->transfer->import($json);

        self::assertTrue($imported->isInvalidArgumentFailure());
        self::assertStringStartsWith(NameMark::fromStars('The track recipe does not fit *Edit Tracks*: '), $imported->getMessage());
        self::assertSame(0, $this->presetCount());
    }

    public function testTheFixtureStillDeclaresTheOptionsTheseCasesUse(): void
    {
        self::assertSame(['merge_lines', 'line_length', 'shape', 'languages'], array_column(BuiltInPresetContractTest::fixtureDefinition()->getOptionsSchema(), 'key'));
        self::assertSame('Fixture Standard', BuiltInPresetFixtureTask::BUILT_IN_PRESETS[0]['name']);
    }
}
