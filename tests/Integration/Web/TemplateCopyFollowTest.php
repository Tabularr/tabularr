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
    private string $dir;
    private UiPresetRepository $presets;
    private MediaTablePresetService $service;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('template-copies');
        $this->dir = $dir;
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

    /**
     * A start at which no column, filter, or style template changed reads the copies once and opens no
     * write, because every FrankenPHP worker runs the follow when it starts, before the first page it serves.
     */
    public function testAStartAtWhichNoTemplateChangedOpensNoWrite(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');

        [$followed, $statements] = $this->db->recordingStatements(fn(): int => $this->assertSucceeded($this->follow(self::APP_DIR)->follow()));

        self::assertSame(0, $followed);
        self::assertSame([], array_values(array_filter($statements, static fn(string $sql): bool => preg_match('/^\s*(BEGIN|SAVEPOINT|INSERT|UPDATE|DELETE)\b/i', $sql) === 1)), 'A start at which no template changed opens no write.');
        self::assertCount(1, $statements, 'It reads the copies once.');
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

    /**
     * A copy a person renamed, or gave another description, and then set back by hand is theirs for good,
     * as one whose columns they changed and set back is.
     */
    public function testACopyChangedAndSetBackByHandStaysTheirs(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $this->addFromTemplates('TV Episode Browser', 'tv-episode-browser');
        $this->addFromTemplates('Music Browser', 'music-browser');
        $movies = $this->row('Movie Browser');
        $this->save(['name' => 'My Movies', 'preset_id' => $movies['id'], 'columns_json' => $movies['config_json']]);
        $this->save(['name' => 'Movie Browser', 'preset_id' => $movies['id'], 'columns_json' => $movies['config_json']]);
        $episodes = $this->row('TV Episode Browser');
        $this->save(['name' => 'TV Episode Browser', 'preset_id' => $episodes['id'], 'columns_json' => $episodes['config_json'], 'description' => 'Mine.']);
        $this->save(['name' => 'TV Episode Browser', 'preset_id' => $episodes['id'], 'columns_json' => $episodes['config_json'], 'description' => $episodes['description']]);
        $music = $this->row('Music Browser');
        $columns = Cast::toList(json_decode($music['config_json'], true, flags: JSON_THROW_ON_ERROR));
        $this->save(['name' => 'Music Browser', 'preset_id' => $music['id'], 'columns_json' => json_encode(array_slice($columns, 0, 2), JSON_THROW_ON_ERROR)]);
        $this->save(['name' => 'Music Browser', 'preset_id' => $music['id'], 'columns_json' => $music['config_json']]);
        $newer = $this->newerTemplate(['description' => 'A newer form.'], ['movie-browser', 'tv-episode-browser', 'music-browser']);

        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertNotSame('A newer form.', $this->row('Movie Browser')['description']);
        self::assertNotSame('A newer form.', $this->row('TV Episode Browser')['description']);
        self::assertNotSame('A newer form.', $this->row('Music Browser')['description']);
    }

    /** A copy whose template a later version no longer ships stays as it is, and keeps its record. */
    public function testACopyOfATemplateNoLongerShippedStaysAsItIs(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $before = $this->row('Movie Browser');
        $newer = $this->newerTemplate(['description' => 'A newer form.'], []);
        unlink($newer . '/web/assets/templates/column/movie-browser.json');

        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertSame($before, $this->row('Movie Browser'));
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

    /**
     * A person who saves a copy while a starting worker gives it its template's new form keeps their change
     * for good: the save either lands after the follow and makes the copy theirs, or waits for the follow and
     * then does. Read and written in steps, the follow wrote its record after the person's save, which made
     * their form the one the copy was saved with, so the next form of the template overwrote it.
     */
    public function testAPersonsSaveDuringTheFollowIsNeverOverwritten(): void
    {
        $this->addFromTemplates('Movie Browser', 'movie-browser');
        $id = $this->row('Movie Browser')['id'];
        $mine = json_encode([['key' => 'file.filename', 'pinned' => true], ['key' => 'video.format']], JSON_THROW_ON_ERROR);
        $person = $this->personOnAnotherConnection();
        $saved = false;
        $newer = $this->newerTemplate(['description' => 'A newer form.']);
        $reads = 0;
        // The follow reads the template folder once to compare and once to note what it wrote, and the person
        // saves between the two, as a save in another worker can at any moment.
        $follow = $this->followReading($newer, function () use (&$reads, &$saved, $person, $id, $mine): void {
            if (++$reads === 2) {
                $saved = $person->saveColumnPreset(new Request('POST', '/ui/media/column-presets/save', body: ['name' => 'Movie Browser', 'preset_id' => $id, 'columns_json' => $mine]))->isSuccess();
            }
        });

        $this->assertSucceeded($follow->follow());
        if (!$saved) {
            // The follow held the write, so the person's save waited and lands now.
            $this->assertSucceeded($person->saveColumnPreset(new Request('POST', '/ui/media/column-presets/save', body: ['name' => 'Movie Browser', 'preset_id' => $id, 'columns_json' => $mine])));
        }
        $newest = $this->newerTemplate(['description' => 'The newest form.', 'config' => [['key' => 'file.filename', 'pinned' => true], ['key' => 'file.file_size']]]);
        $this->assertSucceeded($this->follow($newest)->follow());

        $row = $this->row('Movie Browser');
        self::assertSame(['file.filename', 'video.format'], array_column(Cast::toList(json_decode($row['config_json'], true, flags: JSON_THROW_ON_ERROR)), 'key'), 'The person\'s columns stay.');
        self::assertNotSame('The newest form.', $row['description']);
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

    /** A follow that calls `$onRead` each time it reads the template folder. */
    private function followReading(string $appDir, \Closure $onRead): TemplateCopyFollow
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturnCallback(static function () use ($appDir, $onRead): string {
            $onRead();

            return $appDir;
        });
        $logger = self::createStub(LoggerInterface::class);

        return new TemplateCopyFollow($this->presets, new PresetTemplateRepository($config, $logger), new ResultHandler($logger));
    }

    /** The preset save of a person in another worker, on its own connection to the same database. */
    private function personOnAnotherConnection(): MediaTablePresetService
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dir);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $main->getDb()->busyTimeout(20);
        $presets = new UiPresetRepository($main, $logger, $handler, new SqliteRunnerFactory());
        $templates = new PresetTemplateRepository($config, $logger);
        $reader = new PresetFileReader(new PresetShapes(), null);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());

        return new MediaTablePresetService(
            $presets,
            new StylePresetRepository($presets, $cache, $handler),
            $templates,
            $reader,
            \Tests\Support\References\ReferenceDirectories::holding([]),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([]), 'listLibrariesWithPaths' => Result::successWithArray([])]), $handler),
            new PresetSources($presets, new IncludedPresets($templates, $reader, $handler), new PresetSourceSeal($this->dir . '/seal.key'), $handler),
            new TemplateCopyFollow($presets, $templates, $handler),
            $handler,
            $logger,
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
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
