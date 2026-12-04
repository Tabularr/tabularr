<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Auth\ApiToken;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\V1\Controllers\TasksController;
use App\Web\Api\V1\Http\Cursor;
use App\Web\Api\V1\Resources\TaskResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonPointer;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `/api/v1/tasks` lists every task by key with the options a launch accepts, and every task
 * the registry holds answers the Task schema.
 */
final class TasksControllerTest extends TestCase
{
    use UsesScriptTaskDatabase;

    /** Every task in the catalog, paged to the end, matches the schema and comes in key order. */
    public function testEveryTaskPagesInKeyOrderAndMatchesTheSchema(): void
    {
        $keys = [];
        $cursor = null;
        do {
            $response = $this->controller()->list(new Request('GET', '/api/v1/tasks', ['limit' => '500'] + ($cursor === null ? [] : ['cursor' => $cursor])));
            OpenApiResponseValidator::assertMatches($response, '/tasks', 'GET');
            $body = $this->body($response);
            $keys = [...$keys, ...array_column(JsonPointer::rows($body, '/data'), 'key')];
            $cursor = JsonPointer::at($body, '/page/nextCursor');
        } while ($cursor !== null);

        $expected = array_map(static fn($definition): string => $definition->getKey(), array_filter((new TaskRegistry())->all(), static fn($definition): bool => $definition->startsFromAnotherApp()));
        sort($expected);
        self::assertSame($expected, $keys);
        self::assertNotContains(TaskKeys::of(MoveToTrash::class), $keys);
        self::assertContains(TaskKeys::scan('scan'), $keys);
    }

    /** A task only the app starts, such as Install Update, is not one of the API's. */
    public function testATaskTheApiDoesNotStartIsNotFound(): void
    {
        foreach ([TaskKeys::of(InstallUpdateSystemTask::class), TaskKeys::of(MoveToTrash::class)] as $key) {
            $response = $this->controller()->get(new Request('GET', '/api/v1/tasks/' . $key, [], [], [], ['key' => $key]));

            self::assertSame([404, 'not_found'], [$response->getStatusCode(), $this->body($response)['code']], $key);
            OpenApiResponseValidator::assertMatches($response, '/tasks/{key}', 'GET');
        }
    }

    /** A short page carries a cursor that resumes after its last key, and the total on request. */
    public function testAShortPageResumesAfterItsLastKey(): void
    {
        $first = $this->body($this->controller()->list(new Request('GET', '/api/v1/tasks', ['limit' => '2', 'includeTotal' => 'true'])));
        $lastKey = JsonPointer::string($first, '/data/1/key');
        $cursor = JsonPointer::string($first, '/page/nextCursor');

        self::assertSame($lastKey, Cursor::decode($cursor)['key'] ?? null);
        self::assertSame(count(array_filter((new TaskRegistry())->all(), static fn($definition): bool => $definition->startsFromAnotherApp())), JsonPointer::at($first, '/page/total'));
        $next = $this->body($this->controller()->list(new Request('GET', '/api/v1/tasks', ['limit' => '1', 'cursor' => $cursor])));
        self::assertGreaterThan(0, strcmp(JsonPointer::string($next, '/data/0/key'), $lastKey));
    }

    /** A task's options are the launch's, typed for a caller, with their defaults and choices. */
    public function testATaskListsTheOptionsALaunchAccepts(): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $response = $this->controller()->get(new Request('GET', '/api/v1/tasks/' . $key, [], [], [], ['key' => $key]));

