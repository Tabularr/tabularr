<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\AppSettingsRepository;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\JobInputRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Controllers\MediaDetailController;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use App\Web\Services\MetadataChoicePanels;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\CheckedViewRenderer;

/** Stored JSON warnings identify the record before a boundary consumes its fallback. */
final class StoredJsonDiagnosticsTest extends TestCase
{
    use AssertsResults;

    public function testPresetSnapshotWarningNamesTheRecordAndKeepsNoOptions(): void
    {
        $logger = new SpyLogger();
        $database = self::createStub(SqliteConnection::class);
        $statement = self::createStub(SqliteStatement::class);
        $rows = self::createStub(SqliteResultSet::class);
        $rows->method('fetchArray')->willReturn(['options_json' => '{broken']);
        $statement->method('execute')->willReturn($rows);
        $database->method('prepare')->willReturn($statement);
        $reflection = new \ReflectionClass(TaskJobRepository::class);
        $repository = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('logger')->setValue($repository, $logger);
        $reflection->getProperty('sqliteStatementRunner')->setValue($repository, new SqliteStatementRunner($database, $logger));
        $reflection->getProperty('taskRegistry')->setValue($repository, new \App\Tasks\Execution\TaskRegistry());

        self::assertSame([], self::assertSucceeded($repository->presetSnapshotOptions(812)));
        self::assertSame([
            'job_preset_snapshots.options_json of row 812:position=0 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no options.',
        ], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
    }

    public function testDetailControllerReportsGenresAndPassesTheEmptyListToTheView(): void
    {
        $logger = new SpyLogger();
        $service = self::createStub(MediaTableService::class);
        $service->method('fetchTitleDetail')->willReturn(Result::successWithArray([
            'title' => 'Example',
            'media_manager_details' => ['id' => 812, 'genres' => '{broken'],
        ]));
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $renderer = $this->createMock(ViewRenderer::class);
        $renderer->expects($this->once())->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame('partials/media-detail-panel.php', $view);
            /** @var array<string, mixed> $data */
            /** @var array<string, array<string, list<string>>> $lists */
            $lists = $data['detailTextLists'];
            self::assertSame([], $lists['media_manager']['genres']);
            return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $data);
        });
        $reflection = new \ReflectionClass(MediaDetailController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['mediaTableService' => $service, 'viewRenderer' => $renderer, 'logger' => $logger,
            'resultHandler' => new ResultHandler($logger), 'appSettingsRepository' => $settings,
            'metadataChoicePanels' => self::createStub(MetadataChoicePanels::class)] as $property => $value) {
            $reflection->getProperty($property)->setValue($controller, $value);
        }

        $response = $controller->titleDetailFromTitleId(new Request('GET', '/partials/title/1', routeParams: ['id' => '1']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Example', $response->getBody());
        self::assertStringNotContainsString('{broken', $response->getBody());
        self::assertSame([
            'mediamanager_titles.genres_json of row 812 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no genres.',
        ], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
    }

    public function testJobHydrationReachesTheEventsChannelWithItsFallback(): void
    {
        $events = new \App\Core\Events\EventBuffer();
        $sink = new \Tests\Support\Logging\CollectingLogSink();
        $config = self::createStub(\App\Config\Config::class);
        $config->method('settingString')->willReturn('UTC');
        $logger = new \App\Core\Logging\Logger(
            \App\Core\Logging\LogThreshold::Silent,
            \App\Core\Logging\LogThreshold::Debug,
            new \App\Core\Logging\LogClock($config),
            'test',
            42,
            new \App\Core\Logging\ConsoleSink(\Tests\Support\RunOptionsFactory::with([]), false),
            [$sink],
            eventSink: $events,
        );
        $database = self::createStub(SqliteConnection::class);
        $statement = self::createStub(SqliteStatement::class);
        $rows = self::createStub(SqliteResultSet::class);
        $rows->method('fetchAll')->willReturn([['id' => 812, 'options_json' => '{broken']]);
        $statement->method('execute')->willReturn($rows);
        $database->method('prepare')->willReturn($statement);
        $reflection = new \ReflectionClass(TaskJobRepository::class);
        $repository = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('resultHandler')->setValue($repository, new ResultHandler($logger));
        $reflection->getProperty('sqliteStatementRunner')->setValue($repository, new SqliteStatementRunner($database, $logger));
        $reflection->getProperty('inputs')->setValue($repository, JobInputRepository::on(new SqliteStatementRunner($database, $logger)));
        $reflection->getProperty('taskRegistry')->setValue($repository, new \App\Tasks\Execution\TaskRegistry());

        $jobs = self::assertSucceeded($repository->pastDeadlines(1000.0));
        self::assertSame([], $jobs[0]->options);
        $entries = $events->drain();
        self::assertCount(1, $entries);
        self::assertSame('warning', $entries[0]->level);
        self::assertStringContainsString('jobs.options_json of row 812 is not valid JSON (' . JsonErrorText::of('{broken') . '); read as no options.', $entries[0]->message);
        self::assertStringNotContainsString('[TaskJob]', $entries[0]->message);
        self::assertSame(TaskJobRepository::class . '::pastDeadlines', $entries[0]->origin);
        self::assertCount(1, $sink->records);
    }
}
