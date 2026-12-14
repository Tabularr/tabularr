<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\TrackEditor\RetiredTrackTemplateForms;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyUpgrade;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A copy of a track template that nobody changed takes the template's present form once, and a
 * copy a person changed stays as they made it.
 */
final class TrackTemplateCopyUpgradeTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../../../..';

    private SqliteConnection $db;
    private TaskPresetRepository $presets;
    private TrackRecipeV2Parser $parser;
    private TrackPresetTemplates $templates;
    private AppSettingsRepository $settings;
    private TrackTemplateCopyUpgrade $upgrade;
    private string $taskKey;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('template-copies');
        $this->db = new SqliteConnection($dir . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($dir . '/tabularr.db');
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $tasks = new TaskRegistry();
        $this->taskKey = $tasks->keyFor(EditTracks::class);
        $languages = new LanguageUtils();
        $repository = new PresetTemplateRepository($config, $logger);
        $this->parser = new TrackRecipeV2Parser(new TrackLanguageNormalizer($languages), new TrackCustomRuleParser());
        $this->presets = new TaskPresetRepository($main, new SqliteRunnerFactory(), $logger, $handler, $tasks);
        $this->templates = new TrackPresetTemplates($repository, $this->presets, $tasks, $this->parser, new LanguageCatalog($languages));
        $this->settings = new AppSettingsRepository($main, $logger, new SqliteRunnerFactory(), $cache, $handler);
        $this->upgrade = new TrackTemplateCopyUpgrade($this->settings, $this->presets, $tasks, $repository, $this->parser, new LanguageCatalog($languages), $handler, $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Every earlier form of every changed template, saved as the import saved it in English and in
     * German, takes the present form in its own language, and keeps its name and run options. A
     * German copy of a form that differs from the present one only by `enm` beside `en` is the
     * present form already, because both take German, so it is not written.
     */
    public function testAnUnchangedCopyOfAnEarlierFormTakesThePresentForm(): void
    {
        $saved = [];
        $differ = 0;
        foreach (RetiredTrackTemplateForms::forms() as $id => $forms) {
            foreach ($forms as $index => $form) {
                foreach (['en' => 'English', 'de' => 'German'] as $code => $name) {
                    $template = TrackTemplateLanguage::in([...$this->template($id), ...$form], $code, $name);
                    $present = TrackTemplateLanguage::in($this->template($id), $code, $name);
                    $differ += $template['description'] === $present['description'] && $this->stored($template['config']) === $this->stored($present['config']) ? 0 : 1;
                    $saved[$this->save("$id $index $code", $template['description'], $template['config'], ['skip_processed' => true])] = [$id, $code, $name];
                }
            }
        }

        self::assertSame(count($saved) - 10, $differ, 'The ten German copies of the forms before enm are the present form already.');
        self::assertSame($differ, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        foreach ($saved as $presetId => [$id, $code, $name]) {
            $preset = $this->preset($presetId);
            $present = TrackTemplateLanguage::in($this->template($id), $code, $name);
            self::assertSame($present['description'], $preset->description, $preset->presetName);
            self::assertSame($this->stored($present['config']), $preset->options['track_recipe'], $preset->presetName);
            self::assertTrue($preset->options['skip_processed'] ?? null, $preset->presetName);
        }
        self::assertCount((6 * 2 + 10) * 2, $saved);
    }

    /** A copy whose recipe or description a person changed stays as it is, and so does any other preset. */
    public function testAChangedCopyStaysAsThePersonMadeIt(): void
    {
        $form = RetiredTrackTemplateForms::forms()['english-first'][1];
        $recipe = $form['config'];
        $recipe['text'] = ['default' => ['mode' => 'none']] + Cast::toStringKeyedArray($recipe['text'] ?? null);
        $kept = [
            $this->save('Other Recipe', $form['description'], $recipe),
            $this->save('Other Description', 'Mine, with forced subtitles last.', $form['config']),
            $this->save('No Description', '', $form['config']),
            $this->save('Present Form', $this->template('english-first')['description'], $this->template('english-first')['config']),
            $this->save('Untouched Template', $this->template('flags-from-titles')['description'], $this->template('flags-from-titles')['config']),
        ];
        $before = array_map(fn(int $id): TaskPreset => $this->preset($id), $kept);

        self::assertSame(0, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        foreach ($kept as $index => $id) {
            $after = $this->preset($id);
            self::assertSame([$before[$index]->description, $before[$index]->options, $before[$index]->updatedAt], [$after->description, $after->options, $after->updatedAt], $after->presetName);
        }
    }

    /** A renamed copy is still unchanged in what it does, so it is upgraded and keeps its name. */
    public function testARenamedCopyIsUpgradedAndKeepsItsName(): void
    {
        $form = RetiredTrackTemplateForms::forms()['sdh-subtitles-first'][1];
        $id = $this->save('My Subtitles', $form['description'], $form['config']);

        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        $preset = $this->preset($id);
        self::assertSame('My Subtitles', $preset->presetName);
        self::assertSame($this->template('sdh-subtitles-first')['description'], $preset->description);
    }

    /**
     * The upgrade runs once per version, so a copy a person sets back to an earlier form after it
     * stays so, and an install already at the version upgrades nothing.
     */
    public function testTheUpgradeRunsOncePerVersion(): void
    {
        $form = RetiredTrackTemplateForms::forms()['anime-dual-audio'][1];
        $this->save('Before', $form['description'], $form['config']);
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame(TrackTemplateCopyUpgrade::VERSION, Cast::toInt($this->assertSucceeded($this->settings->getByKey(TrackTemplateCopyUpgrade::SETTING_KEY))['value'] ?? null));

        $later = $this->save('After', $form['description'], $form['config']);
        self::assertSame(0, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame($form['description'], $this->preset($later)->description);
    }

    /** A write that fails leaves the version where it was, so the next boot upgrades the copy. */
    public function testAnUpgradeWhoseWriteFailsIsTriedAgainAtTheNextBoot(): void
    {
        $form = RetiredTrackTemplateForms::forms()['anime-dual-audio'][1];
        $id = $this->save('Before', $form['description'], $form['config']);
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_preset_write BEFORE UPDATE ON task_presets BEGIN SELECT RAISE(ABORT, 'write refused'); END"));

        $failed = $this->upgrade->upgradeIfPending();

        self::assertTrue($failed->isFailure(), 'An upgrade whose write failed answered success.');
        self::assertSame(0, Cast::toInt($this->assertSucceeded($this->settings->getByKey(TrackTemplateCopyUpgrade::SETTING_KEY))['value'] ?? 0));
        self::assertTrue($this->db->exec('DROP TRIGGER refuse_preset_write'));
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame($this->template('anime-dual-audio')['description'], $this->preset($id)->description);
    }

    /** A list of the presets that the database does not answer leaves the version where it was. */
    public function testAnUpgradeWhoseListFailsIsTriedAgainAtTheNextBoot(): void
    {
        $form = RetiredTrackTemplateForms::forms()['anime-dual-audio'][1];
        $id = $this->save('Before', $form['description'], $form['config']);
        self::assertTrue($this->db->exec('ALTER TABLE task_presets RENAME TO unreadable_task_presets'));

        self::assertTrue($this->upgrade->upgradeIfPending()->isFailure());
        self::assertSame(0, Cast::toInt($this->assertSucceeded($this->settings->getByKey(TrackTemplateCopyUpgrade::SETTING_KEY))['value'] ?? 0));
        self::assertTrue($this->db->exec('ALTER TABLE unreadable_task_presets RENAME TO task_presets'));
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame($this->template('anime-dual-audio')['description'], $this->preset($id)->description);
    }

    /**
     * An upgrade that cannot write one of its copies is tried again at the next boot, which writes
     * that copy and leaves the one written before the failure, because its present form is no
     * earlier form, and then holds the version.
     */
    public function testAnUpgradeThatCannotWriteOneOfItsCopiesWritesOnlyThatOneAtTheNextBoot(): void
    {
        $form = RetiredTrackTemplateForms::forms()['english-first'][1];
        $written = $this->save('Written', $form['description'], $form['config']);
        $blocked = $this->save('Blocked', $form['description'], $form['config']);
        $this->db->exec("CREATE TRIGGER block_one BEFORE UPDATE ON task_presets WHEN OLD.preset_name = 'Blocked' BEGIN SELECT RAISE(ABORT, 'blocked'); END");

        $failed = $this->upgrade->upgradeIfPending();
        self::assertTrue($failed->isFailure());
        $present = $this->template('english-first')['description'];
        self::assertSame($present, $this->preset($written)->description);
        self::assertSame($form['description'], $this->preset($blocked)->description);

        $this->db->exec('DROP TRIGGER block_one');
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame($present, $this->preset($blocked)->description);
        self::assertSame(TrackTemplateCopyUpgrade::VERSION, Cast::toInt($this->assertSucceeded($this->settings->getByKey(TrackTemplateCopyUpgrade::SETTING_KEY))['value'] ?? null));
    }

    /** A starter preset a new install saved from the present template is not an earlier form. */
    public function testANewInstallsStarterPresetsAreLeftAlone(): void
    {
        $this->assertSucceeded($this->templates->import('english-first'));
        $this->assertSucceeded($this->templates->import('anime-dual-audio', 'fr'));

        self::assertSame(0, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
    }

    /** A copy saved in another language through Templates is matched in that language. */
    public function testACopySavedInAnotherLanguageTakesThePresentFormInThatLanguage(): void
    {
        $form = RetiredTrackTemplateForms::forms()['original-english-only'][1];
        $french = TrackTemplateLanguage::in([...$this->template('original-english-only'), ...$form], 'fr', 'French');
        $id = $this->save('Original & French Only', $french['description'], $french['config']);

        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        $preset = $this->preset($id);
        self::assertStringContainsString('full French subtitles', (string) $preset->description);
        self::assertStringNotContainsString('English', (string) $preset->description);
    }

    /**
     * Saves a preset as Import Template saves one.
     *
     * @param array<int|string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function save(string $name, string $description, array $config, array $options = []): int
    {
        $normalized = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions([...$options, 'track_recipe' => Cast::toStringKeyedArray($config)], $this->parser));

        return $this->assertSucceeded($this->presets->createPreset($name, $this->taskKey, $description, $normalized));
    }

    private function preset(int $id): TaskPreset
    {
        return $this->assertSucceeded($this->presets->getById($id));
    }

    /**
     * @param array<int|string, mixed> $config
     * @return array<string, mixed>
     */
    private function stored(array $config): array
    {
        return $this->assertSucceeded($this->parser->parse(Cast::toStringKeyedArray($config)))->toArray();
    }

    /** @return array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>} */
    private function template(string $id): array
    {
        $found = $this->assertSucceeded($this->templates->find($id));

        return ['id' => $found['id'], 'name' => $found['name'], 'category' => $found['category'], 'description' => $found['description'], 'keywords' => $found['keywords'], 'preset_type' => TrackPresetTemplates::TYPE, 'config' => $found['recipe']];
    }
}
