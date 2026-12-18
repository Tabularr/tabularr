<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Security\PresetSourceSeal;
use App\Web\Services\IncludedPresets;
use App\Web\Services\MediaTablePresetService;
use App\Web\Services\PresetSources;
use App\Web\Services\TemplateCopyFollow;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A copy a person adds from Templates follows its template as a starter preset does: while nobody changes
 * it, it takes the template's present config, description, and name, and a copy saved with a change, or
 * changed after, is the person's own.
 */
#[ReadsFolders('web/assets/templates')]
final class TemplateCopyFollowTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../..';

    private SqliteConnection $db;
    private UiPresetRepository $presets;
    private MediaTablePresetService $service;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('template-copies');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $main->getDb();
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $this->presets = new UiPresetRepository($main, $logger, $handler, new SqliteRunnerFactory());
        $templates = new PresetTemplateRepository($config, $logger);
        $reader = new PresetFileReader(new PresetShapes(), null);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $this->service = new MediaTablePresetService(
            $this->presets,
            new StylePresetRepository($this->presets, $cache, $handler),
            $templates,
            $reader,
            \Tests\Support\References\ReferenceDirectories::holding([]),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([]), 'listLibrariesWithPaths' => Result::successWithArray([])]), $handler),
            new PresetSources($this->presets, new IncludedPresets($templates, $reader, $handler), new PresetSourceSeal($dir . '/seal.key'), $handler),
            new TemplateCopyFollow($this->presets, $templates, $handler),
            $handler,
            $logger,
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Import Template keeps a record of the template, and the copy takes a newer form of it. */
    public function testACopyFromTemplatesFollowsANewerTemplate(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $source = PresetSource::stored($this->row('Movie Browser')['source_json']);
        self::assertSame('movie-browser', $source?->templateRecord?->template);
        self::assertSame(0, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()), 'The shipped template is the one saved.');

        $newer = $this->newerTemplate(['description' => 'A newer form.', 'config' => [['key' => 'file.filename', 'pinned' => true], ['key' => 'file.file_size']]]);

        self::assertSame(1, $this->assertSucceeded($this->follow($newer)->follow()));
        $row = $this->row('Movie Browser');
        self::assertSame('A newer form.', $row['description']);
        self::assertSame(['file.filename', 'file.file_size'], array_column(Cast::toList(json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR)), 'key'));
        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()), 'A second start changes nothing.');
    }

    /** A copy saved with a change, such as one from Customize, is the person's own from the start. */
    public function testACopySavedWithAChangeKeepsNoRecord(): void
    {
        $template = $this->template('movie-browser');
        $columns = array_slice(Cast::toList($template['config']), 0, 3);
        $this->save(['name' => 'Movie Browser', 'columns_json' => json_encode($columns, JSON_THROW_ON_ERROR), 'description' => Cast::toString($template['description']), 'template_id' => 'movie-browser']);

        self::assertNull(PresetSource::stored($this->row('Movie Browser')['source_json'])?->templateRecord);
    }

    /** A copy a person changed after it was added, in its columns or its name, stays as it is. */
    public function testAChangedCopyStaysAsItIs(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $this->addFromTemplates('TV Episode Browser', 'tv-episode-browser');
        $movies = $this->row('Movie Browser');
        $this->save(['name' => 'Movie Browser', 'preset_id' => $movies['id'], 'columns_json' => json_encode(array_slice(Cast::toList(json_decode($movies['config_json'], true)), 0, 2), JSON_THROW_ON_ERROR)]);
        $episodes = $this->row('TV Episode Browser');
        $this->save(['name' => 'My Episodes', 'preset_id' => $episodes['id'], 'columns_json' => $episodes['config_json']]);
        $before = [$this->row('Movie Browser'), $this->row('My Episodes')];
        $newer = $this->newerTemplate(['description' => 'A newer form.'], ['movie-browser', 'tv-episode-browser']);

        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertSame($before, [$this->row('Movie Browser'), $this->row('My Episodes')]);
    }

    /** A renamed template gives its new name to an unchanged copy that has its earlier name. */
    public function testAnUnchangedCopyTakesTheTemplatesNewName(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $newer = $this->newerTemplate(['name' => 'Film Browser']);

        self::assertSame(1, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertSame('Film Browser', $this->row('Film Browser')['name']);
        self::assertSame('Film Browser', PresetSource::stored($this->row('Film Browser')['source_json'])?->templateRecord?->templateName);
    }

    /**
     * A copy keeps its name when another preset already has the template's new one, and a copy added under
     * another name, because one with the template's name was there, keeps that name.
     */
    public function testACopyKeepsItsNameWhenTheNewOneIsTakenOrItWasNeverTheTemplates(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $this->addFromTemplates('Movie Browser 2', 'movie-browser');
        $this->save(['name' => 'Film Browser', 'columns_json' => json_encode([['key' => 'file.filename', 'pinned' => true]], JSON_THROW_ON_ERROR)]);
        $newer = $this->newerTemplate(['name' => 'Film Browser', 'description' => 'A newer form.']);

        self::assertSame(2, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertSame('A newer form.', $this->row('Movie Browser')['description']);
        self::assertSame('A newer form.', $this->row('Movie Browser 2')['description']);
        self::assertSame('Movie Browser', PresetSource::stored($this->row('Movie Browser')['source_json'])?->templateRecord?->templateName, 'It still has the name the template had.');
    }

    /** Saves a template through the builder's save as Import Template does. */
    private function addFromTemplates(string $name, string $id): void
    {
        $template = $this->template($id);
        $this->save(['name' => $name, 'columns_json' => json_encode($template['config'], JSON_THROW_ON_ERROR), 'description' => Cast::toString($template['description']), 'template_id' => $id]);
    }

    /** @param array<string, string> $body */
    private function save(array $body): void
    {
        $this->assertSucceeded($this->service->saveColumnPreset(new Request('POST', '/ui/media/column-presets/save', body: $body + ['preset_id' => ''])));
    }

    /** @return array<string, mixed> */
    private function template(string $id): array
    {
        return Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::APP_DIR . '/web/assets/templates/column/' . $id . '.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    private function follow(string $appDir): TemplateCopyFollow
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);
        $logger = self::createStub(LoggerInterface::class);

        return new TemplateCopyFollow($this->presets, new PresetTemplateRepository($config, $logger), new ResultHandler($logger));
    }

    /**
     * An app folder whose named column templates take the given parts, Movie Browser's alone by default,
     * and whose other templates ship as they are.
     *
     * @param array<string, mixed> $parts
     * @param list<string> $ids
     */
    private function newerTemplate(array $parts, array $ids = ['movie-browser']): string
    {
        $dir = $this->createTemporaryDirectory('newer-templates');
        foreach (['column', 'filter', 'style'] as $kind) {
            mkdir($dir . '/web/assets/templates/' . $kind, 0o777, true);
            foreach (glob(self::APP_DIR . '/web/assets/templates/' . $kind . '/*.json') ?: [] as $file) {
                copy($file, $dir . '/web/assets/templates/' . $kind . '/' . basename($file));
            }
        }
        foreach ($ids as $id) {
            $path = $dir . '/web/assets/templates/column/' . $id . '.json';
            file_put_contents($path, json_encode($parts + $this->template($id), JSON_THROW_ON_ERROR));
        }

        return $dir;
    }

    /** @return array{id: string, name: string, description: string, config_json: string, source_json: string} */
    private function row(string $name): array
    {
        $statement = $this->db->prepare("SELECT id, name, description, config_json, source_json FROM ui_presets WHERE kind = 'column' AND name = :name");
        self::assertNotFalse($statement);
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
}
