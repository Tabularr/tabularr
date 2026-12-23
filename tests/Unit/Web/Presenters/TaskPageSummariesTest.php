<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Files\NfoWriteGate;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskNeeds;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\SetUndeterminedAudioLanguages;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The list of Run Task that the Media Table, a title page, and the Tasks page carry is kept in each
 * web worker between requests, and every worker builds it again once something it shows changed.
 *
 * Two presenters over one set of version counters stand for two workers. Each change is made while
 * both hold the list, and the worker that did not make the change is the one asked.
 */
final class TaskPageSummariesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use UsesScriptTaskDatabase;

    private bool $nfoWriting = false;

    /** @var list<Connection> */
    private array $connections = [];

    private bool $speechModel = false;

    private string $tesseract = '';

    /** Moved past the seconds a read of the tools' files stands for, so a test never sleeps. */
    private SettableMonotonicClock $clock;

    /** How many times each worker's presenter asked for the connections, which only a build of the list does. */
    private int $connectionReads = 0;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
        $this->clock = new SettableMonotonicClock();
        $this->tesseract = $this->createTemporaryDirectory('task-page-summaries') . '/' . (PHP_OS_FAMILY === 'Windows' ? 'tesseract.exe' : 'tesseract');
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
        $this->removeTemporaryDirectories();
    }

    public function testTheListIsBuiltOnceAndServedToEveryLaterRequest(): void
    {
        [$list] = $this->worker();
        $first = $list();
        $built = $this->connectionReads;
        self::assertGreaterThan(0, $built);

        self::assertSame($first, $list());
        self::assertSame($first, $list());
        self::assertSame($built, $this->connectionReads, 'A later request built the list again although nothing changed.');
    }

    public function testASettingSavedInAnotherWorkerDropsTheList(): void
    {
        [$list] = $this->worker();
        [, $other] = $this->worker();
        self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $this->row($list(), WriteNfoFiles::class)['setting_refusal']);

        $this->nfoWriting = true;
        self::assertTrue($other->bump(CacheNamespace::APP_SETTINGS)->isSuccess());

        self::assertSame('', $this->row($list(), WriteNfoFiles::class)['setting_refusal']);
    }

    /** Script tasks are switched off in config.json, whose writes move a namespace of their own. */
    public function testAWriteOfConfigJsonInAnotherWorkerDropsTheList(): void
    {
        $this->recordScript('find_x.php', '1a2b3c4d', 'Find My Files');
        $this->switchOnScript('find_x.php');
        [$list] = $this->worker();
        [, $other] = $this->worker();
        self::assertContains('Find My Files', array_column($list(), 'label'));

        $this->scriptTasksOn = false;
        self::assertTrue($other->bump(CacheNamespace::CONFIG_GLOBAL)->isSuccess());

        self::assertNotContains('Find My Files', array_column($list(), 'label'));
    }

    /** A connection's permissions are saved with the connection, so a changed permission drops the list as a new connection does. */
    public function testAConnectionSavedInAnotherWorkerDropsTheList(): void
    {
        [$list] = $this->worker();
        [, $other] = $this->worker();
        $needsTmdb = array_filter($list(), static fn(array $task): bool => $task['connection_refusal'] === 'No TMDB is connected');
        self::assertNotSame([], $needsTmdb);

        $this->connections = [new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '')];
        self::assertTrue($other->bump(CacheNamespace::CONFIG_CONNECTIONS)->isSuccess());

        self::assertNotContains('No TMDB is connected', array_column($list(), 'connection_refusal'));
    }

    public function testAScriptTaskSwitchedOnInAnotherWorkerJoinsTheList(): void
    {
        $this->recordScript('find_x.php', '1a2b3c4d', 'Find My Files');
        [$list] = $this->worker();
        self::assertNotContains('Find My Files', array_column($list(), 'label'));

        $this->switchOnScript('find_x.php');

        self::assertContains('Find My Files', array_column($list(), 'label'));
    }

    /** A tool installed or removed outside Tabularr moves no version, so the list is asked for its state. */
    public function testAToolThatAppearsDropsTheListWithoutAnyWrite(): void
    {
        [$list] = $this->worker();
        self::assertNotSame('', $this->row($list(), AddSrtFilesFromImageBasedSubtitles::class)['tool_refusal']);

        file_put_contents($this->tesseract, 'program');
        chmod($this->tesseract, 0755);
        $this->clock->advance(SettingsRegistry::TOOL_FOLDERS_CHECK_SECONDS + 1);

        self::assertSame('', $this->row($list(), AddSrtFilesFromImageBasedSubtitles::class)['tool_refusal']);
    }

    public function testAModelThatIsInstalledDropsTheListWithoutAnyWrite(): void
    {
        [$list] = $this->worker();
        self::assertStringContainsString('The speech language model is not installed', (string) $this->row($list(), SetUndeterminedAudioLanguages::class)['needs_notice']);

        $this->speechModel = true;

        self::assertStringNotContainsString('The speech language model is not installed', (string) $this->row($list(), SetUndeterminedAudioLanguages::class)['needs_notice']);
    }

    /**
     * The list of a page names no preset and none of a task's options, so building it reads no
     * preset, and a saved preset has nothing to drop. Run Task reads the options of every task when
     * it first opens, which is never kept, so a preset saved in between is there.
     */
    public function testThePageListReadsNoPresetAndRunTaskReadsEachOneWhenItOpens(): void
    {
        $presets = [];
        $reads = 0;
        $repository = self::createStub(UiPresetRepository::class);
        $repository->method('getRenamePresets')->willReturnCallback(static function () use (&$presets, &$reads): Result {
            $reads++;

            return Result::successWithArray(['presets' => $presets]);
        });
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]), $repository, self::createStub(ResultHandler::class));
        $registry = new TaskRegistry();
        $rename = $registry->get($registry->keyFor(RenameFromTemplate::class));
        self::assertNotNull($rename);

        self::assertTrue($presenter->presentSummaries([$rename])[0]['has_options']);
        self::assertSame(0, $reads, 'The list a page carries read the presets, which it does not show.');

        self::assertSame([''], $this->presetChoices($presenter->presentAll([$rename])[0]));
        $presets[] = new UiPreset(7, 'rename', 'Mine', false, false, ['mode' => 'template'], '', '');
        self::assertSame(['', '7'], $this->presetChoices($presenter->presentAll([$rename])[0]));
    }

    /**
     * One worker: the list as its next request reads it, and its cache, through which it saves.
     *
     * @return array{\Closure(): list<array<string, mixed>>, VersionedCache}
     */
    private function worker(): array
    {
        $cache = $this->workerCache();
        $connections = self::createStub(ConnectionRegistry::class);
        $connections->method('getEnabledConnections')->willReturnCallback(function (): array {
            $this->connectionReads++;

            return $this->connections;
        });
        $speech = self::createStub(SpokenLanguageListener::class);
        $speech->method('isInstalled')->willReturnCallback(fn(): bool => $this->speechModel);
        $catalog = new OcrModelCatalog(['eng' => ['English', hash('sha256', 'model'), 5, OcrModelSet::English]]);
        $presenter = new TaskDefinitionPresenter(
            RunOptionsFactory::with([]),
            connectionPreflight: new TaskConnectionPreflight(new ProviderAvailability($connections)),
            config: $this->config(),
            taskNeeds: new TaskNeeds(ToolAvailabilityFactory::over(ToolPaths::settings([ExternalTool::Tesseract->value => $this->tesseract]), clock: $this->clock), new OcrModels($catalog), $speech),
            cache: $cache,
        );
        $registry = new TaskRegistry($this->scriptCatalog($cache));

        return [static function () use ($cache, $presenter, $registry): array {
            $cache->beginRequest();

            return $presenter->pageSummaries($registry);
        }, $cache];
    }

    /** A Config whose NFO switch reads the test's, because a real Config loads a real config.json. */
    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            fn(string $key): bool => $key === NfoWriteGate::SETTING ? $this->nfoWriting : SettingsRegistry::defaultBool($key),
        );

        return $config;
    }

    /**
     * @param list<array<string, mixed>> $list
     * @param class-string $class
     * @return array<string, mixed>
     */
    private function row(array $list, string $class): array
    {
        $key = (new TaskRegistry())->keyFor($class);
        foreach ($list as $task) {
            if ($task['key'] === $key) {
                return $task;
            }
        }
        self::fail($class . ' is not in the list.');
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function presetChoices(array $payload): array
    {
        $schema = $payload['options_schema'] ?? [];
        self::assertIsArray($schema);
        $field = array_column($schema, null, 'key')['preset_id'] ?? null;
        self::assertIsArray($field);
        self::assertIsArray($field['options']);

        return array_values(array_map(static fn(mixed $value): string => (string) $value, array_column($field['options'], 'value')));
    }
}
