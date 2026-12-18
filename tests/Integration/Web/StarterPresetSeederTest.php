<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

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
use App\Library\Files\MediaWriteTransaction;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\IncludedPresets;
use App\Web\Services\StarterPresetSeeder;
use App\Web\Services\TemplateCopyFollow;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A new install starts with the starter presets once, and an existing install never gets
 * them.
 */
#[ReadsFolders('web/assets/templates')]
final class StarterPresetSeederTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../..';

    private SqliteConnection $db;
    private SchemaMigrator $migrator;
    private StarterPresetSeeder $seeder;
    private UiPresetRepository $presets;
    private TaskPresetRepository $taskPresets;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('starter-presets');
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

        $this->migrator = new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock());
        $this->presets = new UiPresetRepository($main, $logger, $handler, new SqliteRunnerFactory());
        $templates = new PresetTemplateRepository($config, $logger);
        $languages = new LanguageUtils();
        $tasks = new TaskRegistry();
        $this->taskPresets = new TaskPresetRepository($main, new SqliteRunnerFactory(), $logger, $handler, $tasks);
        $this->seeder = new StarterPresetSeeder(
            new AppSettingsRepository($main, $logger, new SqliteRunnerFactory(), $cache, $handler),
            $templates,
            $this->presets,
            new TrackPresetTemplates(
                $templates,
                $this->taskPresets,
                $tasks,
                new TrackRecipeV2Parser(new TrackLanguageNormalizer($languages), new TrackCustomRuleParser()),
                new LanguageCatalog($languages),
                new TrackTemplateCopyFollow($this->taskPresets, $tasks, $templates, new TrackRecipeV2Parser(new TrackLanguageNormalizer($languages), new TrackCustomRuleParser()), new LanguageCatalog($languages), new MediaWriteTransaction($main, $logger, new SqliteRunnerFactory()), $handler, $logger),
                $handler,
            ),
            new TemplateCopyFollow($this->presets, $templates, $handler),
            $handler,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testANewInstallGetsEveryStarterPresetOnce(): void
    {
        $this->migrator->migrate();

        self::assertSame(11, $this->assertSucceeded($this->seeder->seedIfPending()));
        self::assertSame(0, $this->assertSucceeded($this->seeder->seedIfPending()), 'A second boot saves nothing.');

        self::assertSame([
            'column' => ['Media Tracks', 'Movie Browser', 'TV Episode Browser'],
            'filter' => ['Audio Files', 'Subtitle Files', 'Video Files'],
            'style' => ['Tabularr Default'],
        ], $this->userPresetNames());
    }

    /** The track templates become Edit Tracks presets of the user's own, and none removes a track. */
    public function testANewInstallGetsTheStarterTrackPresets(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());

        $presets = $this->assertSucceeded($this->taskPresets->listAll());
        self::assertSame(
            ['Anime Dual Audio', 'English First', 'Flags from Titles', 'Original Language First'],
            array_map(static fn(TaskPreset $preset): string => $preset->presetName, $presets),
        );
        foreach ($presets as $preset) {
            self::assertFalse($preset->removesTracks(), $preset->presetName);
            self::assertFalse($preset->isBuiltIn(), 'A starter preset is editable.');
            self::assertNotSame('', (string) $preset->description);
            $this->assertSucceeded($this->taskPresets->updatePreset($preset->id, ['preset_name' => $preset->presetName . ' 2', 'task_key' => $preset->taskKey, 'options' => $preset->options]));
        }
        self::assertSame(0, $this->assertSucceeded($this->seeder->seedIfPending()));
        self::assertCount(4, $this->assertSucceeded($this->taskPresets->listAll()));
    }

    /**
     * A starter preset that orders subtitles puts forced ones such as Signs before every other
     * subtitle, below commentary alone, and its description says so.
     */
    public function testTheStarterTrackPresetsPutForcedSubtitlesFirst(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());

        $ordering = [];
        foreach ($this->assertSucceeded($this->taskPresets->listAll()) as $preset) {
            $text = Cast::toStringKeyedArray(Cast::toStringKeyedArray($preset->options['track_recipe'] ?? null)['text'] ?? null);
            $rules = Cast::toList(Cast::toStringKeyedArray($text['order'] ?? null)['rules'] ?? null);
            if ($rules === []) {
                continue;
            }
            $ordering[] = $preset->presetName;
            $by = array_map(static fn(mixed $rule): string => Cast::toString(Cast::toStringKeyedArray($rule)['by'] ?? ''), $rules);
            self::assertSame(['commentary', 'forced'], array_slice($by, 0, 2), $preset->presetName);
            self::assertSame('first', Cast::toStringKeyedArray($rules[1])['direction'] ?? null, $preset->presetName);
            self::assertStringContainsString('Forced subtitles such as Signs come first', (string) $preset->description, $preset->presetName);
        }
        self::assertSame(['Anime Dual Audio', 'English First'], $ordering);
    }

    /** Tabularr Default is on, as the styles the table was last used with. */
    public function testANewInstallOpensWithTabularrDefaultOn(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());

        $preset = Cast::toString($this->db->querySingle("SELECT id FROM ui_presets WHERE kind = 'style' AND name = 'Tabularr Default'"));
        self::assertNotSame('', $preset);
        self::assertSame($preset, Cast::toString($this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'media_table.last_style_preset_ids'")));
    }

    /** A deleted starter preset stays deleted, because the marker is spent. */
    public function testADeletedStarterPresetIsNotSavedAgain(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());

        $id = Cast::toString($this->db->querySingle("SELECT id FROM ui_presets WHERE kind = 'filter' AND name = 'Video Files'"));
        $this->assertSucceeded($this->presets->deleteFilterPreset($id));
        self::assertSame(0, $this->assertSucceeded($this->seeder->seedIfPending()));

        self::assertNotContains('Video Files', $this->userPresetNames()['filter']);
    }

    /** An existing install carries no marker, so it gets no starter presets. */
    public function testAnInstallWithoutTheMarkerGetsNoStarterPresets(): void
    {
        $this->migrator->migrate();
        self::assertTrue($this->db->exec("DELETE FROM app_settings WHERE setting_key = '" . SchemaMigrator::STARTER_PRESETS_PENDING_KEY . "'"));

        self::assertSame(0, $this->assertSucceeded($this->seeder->seedIfPending()));
        self::assertSame([], $this->userPresetNames());
        self::assertSame([], $this->assertSucceeded($this->taskPresets->listAll()));
        self::assertNull($this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'media_table.last_style_preset_ids'"));
    }

    /** A starter preset keeps its template's description and notes the template it came from. */
    public function testAStarterPresetKeepsItsTemplatesDescriptionAndSource(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());

        $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::APP_DIR . '/web/assets/templates/column/movie-browser.json'), true, flags: JSON_THROW_ON_ERROR));
        $row = $this->row('column', 'Movie Browser');
        self::assertSame($template['description'] ?? null, $row['description']);
        $source = PresetSource::stored($row['source_json']);
        self::assertSame(PresetOrigin::Included, $source?->origin);
        self::assertSame(IncludedPresets::id('column', 'movie-browser'), $source->id);
        self::assertSame('movie-browser', $source->templateRecord?->template);
        self::assertSame('Movie Browser', $source->templateRecord->templateName);
        self::assertSame(0, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()), 'The shipped templates are the ones saved.');
    }

    /** A starter preset nobody changed takes a newer template's config and description, under the template's name. */
    public function testAnUnchangedStarterPresetFollowsANewerTemplate(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());
        $newer = $this->newerTemplates();

        self::assertSame(1, $this->assertSucceeded($this->follow($newer)->follow()));

        $row = $this->row('column', 'Movie Browser');
        self::assertSame('A newer form.', $row['description']);
        self::assertSame(['file.filename', 'file.file_size'], array_column(Cast::toList(json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR)), 'key'));
        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()), 'A second boot changes nothing.');
    }

    /** A starter preset a person changed, in its columns, its description, or its name, is theirs and stays as it is. */
    public function testAChangedStarterPresetStaysAsItIs(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());
        $movies = $this->row('column', 'Movie Browser');
        $this->assertSucceeded($this->presets->saveColumnPreset('Movie Browser', array_slice($this->columns('Movie Browser'), 0, 3), $movies['id']));
        $episodes = $this->row('column', 'TV Episode Browser');
        $this->assertSucceeded($this->presets->saveColumnPreset('TV Episode Browser', $this->columns('TV Episode Browser'), $episodes['id'], description: 'Mine.'));
        $tracks = $this->row('column', 'Media Tracks');
        $this->assertSucceeded($this->presets->saveColumnPreset('My Tracks', $this->columns('Media Tracks'), $tracks['id']));
        $changed = [$this->row('column', 'Movie Browser'), $this->row('column', 'TV Episode Browser'), $this->row('column', 'My Tracks')];

        self::assertSame(0, $this->assertSucceeded($this->follow($this->newerTemplates(['movie-browser', 'tv-episode-browser', 'media-tracks']))->follow()));

        self::assertSame($changed, [$this->row('column', 'Movie Browser'), $this->row('column', 'TV Episode Browser'), $this->row('column', 'My Tracks')]);
    }

    /** A copy of a starter preset is the person's own, so only the starter follows its template. */
    public function testACopyOfAStarterPresetDoesNotFollow(): void
    {
        $this->migrator->migrate();
        $this->assertSucceeded($this->seeder->seedIfPending());
        $this->assertSucceeded($this->presets->duplicateColumnPreset($this->row('column', 'Movie Browser')['id']));
        $copy = $this->row('column', 'Movie Browser (Copy)');

        self::assertSame(1, $this->assertSucceeded($this->follow($this->newerTemplates())->follow()));

        self::assertSame($copy, $this->row('column', 'Movie Browser (Copy)'));
        self::assertNull(PresetSource::stored($copy['source_json'])?->templateRecord);
    }

    /** A record that a file or a form claims is never read, so only this install's own starter presets follow. */
    public function testASourceFromAFileCarriesNoRecord(): void
    {
        $record = ['template' => 'movie-browser', 'template_fingerprint' => str_repeat('a', 64), 'saved_fingerprint' => str_repeat('b', 64), 'template_name' => 'Movie Browser'];

        self::assertNull(PresetSource::claimed(['author' => 'Someone', 'template' => $record])?->templateRecord);
        self::assertNull(PresetSource::stored((string) json_encode(['author' => 'Someone', 'origin' => 'file', 'template' => $record]))?->templateRecord);
        self::assertNotNull(PresetSource::stored((string) json_encode(['id' => 'affc58e0', 'author' => 'Tabularr', 'origin' => 'included', 'template' => $record]))?->templateRecord);
    }

    private function follow(string $appDir): TemplateCopyFollow
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);
        $logger = self::createStub(LoggerInterface::class);

        return new TemplateCopyFollow($this->presets, new PresetTemplateRepository($config, $logger), new ResultHandler($logger));
    }

    /**
     * An app folder whose named column templates are a newer form, Movie Browser's alone by default, and
     * whose other templates ship as they are.
     *
     * @param list<string> $newer
     */
    private function newerTemplates(array $newer = ['movie-browser']): string
    {
        $dir = $this->createTemporaryDirectory('newer-templates');
        foreach (['column', 'filter', 'style'] as $kind) {
            mkdir($dir . '/web/assets/templates/' . $kind, 0o777, true);
            foreach (glob(self::APP_DIR . '/web/assets/templates/' . $kind . '/*.json') ?: [] as $file) {
                copy($file, $dir . '/web/assets/templates/' . $kind . '/' . basename($file));
            }
        }
        foreach ($newer as $id) {
            $path = $dir . '/web/assets/templates/column/' . $id . '.json';
            $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
            $template['description'] = 'A newer form.';
            $template['config'] = [['key' => 'file.filename', 'pinned' => true], ['key' => 'file.file_size']];
            file_put_contents($path, json_encode($template, JSON_THROW_ON_ERROR));
        }

        return $dir;
    }

    /** @return array{id: string, name: string, description: string, config_json: string, source_json: string} */
    private function row(string $kind, string $name): array
    {
        $statement = $this->db->prepare('SELECT id, name, description, config_json, source_json FROM ui_presets WHERE kind = :kind AND name = :name');
        self::assertNotFalse($statement);
        $statement->bindValue(':kind', $kind);
        $statement->bindValue(':name', $name);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row, $name);

        return [
            'id'          => Cast::toString($row['id'] ?? null),
            'name'        => Cast::toString($row['name'] ?? null),
            'description' => Cast::toString($row['description'] ?? null),
            'config_json' => Cast::toString($row['config_json'] ?? null),
            'source_json' => Cast::toString($row['source_json'] ?? null),
        ];
    }

    /** @return list<array<string, string>> */
    private function columns(string $name): array
    {
        return array_map(
            static fn(mixed $column): array => array_map(Cast::toString(...), Cast::toStringKeyedArray($column)),
            Cast::toList(json_decode($this->row('column', $name)['config_json'], true, flags: JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * The user presets by type, each list sorted by name.
     *
     * @return array<string, list<string>>
     */
    private function userPresetNames(): array
    {
        $result = $this->db->query('SELECT kind, name FROM ui_presets WHERE is_system = 0 ORDER BY kind, name COLLATE NOCASE');
        self::assertNotFalse($result);
        $names = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            /** @var array{kind: string, name: string} $row */
            $names[$row['kind']][] = $row['name'];
        }
        $result->finalize();

        return $names;
    }
}
