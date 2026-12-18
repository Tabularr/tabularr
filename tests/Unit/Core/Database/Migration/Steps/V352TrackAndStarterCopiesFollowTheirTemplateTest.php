<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V352TrackAndStarterCopiesFollowTheirTemplate;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaTable\Presets\TemplateRecord;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V352 gives every Edit Tracks preset and every Auto Tagging rule that is an unchanged copy of a form its
 * track template or starter rule had a record of the template, so it follows the template, and leaves
 * every preset and rule a person made or changed as it is.
 *
 * A copy at the present form is saved by Templates' own import, in English and in German, and one at an
 * earlier form as the import of the version that shipped it saved it, from the forms the step keeps.
 */
final class V352TrackAndStarterCopiesFollowTheirTemplateTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../../../../..';

    private SqliteConnection $db;
    private TaskPresetRepository $presets;
    private TitleTagRuleRepository $rules;
    private TrackPresetTemplates $templates;
    private PresetTemplateRepository $files;
    private TrackRecipeV2Parser $parser;
    private string $taskKey;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('v352-copies');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $main->getDb();
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $tasks = new TaskRegistry();
        $this->taskKey = $tasks->keyFor(EditTracks::class);
        $languages = new LanguageUtils();
        $factory = new SqliteRunnerFactory();
        $this->files = new PresetTemplateRepository($config, $logger);
        $this->parser = new TrackRecipeV2Parser(new TrackLanguageNormalizer($languages), new TrackCustomRuleParser());
        $this->presets = new TaskPresetRepository($main, $factory, $logger, $handler, $tasks);
        $catalog = new LanguageCatalog($languages);
        $follow = new TrackTemplateCopyFollow($this->presets, $tasks, $this->files, $this->parser, $catalog, new MediaWriteTransaction($main, $logger, $factory), $handler, $logger);
        $this->templates = new TrackPresetTemplates($this->files, $this->presets, $tasks, $this->parser, $catalog, $follow, $handler);
        $this->rules = new TitleTagRuleRepository($main, $logger, $factory, $handler);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsThreeHundredFiftyTwo(): void
    {
        self::assertSame(352, (new V352TrackAndStarterCopiesFollowTheirTemplate())->targetVersion());
    }

    /**
     * A copy that Templates saved of each template, in English and in German, keeps a record of the
     * template file as this version ships it, so the follow leaves it as it is, and the German one names
     * German when its template names English.
     */
    public function testACopyAtThePresentFormRecordsTheTemplateFile(): void
    {
        $saved = [];
        foreach (array_keys(self::tracks()) as $id) {
            foreach (['en', 'de'] as $code) {
                $saved[$this->assertSucceeded($this->templates->import($id, $code))['preset_id']] = [$id, $code];
            }
        }
        $this->forgetRecords();

        $this->apply();

        foreach ($saved as $presetId => [$id, $code]) {
            $record = $this->record('task_presets', $presetId);
            self::assertNotNull($record, "$id $code");
            self::assertSame($id, $record->template);
            self::assertSame(self::tracks()[$id]['present'], $record->templateFingerprint, "$id $code");
            $file = $this->template($id);
            $names = in_array('en', TrackTemplateLanguage::languages(Cast::toStringKeyedArray($file['config'])), true) && !in_array($code, TrackTemplateLanguage::languages(Cast::toStringKeyedArray($file['config'])), true);
            self::assertSame($code === 'de' && $names ? 'de' : '', $record->language, "$id $code");
            // The record names the template's name as Templates wrote it, so a second copy with a number keeps
            // its name when the template is renamed, as Templates' own record says.
            self::assertSame($record->language === 'de' ? TrackTemplateLanguage::in($file, 'de', 'German')['name'] : $file['name'], $record->templateName, "$id $code");
        }
    }

    /**
     * A copy of each earlier form, saved in English and in German as the import of its version saved it,
     * keeps a record of itself, so the follow gives it the present form, unless it is the present form
     * already, as a German copy of a form that differs only by `enm` beside `en` is.
     */
    public function testACopyOfAnEarlierFormRecordsItself(): void
    {
        $saved = $this->earlierCopies();

        $this->apply();

        foreach ($saved as $presetId => [$id, $present]) {
            $record = $this->record('task_presets', $presetId);
            self::assertNotNull($record, "$id $presetId");
            self::assertSame($id, $record->template);
            self::assertSame($present ? self::tracks()[$id]['present'] : $record->savedFingerprint, $record->templateFingerprint, "$id $presetId");
        }
    }

    /**
     * An install that had upgraded its copies to version 2 holds no copy of a form retired by then, so a
     * preset that reads as one is a person's own, unless it is the present form.
     */
    public function testAFormTheInstallHadUpgradedPastIsAPersonsOwn(): void
    {
        $saved = $this->earlierCopies();
        $this->setting('track_presets.template_copies_version', '2');

        $this->apply();

        foreach ($saved as $presetId => [$id, $present]) {
            self::assertSame($present, $this->record('task_presets', $presetId) !== null, "$id $presetId");
        }
    }

    /** A copy a person renamed, or whose description or recipe a person changed, is their own. */
    public function testAChangedCopyIsAPersonsOwn(): void
    {
        $renamed = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $described = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $reordered = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $skipping = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $limited = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $kept = $this->assertSucceeded($this->templates->import('english-first'))['preset_id'];
        $this->forgetRecords();
        self::assertTrue($this->db->exec("UPDATE task_presets SET preset_name = 'My Order' WHERE id = $renamed"));
        // A template's copy holds its recipe alone, so Skip Processed Files or a time limit a person set is a change.
        foreach ([$skipping => ['skip_processed' => true], $limited => ['file_time_limit_seconds' => 600]] as $id => $option) {
            $stored = $this->assertSucceeded($this->presets->storedCopy($id));
            $this->ok($this->presets->updatePreset($id, ['preset_name' => $stored['name'], 'task_key' => $this->taskKey, 'description' => $stored['description'], 'options' => $option + Cast::toStringKeyedArray($stored['options'])]));
        }
        self::assertTrue($this->db->exec("UPDATE task_presets SET description = 'Mine.' WHERE id = $described"));
        $copy = $this->assertSucceeded($this->presets->storedCopy($reordered));
        $options = Cast::toStringKeyedArray($copy['options']);
        $options['track_recipe'] = ['audio' => ['keep' => ['mode' => 'all']]] + Cast::toStringKeyedArray($options['track_recipe'] ?? []);
        $this->ok($this->presets->updatePreset($reordered, ['preset_name' => $copy['name'], 'task_key' => $this->taskKey, 'description' => $copy['description'], 'options' => $options]));
        $this->forgetRecords();

        $this->apply();

        self::assertNull($this->record('task_presets', $renamed));
        self::assertNull($this->record('task_presets', $described));
        self::assertNull($this->record('task_presets', $reordered));
        self::assertNull($this->record('task_presets', $skipping));
        self::assertNull($this->record('task_presets', $limited));
        self::assertNotNull($this->record('task_presets', $kept), 'The sixth copy, English First (6), is unchanged.');
    }

    /**
     * A copy of each form of each starter, with the starter's name, the number a second copy takes, or no
     * description as a copy saved before rules kept one has, keeps a record, while a renamed or changed
     * copy, and a form the install had upgraded past, are a person's own.
     */
    public function testACopyOfEachFormOfEachStarterIsRecorded(): void
    {
        $saved = [];
        foreach (self::starters() as $id => $starter) {
            foreach ($starter['forms'] as $index => $form) {
                $name = $starter['names'][0];
                $saved[$this->rule($index === 0 ? $name : "$name $index", $form, $form['description'])] = [$id, $form['retired_in'], true];
                $saved[$this->rule("$name 1$index", $form, '')] = [$id, $form['retired_in'], true];
                $saved[$this->rule("My $name $index", $form, $form['description'])] = [$id, $form['retired_in'], false];
                $changed = $form;
                $changed['assignment_mode'] = $form['assignment_mode'] === 'sync' ? 'add_only' : 'sync';
                $saved[$this->rule("$name 2$index", $changed, $form['description'])] = [$id, $form['retired_in'], false];
            }
        }
        $this->setting('title_tags.starter_copies_version', '1');

        $this->apply();

        foreach ($saved as $ruleId => [$id, $retired, $copy]) {
            $record = $this->record('tag_definitions', $ruleId);
            $expected = $copy && ($retired === 0 || $retired > 1);
            self::assertSame($expected, $record !== null, "$id rule $ruleId");
            if ($record !== null) {
                self::assertSame($id, $record->template);
                self::assertSame($retired === 0 ? self::starters()[$id]['present'] : $record->savedFingerprint, $record->templateFingerprint);
                self::assertSame(self::starters()[$id]['names'][0], $record->templateName, "$id rule $ruleId");
            }
        }
    }

    /** The versions of the upgraded copies go, because nothing reads them. */
    public function testTheVersionsOfTheUpgradedCopiesGo(): void
    {
        $this->setting('track_presets.template_copies_version', '2');
        $this->setting('title_tags.starter_copies_version', '4');

        $this->apply();

        $count = $this->db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key IN ('track_presets.template_copies_version', 'title_tags.starter_copies_version')");
        self::assertSame(0, $count);
    }

    /** A second run changes nothing more. */
    public function testASecondRunChangesNothing(): void
    {
        $this->earlierCopies();
        $this->apply();
        $before = $this->db->querySingle("SELECT group_concat(template_json, '|') FROM task_presets");

        $this->apply();

        self::assertSame($before, $this->db->querySingle("SELECT group_concat(template_json, '|') FROM task_presets"));
    }

    /**
     * Saves a copy of each earlier form of each track template in English and in German, and answers each
     * preset's template and whether it is the present form.
     *
     * @return array<int, array{0: string, 1: bool}>
     */
    private function earlierCopies(): array
    {
        $saved = [];
        foreach (self::tracks() as $id => $track) {
            $file = $this->template($id);
            foreach ($track['forms'] as $form) {
                if ($form['retired_in'] === 0) {
                    continue;
                }
                foreach (['en' => 'English', 'de' => 'German'] as $code => $label) {
                    $earlier = TrackTemplateLanguage::in([...$file, 'description' => $form['description'], 'config' => $form['recipe']], $code, $label);
                    $present = TrackTemplateLanguage::in($file, $code, $label);
                    $options = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions(['track_recipe' => TrackRecipeCodec::regenerateRuleIds(Cast::toStringKeyedArray($earlier['config']))], $this->parser));
                    $presentOptions = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions(['track_recipe' => Cast::toStringKeyedArray($present['config'])], $this->parser));
                    $name = $this->assertSucceeded($this->presets->freeName($earlier['name'], $this->taskKey));
                    $presetId = $this->assertSucceeded($this->presets->createPreset($name, $this->taskKey, $earlier['description'], $options));
                    $saved[$presetId] = [$id, $earlier['description'] === $present['description'] && self::withoutIds($options) === self::withoutIds($presentOptions)];
                }
            }
        }
        self::assertNotEmpty($saved);

        return $saved;
    }

    /** @return array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>} */
    private function template(string $id): array
    {
        $found = $this->assertSucceeded($this->files->findTemplate('tracks', $id));
        if ($found === []) {
            self::fail("The track template $id is not shipped.");
        }

        return $found;
    }

    /** @param array<string, mixed> $form */
    private function rule(string $name, array $form, string $description): int
    {
        return $this->assertSucceeded($this->rules->saveRow(
            null,
            $name,
            TitleTagRuleService::normalizedName($name),
            false,
            Cast::toString($form['assignment_mode']),
            Cast::toString($form['file_match_mode']),
            Cast::toString($form['file_extensions']),
            TitleTagRuleService::normalizeConditions(Cast::toList($form['conditions'])),
            $description,
        ));
    }

    private function record(string $table, int $id): ?TemplateRecord
    {
        $json = $this->db->querySingle("SELECT template_json FROM $table WHERE id = $id");
        self::assertIsString($json);

        return TemplateRecord::fromJson($json);
    }

    private function forgetRecords(): void
    {
        self::assertTrue($this->db->exec("UPDATE task_presets SET template_json = ''"));
        self::assertTrue($this->db->exec("UPDATE tag_definitions SET template_json = ''"));
    }

    private function setting(string $key, string $value): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key);
        $statement->bindValue(':value', $value);
        self::assertNotFalse($statement->execute());
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $applied = (new V352TrackAndStarterCopiesFollowTheirTemplate())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }

    /** @return array<string, array{name: string, present: string, forms: list<array{retired_in: int, description: string, recipe: array<string, mixed>}>}> */
    private static function tracks(): array
    {
        /** @var array<string, array{name: string, present: string, forms: list<array{retired_in: int, description: string, recipe: array<string, mixed>}>}> */
        return json_decode(Cast::toString((new \ReflectionClassConstant(V352TrackAndStarterCopiesFollowTheirTemplate::class, 'TRACKS'))->getValue()), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{names: list<string>, present: string, forms: list<array{retired_in: int, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<mixed>}>}> */
    private static function starters(): array
    {
        /** @var array<string, array{names: list<string>, present: string, forms: list<array{retired_in: int, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<mixed>}>}> */
        return json_decode(Cast::toString((new \ReflectionClassConstant(V352TrackAndStarterCopiesFollowTheirTemplate::class, 'STARTERS'))->getValue()), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function withoutIds(array $value): array
    {
        unset($value['id']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $part): mixed => is_array($part) ? self::withoutIds($part) : $part, $value);
    }

    /** @param Result<mixed> $result */
    private function ok(Result $result): void
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }
}