        $task = JsonPointer::array($this->body($response), '/data');
        $options = array_column(JsonPointer::rows($task, '/options'), null, 'key');
        self::assertSame([$key, 'Add Release Group Tags', false], [$task['key'], $task['name'], $task['requiresPlan']]);
        self::assertSame(['string_list', 'dont-auto-tag'], [JsonPointer::at($options, '/release_groups/type'), JsonPointer::at($options, '/opt_out_tag/default')]);
        self::assertSame('boolean', JsonPointer::at($options, '/dry_run/type'));
        self::assertArrayNotHasKey('presets', $task);
        OpenApiResponseValidator::assertMatches($response, '/tasks/{key}', 'GET');
    }

    /**
     * A scan task lists its library scope but not `run_all`, which a launch sends as `runAll`.
     * The registry still declares it, so a saved preset or schedule that sets it keeps working.
     */
    public function testAScanTaskListsNoRunAllOption(): void
    {
        foreach (['scan', 'scan-and-update'] as $kind) {
            $key = TaskKeys::scan($kind);
            $response = $this->controller()->get(new Request('GET', '/api/v1/tasks/' . $key, [], [], [], ['key' => $key]));

            $keys = array_column(JsonPointer::rows(JsonPointer::array($this->body($response), '/data'), '/options'), 'key');
            self::assertSame([true, false], [in_array('library_ids', $keys, true), in_array('run_all', $keys, true)], $kind);
            self::assertArrayHasKey('run_all', (new TaskRegistry())->get($key)?->getDefaultOptions() ?? [], $kind);
            OpenApiResponseValidator::assertMatches($response, '/tasks/{key}', 'GET');
        }
    }

    /** `include=presets` embeds the task's own presets by uid and name. */
    public function testIncludePresetsEmbedsTheTasksPresets(): void
    {
        $key = TaskKeys::of(CleanSubtitleFiles::class);
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('listAll')->willReturn(Result::successWithArray([
            new TaskPreset(3, 'Strict', $key, null, [], '', '', null, null, null, 'uid-strict'),
            new TaskPreset(4, 'Netflix', TaskKeys::of(AddReleaseGroupTags::class), null, [], '', '', null, null, null, 'uid-netflix'),
        ]));

        $response = $this->controller(presets: $presets)->get(new Request('GET', '/api/v1/tasks/' . $key, ['include' => 'presets'], [], [], ['key' => $key]));

        self::assertSame([['uid' => 'uid-strict', 'name' => 'Strict']], JsonPointer::at($this->body($response), '/data/presets'));
        OpenApiResponseValidator::assertMatches($response, '/tasks/{key}', 'GET');
    }

    /** A task says whether the app ships it or a script in the tasks folder declares it. */
    public function testATaskCarriesItsSource(): void
    {
        $this->openScriptTaskDatabase();
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->switchOnScript('FindSampleFiles.php');
        $controller = $this->controller(registry: new TaskRegistry($this->scriptCatalog()));
        $builtIn = TaskKeys::of(AddReleaseGroupTags::class);

        $script = $controller->get(new Request('GET', '/api/v1/tasks/5d117bce', [], [], [], ['key' => '5d117bce']));
        $shipped = $controller->get(new Request('GET', '/api/v1/tasks/' . $builtIn, [], [], [], ['key' => $builtIn]));

        self::assertSame(['Find Sample Files', 'script'], [JsonPointer::at($this->body($script), '/data/name'), JsonPointer::at($this->body($script), '/data/source')]);
        self::assertSame('built_in', JsonPointer::at($this->body($shipped), '/data/source'));
        OpenApiResponseValidator::assertMatches($script, '/tasks/{key}', 'GET');
        OpenApiResponseValidator::assertMatches($shipped, '/tasks/{key}', 'GET');
        $this->closeScriptTaskDatabase();
    }

    public function testAnUnknownKeyIsNotFound(): void
    {
        $response = $this->controller()->get(new Request('GET', '/api/v1/tasks/ffffffff', [], [], [], ['key' => 'ffffffff']));

        self::assertSame([404, 'not_found'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/tasks/{key}', 'GET');
    }

    public function testAnUnknownIncludeIsRefused(): void
    {
        $response = $this->controller()->list(new Request('GET', '/api/v1/tasks', ['include' => 'jobs']));

        self::assertSame([400, 'include'], [$response->getStatusCode(), JsonPointer::at($this->body($response), '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($response, '/tasks', 'GET');
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function badQueries(): iterable
    {
        yield 'an unknown list parameter' => ['/tasks', ['name' => 'x'], 'name'];
        yield 'a cursor from another collection' => ['/tasks', ['cursor' => Cursor::encode(['id' => 9])], 'cursor'];
        yield 'an unknown item parameter' => ['/tasks/{key}', ['limit' => '5'], 'limit'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('badQueries')]
    public function testABadQueryNamesItsParameter(string $path, array $query, string $field): void
    {
        $key = TaskKeys::of(AddReleaseGroupTags::class);
        $response = $path === '/tasks'
            ? $this->controller()->list(new Request('GET', '/api/v1/tasks', $query))
            : $this->controller()->get(new Request('GET', '/api/v1/tasks/' . $key, $query, [], [], ['key' => $key]));

        self::assertSame([400, $field], [$response->getStatusCode(), JsonPointer::at($this->body($response), '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($response, $path, 'GET');
    }

    public function testATokenWithoutTasksReadIsForbidden(): void
    {
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturn(ApiAuthResult::forbidden(new ApiToken(5, 'Status', 'tbr_tasks', ['system:read'], null, null, '', ''), 'lacks tasks:read'));

        $response = $this->controller($guard)->list(new Request('GET', '/api/v1/tasks', [], ['Authorization' => 'Bearer tbr_tasks']));

        self::assertSame(403, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/tasks', 'GET');
    }

    private function controller(?ApiAuthGuard $guard = null, ?TaskPresetRepository $presets = null, ?TaskRegistry $registry = null): TasksController
    {
        if ($presets === null) {
            $presets = self::createStub(TaskPresetRepository::class);
            $presets->method('listAll')->willReturn(Result::successWithArray([]));
        }

        return new TasksController(
            new V1Auth($guard ?? self::createStub(ApiAuthGuard::class)),
            $registry ?? new TaskRegistry(),
            $presets,
            new TaskResource(new TaskDefinitionPresenter(RunOptionsFactory::with([]))),
            new ResultHandler(new SpyLogger()),
        );
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> */
        return $body;
    }
}
