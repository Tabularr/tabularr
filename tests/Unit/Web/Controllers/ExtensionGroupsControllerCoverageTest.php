<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Web\Controllers\ExtensionGroupsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins extension group responses through the real validation and SQLite write paths. */
final class ExtensionGroupsControllerCoverageTest extends TestCase
{
    private SqliteConnection $db;
    private ExtensionGroupsController $controller;
    /** @var array{template: string, data: array<mixed>} */
    private array $lastRender = ['template' => '', 'data' => []];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE app_settings (
            setting_key TEXT PRIMARY KEY, setting_value TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT
        )');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $service = new ExtensionGroupService(
            new AppSettingsRepository($database, $logger, new SqliteRunnerFactory(), $cache, $handler),
            $cache,
            $handler,
        );
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                $this->lastRender = ['template' => $template, 'data' => $data];
                return '<groups>';
            },
        );
        $this->controller = new ExtensionGroupsController($renderer, $handler, $csrf, $service, $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidGroups(): iterable
    {
        yield 'create missing name' => ['extensionGroupsCreate', '', 'mkv', 'Group name is required.'];
        yield 'create empty extensions' => ['extensionGroupsCreate', 'custom', ' . , ', 'At least one extension is required.'];
        yield 'create duplicate' => ['extensionGroupsCreate', 'video', 'mkv', 'Group "video" already exists.'];
        yield 'update missing name' => ['extensionGroupsUpdate', '', 'mkv', 'Group name is required.'];
        yield 'update empty extensions' => ['extensionGroupsUpdate', 'video', '', 'At least one extension is required.'];
        yield 'update unknown' => ['extensionGroupsUpdate', 'absent', 'mkv', 'Group "absent" not found.'];
        yield 'delete unknown' => ['extensionGroupsDelete', 'absent', '', 'Group "absent" not found.'];
    }

    #[DataProvider('invalidGroups')]
    public function testValidationKeepsItsMessageInBothResponseFormats(string $method, string $name, string $extensions, string $message): void
    {
        foreach ([true, false] as $json) {
            $response = $this->write($method, $this->request($name, $extensions, $json));
            self::assertSame(422, $response->getStatusCode());
            $payload = $json ? json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR) : $this->lastRender;
            self::assertSame($json ? ['ok' => false, 'error' => $message] : [
                'template' => 'partials/extension-groups-settings.php',
                'data' => [
                    'mergedGroups' => \App\Library\Extensions\ExtensionGroupDefaults::BUILT_IN_GROUPS,
                    'overrideNames' => [],
                    'error' => $message,
                ],
            ], $payload);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        yield 'create' => ['extensionGroupsCreate'];
        yield 'update' => ['extensionGroupsUpdate'];
        yield 'delete' => ['extensionGroupsDelete'];
    }

    #[DataProvider('writes')]
    public function testSuccessfulWritesReturnTheJsonEnvelope(string $method): void
    {
        $response = $this->write($method, $this->request($method === 'extensionGroupsCreate' ? 'custom' : 'video', 'mkv', true));
        self::assertSame([200, ['ok' => true]], [$response->getStatusCode(), json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR)]);
    }

    #[DataProvider('writes')]
    public function testAFailedWriteKeepsItsStatusAndSaysTheDatabaseReportedAnError(string $method): void
    {
        $this->db->exec("CREATE TRIGGER refuse_settings BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'settings write refused'); END");
        $response = $this->write($method, $this->request($method === 'extensionGroupsCreate' ? 'custom' : 'video', 'mkv', true));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'ok' => false,
            'error' => ReaderMessage::DATABASE_ERROR,
        ], json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testEditsAndWritesRenderTheCurrentGroups(): void
    {
        $edit = $this->controller->extensionGroupsEditRow($this->request('video', '', false));
        self::assertSame([200, '<groups>', [
            'template' => 'partials/extension-groups-edit-row.php',
            'data' => ['groupName' => 'video', 'extString' => implode(', ', \App\Library\Extensions\ExtensionGroupDefaults::BUILT_IN_GROUPS['video']), 'csrfToken' => 'token'],
        ]], [$edit->getStatusCode(), $edit->getBody(), $this->lastRender]);
        foreach ([
            ['extensionGroupsCreate', 'custom', ' .ASS, mkv ', ['ass', 'mkv']],
            ['extensionGroupsUpdate', 'custom', 'mp4', ['mp4']],
            ['extensionGroupsDelete', 'custom', '', null],
        ] as [$method, $name, $extensions, $expected]) {
            $response = $this->write($method, $this->request($name, $extensions, false));
            self::assertSame([200, '<groups>', [
                'template' => 'partials/extension-groups-settings.php',
                'data' => [
                    'mergedGroups' => \App\Library\Extensions\ExtensionGroupDefaults::BUILT_IN_GROUPS + ($expected === null ? [] : ['custom' => $expected]),
                    'overrideNames' => $expected === null ? [] : ['custom'],
                    'error' => '',
                ],
            ]], [$response->getStatusCode(), $response->getBody(), $this->lastRender]);
        }
        $partial = $this->controller->extensionGroupsPartial($this->request('', '', false));
        self::assertSame([200, '<groups>', 'partials/extension-groups-settings.php', ''], [
            $partial->getStatusCode(), $partial->getBody(), $this->lastRender['template'], $this->lastRender['data']['error'],
        ]);
        $missing = $this->controller->extensionGroupsEditRow($this->request('absent', '', false));
        self::assertSame([404, '<tr><td colspan="4">Group not found.</td></tr>'], [$missing->getStatusCode(), $missing->getBody()]);
    }

    private function request(string $name, string $extensions, bool $json): Request
    {
        return new Request('POST', '/ui/settings/extension-groups', [], [
            'Accept' => $json ? 'application/json' : 'text/html',
        ], ['name' => ' ' . $name . ' ', 'extensions' => $extensions], ['name' => $name]);
    }

    /** Dispatches a write endpoint while preserving its response type. */
    private function write(string $method, Request $request): Response
    {
        return match ($method) {
            'extensionGroupsUpdate' => $this->controller->extensionGroupsUpdate($request),
            'extensionGroupsDelete' => $this->controller->extensionGroupsDelete($request),
            default => $this->controller->extensionGroupsCreate($request),
        };
    }
}
