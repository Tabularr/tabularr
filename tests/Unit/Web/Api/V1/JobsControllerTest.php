<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Auth\ApiToken;
use App\Config\Config;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\MoveToTrash;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Api\V1\Controllers\V1JobAnswer;
use App\Web\Api\V1\Controllers\V1TaskOptions;
use App\Web\Api\V1\Http\Cursor;
use App\Web\Api\V1\Idempotency\IdempotencyStore;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Api\V1\Resources\OptionKeys;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonPointer;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `/api/v1/jobs` lists, reads, launches, cancels and retries jobs through the task
 * lifecycle the UI uses, and every answer, refusals included, matches its schema.
 */
#[AllowMockObjectsWithoutExpectations]
final class JobsControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private TaskLifecycleService&\PHPUnit\Framework\MockObject\MockObject $lifecycle;
    private TaskJobRepository&\PHPUnit\Framework\MockObject\MockObject $jobs;
    private TaskPresetRepository&\PHPUnit\Framework\MockObject\Stub $presets;
    /** @var array<string, mixed>|null the input the last launch handed the lifecycle */
    private ?array $launched = null;

    protected function setUp(): void
    {
        $this->lifecycle = $this->createMock(TaskLifecycleService::class);
        $this->jobs = $this->createMock(TaskJobRepository::class);
        $this->presets = self::createStub(TaskPresetRepository::class);
        $this->presets->method('listAll')->willReturn(Result::successWithArray([
            new TaskPreset(3, 'Netflix', TaskKeys::of(AddReleaseGroupTags::class), null, [], '', '', null, null, null, 'uid-netflix'),
            new TaskPreset(4, 'Groups', TaskKeys::of(AddReleaseGroupTags::class), null, [], '', '', null, null, null, 'uid-groups'),
        ]));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function endpoints(): iterable
    {
        yield 'list' => ['list', 'GET', '/jobs', 'tasks:read'];
        yield 'get' => ['get', 'GET', '/jobs/{id}', 'tasks:read'];
        yield 'launch' => ['launch', 'POST', '/jobs', 'tasks:run'];
        yield 'cancel' => ['cancel', 'POST', '/jobs/{id}/cancel', 'tasks:run'];
        yield 'retry' => ['retry', 'POST', '/jobs/{id}/retry', 'tasks:run'];
    }

    /** Each endpoint asks the guard for its own scope, and a token without it is forbidden. */
    #[DataProvider('endpoints')]
    public function testEachEndpointAsksForItsScope(string $method, string $verb, string $path, string $scope): void
    {
        $asked = [];
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturnCallback(static function (Request $request, string $required) use (&$asked): ApiAuthResult {
            $asked[] = $required;
            return ApiAuthResult::forbidden(self::token(), 'lacks ' . $required);
        });
        $this->lifecycle->expects(self::never())->method(self::anything());

        $request = new Request($verb, '/api/v1/jobs/51', [], ['Authorization' => 'Bearer tbr_jobs'], [], ['id' => 51]);
        $response = $this->controller($guard)->{$method}($request);
        self::assertInstanceOf(Response::class, $response);

        self::assertSame([403, [$scope]], [$response->getStatusCode(), $asked]);
        OpenApiResponseValidator::assertMatches($response, $path, $verb);
    }

    /** The newest jobs come first, and the next page starts below the last id of this one. */
    public function testJobsPageNewestFirstByCursor(): void
    {
        $this->jobs->expects(self::exactly(2))->method('listBeforeId')
            ->willReturnCallback(static function (TaskHistoryFilter $filter, ?int $beforeId, int $limit): Result {
                self::assertSame([null, null, 3], [$filter->status, $filter->triggerSource, $limit]);
                return Result::successWithArray($beforeId === null ? [self::job(9), self::job(8), self::job(7)] : [self::job(6)]);
            });

        $first = $this->controller()->list(new Request('GET', '/api/v1/jobs', ['limit' => '2']));
        $page = $this->body($first)['page'];
        self::assertIsArray($page);
        self::assertSame([9, 8], array_column($this->data($first), 'id'));
        self::assertSame(8, Cursor::decode(JsonPointer::string($page, '/nextCursor'))['id'] ?? null);
        OpenApiResponseValidator::assertMatches($first, '/jobs', 'GET');

        $last = $this->controller()->list(new Request('GET', '/api/v1/jobs', ['limit' => '2', 'cursor' => $page['nextCursor']]));
        self::assertSame([[6], ['limit' => 2, 'nextCursor' => null]], [array_column($this->data($last), 'id'), $this->body($last)['page']]);
    }

    /** A filter reaches the repository as the history filter the dashboard uses, reviewed runs included. */
    /** The app's own sources are snake_case words in the API and kebab case where the app stores them. */
    public function testAnAppSourceFilterReachesTheRepositoryAsTheAppStoresIt(): void
    {
        $this->jobs->expects(self::exactly(2))->method('listBeforeId')
            ->willReturnCallback(static function (TaskHistoryFilter $filter): Result {
                self::assertContains($filter->triggerSource, ['search-bar', 'my_script']);

                return Result::successWithArray([self::job(9, ['origin' => 'search-bar', 'trigger_source' => 'search-bar'])]);
            });

        $answer = $this->controller()->list(new Request('GET', '/api/v1/jobs', ['triggerSource' => 'search_bar']));
        $this->controller()->list(new Request('GET', '/api/v1/jobs', ['triggerSource' => 'my_script']));

        self::assertSame(['search_bar', 'search_bar'], [JsonPointer::at($this->body($answer), '/data/0/origin'), JsonPointer::at($this->body($answer), '/data/0/triggerSource')]);
    }

    /** A job names each preset it ran with by its uid beside its name, and null for one deleted since. */
    public function testAJobNamesItsPresetsByUid(): void
    {
        $job = self::job(51, ['preset_names_json' => '["Netflix","Gone"]'])->withPresetUids(['uid-netflix', null]);
        $this->jobs->method('getById')->willReturn(Result::successWithObject($job));

        $response = $this->controller()->get(new Request('GET', '/api/v1/jobs/51', [], [], [], ['id' => 51]));

        self::assertSame([['Netflix', 'Gone'], ['uid-netflix', null]], [JsonPointer::at($this->body($response), '/data/presetNames'), JsonPointer::at($this->body($response), '/data/presetUids')]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}', 'GET');
    }

    public function testTheFiltersReachTheRepository(): void
    {
        $this->jobs->expects(self::once())->method('listBeforeId')
            ->with(new TaskHistoryFilter('failed', 'sonarr', showReviewed: true), null, 51)
            ->willReturn(Result::successWithArray([]));

        $response = $this->controller()->list(new Request('GET', '/api/v1/jobs', ['status' => 'failed', 'triggerSource' => 'sonarr']));

        self::assertSame([200, []], [$response->getStatusCode(), $this->data($response)]);
    }

    /** A total counts every job the same filter matches, not only the page. */
    public function testATotalCountsTheFilteredJobs(): void
    {
        $filter = new TaskHistoryFilter('failed', null, showReviewed: true);
        $this->jobs->method('listBeforeId')->willReturn(Result::successWithArray([self::job(9)]));
        $this->jobs->expects(self::once())->method('countHistory')->with($filter)->willReturn(Result::successWithInt(40));

        $response = $this->controller()->list(new Request('GET', '/api/v1/jobs', ['status' => 'failed', 'includeTotal' => 'true']));

        self::assertSame(['limit' => 50, 'nextCursor' => null, 'total' => 40], JsonPointer::at($this->body($response), '/page'));
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'GET');
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badListQueries(): iterable
    {
        yield 'unknown status' => [['status' => 'errors'], 'status'];
        yield 'a total that is not a boolean' => [['includeTotal' => 'maybe'], 'includeTotal'];
        yield 'a cursor without an id' => [['cursor' => Cursor::encode(['key' => 'x'])], 'cursor'];
        yield 'a limit over the cap' => [['limit' => '501'], 'limit'];
        yield 'an unknown parameter' => [['state' => 'failed'], 'state'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('badListQueries')]
    public function testABadListQueryNamesItsParameter(array $query, string $field): void
    {
        $this->jobs->expects(self::never())->method('listBeforeId');

        $response = $this->controller()->list(new Request('GET', '/api/v1/jobs', $query));

        self::assertSame([400, 'validation_failed', $field], [$response->getStatusCode(), JsonPointer::at($this->body($response), '/code'), JsonPointer::at($this->body($response), '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'GET');
    }

    public function testAJobIsReadByItsId(): void
    {
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51, ['options_json' => '{"dry_run":true}'])));

        $response = $this->controller()->get(new Request('GET', '/api/v1/jobs/51', [], [], [], ['id' => 51]));

        $job = JsonPointer::array($this->body($response), '/data');
        self::assertSame([51, 'completed', true, '2026-10-31T08:15:00Z', 'Add Release Group Tags'], [$job['id'], $job['status'], $job['dryRun'], $job['queuedAt'], $job['taskName']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}', 'GET');
    }

    /**
     * Every answer that shows a job reports a whole-scope run as `runAll` and keeps `run_all`
     * out of `options`. The origin answers beside the label.
     */
    public function testEveryJobAnswerReportsRunAllBesideTheTaskOptions(): void
    {
        $wholeScope = ['target_paths_json' => '[]', 'trigger_source' => 'manual', 'origin' => 'external', 'options_json' => '{"run_all":true,"skip_processed":false}'];
        $this->jobs->method('getById')->willReturnCallback(static fn(int $id): Result => Result::successWithObject(self::job($id, $wholeScope)));
        $this->jobs->method('listBeforeId')->willReturn(Result::successWithArray([self::job(52, $wholeScope), self::job(51, ['options_json' => '{"skip_processed":false}'])]));
        $this->lifecycle->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 51]));
        $this->lifecycle->expects(self::once())->method('retry')->with(51, 'external')->willReturn(Result::successWithArray(['job_id' => 52]));

        $answers = [
            'launch' => [$this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'runAll' => true, 'triggerSource' => 'manual'])), '/jobs', 'POST', '/data'],
            'list'   => [$this->controller()->list(new Request('GET', '/api/v1/jobs')), '/jobs', 'GET', '/data/0'],
            'get'    => [$this->controller()->get(new Request('GET', '/api/v1/jobs/51', [], [], [], ['id' => 51])), '/jobs/{id}', 'GET', '/data'],
            'retry'  => [$this->controller()->retry(new Request('POST', '/api/v1/jobs/51/retry', [], [], [], ['id' => 51])), '/jobs/{id}/retry', 'POST', '/data'],
        ];
        foreach ($answers as $name => [$response, $path, $verb, $pointer]) {
            $job = JsonPointer::array($this->body($response), $pointer);
            self::assertSame([true, ['skip_processed' => false], 'external', 'manual'], [$job['runAll'], $job['options'], $job['origin'], $job['triggerSource']], $name);
            OpenApiResponseValidator::assertMatches($response, $path, $verb);
        }
        $named = JsonPointer::array($this->body($answers['list'][0]), '/data/1');
        self::assertSame([false, ['skip_processed' => false]], [$named['runAll'], $named['options']]);
    }

    /**
     * Every answer that shows a job reports a scan's kind as `scanKind` and keeps `scan_gates`
     * out of `options`. Two kinds run under Library Scan's task, so the field tells them
     * apart, and a job that is not a scan answers null.
     */
    public function testEveryJobAnswerReportsAScansKindAsScanKind(): void
    {
        $scan = ['task_key' => TaskKeys::scan('scan'), 'options_json' => '{"scan_gates":"force-populate-mediainfo","library_ids":[2]}'];
        $this->jobs->method('getById')->willReturnCallback(static fn(int $id): Result => Result::successWithObject(self::job($id, $scan)));
        $this->jobs->method('listBeforeId')->willReturn(Result::successWithArray([self::job(52, $scan), self::job(51, ['options_json' => '{"skip_processed":false}'])]));
        $this->lifecycle->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 51]));
        $this->lifecycle->expects(self::once())->method('retry')->willReturn(Result::successWithArray(['job_id' => 52]));

        $answers = [
            'launch' => [$this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::scan('scan'), 'options' => ['library_ids' => ['anime']]])), '/jobs', 'POST', '/data'],
            'list'   => [$this->controller()->list(new Request('GET', '/api/v1/jobs')), '/jobs', 'GET', '/data/0'],
            'get'    => [$this->controller()->get(new Request('GET', '/api/v1/jobs/51', [], [], [], ['id' => 51])), '/jobs/{id}', 'GET', '/data'],
            'retry'  => [$this->controller()->retry(new Request('POST', '/api/v1/jobs/51/retry', [], [], [], ['id' => 51])), '/jobs/{id}/retry', 'POST', '/data'],
        ];
        foreach ($answers as $name => [$response, $path, $verb, $pointer]) {
            $job = JsonPointer::array($this->body($response), $pointer);
            self::assertSame(['force_populate_mediainfo', ['library_ids' => ['anime']]], [$job['scanKind'], $job['options']], $name);
            OpenApiResponseValidator::assertMatches($response, $path, $verb);
        }
        $named = JsonPointer::array($this->body($answers['list'][0]), '/data/1');
        self::assertSame([null, ['skip_processed' => false]], [$named['scanKind'], $named['options']]);
    }

    /**
     * A scan whose launch named no kind, as the Run Task panel launches one, answers the kind
     * its task runs, so `scanKind` is null only for a job that is not a scan.
     */
    public function testAScanWhoseLaunchNamedNoKindAnswersItsTasksKind(): void
    {
        $this->jobs->method('listBeforeId')->willReturn(Result::successWithArray([
            self::job(53, ['task_key' => TaskKeys::scan('scan-and-update'), 'options_json' => '{}']),
            self::job(52, ['task_key' => TaskKeys::scan('scan'), 'options_json' => '{"scan_gates":"force-populate-mediainfo"}']),
            self::job(51),
        ]));

        $response = $this->controller()->list(new Request('GET', '/api/v1/jobs'));

        self::assertSame(['scan_and_update', 'force_populate_mediainfo', null], array_column(JsonPointer::array($this->body($response), '/data'), 'scanKind'));
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'GET');
    }

    /** A job answers the dry run it carries out as `dryRunJobId`, and null when Run for real did not start it. */
    public function testAJobAnswersTheDryRunItCarriesOut(): void
    {
        $this->jobs->method('listBeforeId')->willReturn(Result::successWithArray([
            self::job(52, ['real_run_of_job_id' => 51, 'options_json' => '{"dry_run":false}']),
            self::job(51, ['options_json' => '{"dry_run":true}']),
        ]));

        $response = $this->controller()->list(new Request('GET', '/api/v1/jobs'));

        $jobs = JsonPointer::array($this->body($response), '/data');
        self::assertSame([[51, null], [false, true]], [array_column($jobs, 'dryRunJobId'), array_column($jobs, 'dryRun')]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'GET');
    }

    /**
     * An `options.run_all` or `options.scan_gates` is refused before anything is queued, and
     * the message says what to send instead: `runAll`, or the scan task that runs the kind.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('launchKeysInOptions')]
    public function testALaunchKeyInOptionsIsRefusedNamingWhatToSend(array $options, string $field, string $message): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::scan('scan'), 'options' => $options]));

        self::assertSame(
            [400, 'validation_failed', [['field' => $field, 'code' => 'unknown_field', 'message' => $message]]],
            [$response->getStatusCode(), $this->body($response)['code'], $this->body($response)['errors']],
        );
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function launchKeysInOptions(): iterable
    {
        yield 'run_all true' => [['run_all' => true], '/options/run_all', 'run_all is not an option of this launch. Send runAll true beside options to run the task over its whole scope.'];
        yield 'run_all false beside an option' => [['library_ids' => [2], 'run_all' => false], '/options/run_all', 'run_all is not an option of this launch. Send runAll true beside options to run the task over its whole scope.'];
        yield 'scan_gates' => [['scan_gates' => 'scan-and-update', 'library_ids' => [2]], '/options/scan_gates', 'scan_gates is not an option of this launch. A scan runs the kind its task names, so launch the scan task that runs it, such as Scan & Update.'];
    }

    /** A saved preset that sets run_all still gives a scan its scope, because the refusal reads only the call's own options. */
    public function testAScanPresetThatSetsRunAllStillLaunches(): void
    {
        $this->presets = self::createStub(TaskPresetRepository::class);
        $this->presets->method('listAll')->willReturn(Result::successWithArray([
            new TaskPreset(5, 'Every Library', TaskKeys::scan('scan'), null, ['run_all' => true], '', '', null, null, null, 'uid-every'),
        ]));
        $this->expectLaunch(Result::successWithArray(['job_id' => 54]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(54)));

        $response = $this->controller()->launch($this->launchRequest(['presetUids' => ['uid-every']]));

        self::assertSame([202, [5], false, []], [$response->getStatusCode(), $this->launched['preset_ids'] ?? null, $this->launched['run_all'] ?? null, $this->launched['options'] ?? null]);
    }

    public function testAnUnknownJobIsNotFound(): void
    {
        $this->jobs->method('getById')->willReturn(Result::fileNotFoundFailure('Task run not found: 404'));

        $response = $this->controller()->get(new Request('GET', '/api/v1/jobs/404', [], [], [], ['id' => 404]));

        self::assertSame([404, 'not_found'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}', 'GET');
    }

    /**
     * A launch answers 202 with the queued job and its Location. Naming paths declares that
     * the caller finished writing them, and the presets arrive as row ids in the order named.
     */
    public function testALaunchAnswersTheQueuedJob(): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 51, 'status' => 'queued']));
        $this->jobs->expects(self::once())->method('getById')->with(51)->willReturn(Result::successWithObject(self::job(51, ['status' => 'queued'])));

        $response = $this->controller()->launch($this->launchRequest([
            'presetUids'  => ['uid-groups', 'uid-netflix'],
            'targetPaths' => [' /media/Show/S01E01.mkv', '/media/Show/S01E01.mkv'],
            'options'     => ['skip_processed' => false],
        ]));

        self::assertSame([202, '/api/v1/jobs/51'], [$response->getStatusCode(), $response->getHeaders()['Location'] ?? null]);
        self::assertSame([
            'task_key'        => '',
            'preset_ids'      => [4, 3],
            'target_paths'    => ['/media/Show/S01E01.mkv'],
            'run_all'         => false,
            'options'         => ['skip_processed' => false],
            'trigger_source'  => 'external',
            'origin'          => 'external',
            'writer_handover' => true,
        ], $this->launched);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** A launch on a library whose first scan has not finished runs, with the warning beside the job. */
    public function testALaunchBeforeTheFirstScanCarriesItsWarning(): void
    {
        $warning = 'The first scan of Movies has not finished.';
        $this->expectLaunch(Result::successWithArray(['job_id' => 51, 'first_scan_warning' => $warning]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51)));

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'targetPaths' => ['/media/Movies/a.mkv']]));
        $body = json_decode($response->getBody(), true);

        self::assertSame(202, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame([$warning], $body['warnings'] ?? null);
        self::assertIsArray($body['data'] ?? null);
        self::assertSame(51, $body['data']['id'] ?? null);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /**
     * The route names the run's origin, and triggerSource only labels it. A call labeled as a
     * person, the command line or a schedule still starts an API run.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('triggerSourceLabels')]
    public function testTheRouteNamesTheOriginWhateverTheLabel(string $label): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 51]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51)));

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'runAll' => true, 'triggerSource' => $label]));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([$label, 'external'], [$this->launched['trigger_source'] ?? null, $this->launched['origin'] ?? null]);
    }

    /** @return array<string, array{string}> */
    public static function triggerSourceLabels(): array
    {
        $labels = ['manual', 'cli', 'search-bar', 'schedule-manual', 'scan-all', 'schedule', 'schedule-catchup', 'watch', 'auto', 'sonarr', 'script', 'external', 'cron'];

        return array_combine($labels, array_map(static fn(string $label): array => [$label], $labels));
    }

    /** A launch with runAll runs the task over its whole scope and vouches for no file. */
    public function testARunAllLaunchRunsTheWholeScopeAndDeclaresNoHandover(): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 51]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51)));

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'runAll' => true, 'triggerSource' => 'cron']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([[], true, false, 'cron', []], [$this->launched['target_paths'] ?? null, $this->launched['run_all'] ?? null, $this->launched['writer_handover'] ?? null, $this->launched['trigger_source'] ?? null, $this->launched['preset_ids'] ?? null]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /**
     * A launch of a task that needs a target, naming no path and no runAll, is refused before
     * anything is queued. The task may come from its key or from its presets.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('launchesWithNoScope')]
    public function testALaunchWithNoPathsAndNoRunAllIsRefused(array $body): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch($this->launchRequest($body));

        $message = 'Add Release Group Tags needs a target. Name its files and folders in targetPaths, or send runAll true to run it over its whole scope.';
        self::assertSame(
            [400, 'validation_failed', [['field' => '/targetPaths', 'code' => 'required', 'message' => $message]]],
            [$response->getStatusCode(), $this->body($response)['code'], $this->body($response)['errors']],
        );
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function launchesWithNoScope(): iterable
    {
        yield 'a task key' => [['taskKey' => TaskKeys::of(AddReleaseGroupTags::class)]];
        yield 'a task key and runAll false' => [['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'runAll' => false]];
        yield 'presets' => [['presetUids' => ['uid-netflix']]];
    }

    /** A task that finds its own work, such as a report, runs with no paths and no runAll. */
    public function testATaskThatNeedsNoTargetLaunchesWithNeither(): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 52]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(52)));

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(\App\Tasks\System\SyncTitleTagsSystemTask::class)]));

        self::assertSame([202, [], false], [$response->getStatusCode(), $this->launched['target_paths'] ?? null, $this->launched['run_all'] ?? null]);
    }

    /**
     * A Library Scan that names no path, no runAll and no library in its options has nothing
     * to scan, so it is refused before anything is queued, as a task that needs a target is.
     */
    public function testALibraryScanWithNoScopeIsRefusedBeforeItQueues(): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::scan('scan')]));

        $message = 'Library Scan needs a target. Name its files and folders in targetPaths, or send runAll true to run it over its whole scope.';
        self::assertSame(
            [400, 'validation_failed', [['field' => '/targetPaths', 'code' => 'required', 'message' => $message]]],
            [$response->getStatusCode(), $this->body($response)['code'], $this->body($response)['errors']],
        );
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** A Library Scan whose options name its libraries has its scope, and launches with no paths. */
    public function testALibraryScanWhoseOptionsNameItsLibrariesLaunches(): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 53]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(53)));

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::scan('scan'), 'options' => ['library_ids' => ['anime']]]));

        self::assertSame([202, [], false, ['library_ids' => ['2']]], [$response->getStatusCode(), $this->launched['target_paths'] ?? null, $this->launched['run_all'] ?? null, $this->launched['options'] ?? null]);
    }

    /** A job answers the libraries and connections its options name by key, and null for one removed since. */
    public function testAJobAnswersItsLibrariesByKey(): void
    {
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(53, [
            'task_key' => TaskKeys::scan('scan'),
            'options_json' => '{"library_ids":["2","9"]}',
        ])));

        $response = $this->controller()->get(new Request('GET', '/api/v1/jobs/53', [], [], [], ['id' => 53]));

        self::assertSame(['anime', null], JsonPointer::at($this->body($response), '/data/options/library_ids'));
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}', 'GET');
    }

    /** The token's own rules run first and the install's table second, so both dialects meet. */
    public function testTheCallersPathsAreTranslatedThroughItsTokenAndTheInstall(): void
    {
        $this->expectLaunch(Result::successWithArray(['job_id' => 51]));
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51)));
        $token = self::token(['tasks:run'], [['remote' => '/data/media', 'local' => 'Z:']]);
        $guard = self::createStub(ApiAuthGuard::class);
        $guard->method('authenticate')->willReturn(ApiAuthResult::success($token));

        $request = $this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'targetPaths' => ['/data/media/Movies/Movie.mkv']], ['Authorization' => 'Bearer tbr_jobs']);
        $response = $this->controller($guard, ['Z:' => '/srv/library/media'], ClientFilesystem::Windows)->launch($request);

        self::assertSame([202, ['/srv/library/media/Movies/Movie.mkv']], [$response->getStatusCode(), $this->launched['target_paths'] ?? null]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function badBodies(): iterable
    {
        yield 'an unknown field' => [['taskKey' => 'abcdef12', 'targetPath' => '/a'], 'validation_failed', '/targetPath'];
        yield 'no task' => [['targetPaths' => ['/a']], 'validation_failed', '/taskKey'];
        yield 'a task key that is a list' => [['taskKey' => ['abcdef12']], 'validation_failed', '/taskKey'];
        yield 'paths as one string' => [['taskKey' => 'abcdef12', 'targetPaths' => '/a'], 'validation_failed', '/targetPaths'];
        yield 'paths naming nothing' => [['taskKey' => 'abcdef12', 'targetPaths' => []], 'validation_failed', '/targetPaths'];
        yield 'blank paths' => [['taskKey' => 'abcdef12', 'targetPaths' => ['  ', '']], 'validation_failed', '/targetPaths'];
        yield 'an empty list beside runAll' => [['taskKey' => 'abcdef12', 'targetPaths' => [], 'runAll' => true], 'validation_failed', '/targetPaths'];
        yield 'runAll as text' => [['taskKey' => 'abcdef12', 'runAll' => 'true'], 'validation_failed', '/runAll'];
        yield 'runAll beside paths' => [['taskKey' => 'abcdef12', 'targetPaths' => ['/a'], 'runAll' => true], 'validation_failed', '/runAll'];
        yield 'options as a list' => [['taskKey' => 'abcdef12', 'options' => ['a', 'b']], 'validation_failed', '/options'];
        yield 'a trigger source that is a number' => [['taskKey' => '5184af5c', 'runAll' => true, 'triggerSource' => 7], 'validation_failed', '/triggerSource'];
        yield 'a trigger source over 64 characters' => [['taskKey' => '5184af5c', 'runAll' => true, 'triggerSource' => str_repeat('s', 65)], 'validation_failed', '/triggerSource'];
        yield 'a trigger source of two lines' => [['taskKey' => '5184af5c', 'runAll' => true, 'triggerSource' => "sonarr\nmanual"],'validation_failed', '/triggerSource'];
        yield 'a flag as text' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['dry_run' => 'y']], 'validation_failed', '/options/dry_run'];
        yield 'a flag as null' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['dry_run' => null]], 'validation_failed', '/options/dry_run'];
        yield 'a number as text' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['run_time_limit_seconds' => '1h']], 'validation_failed', '/options/run_time_limit_seconds'];
        yield 'a number below its minimum' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['delay_seconds' => -5]], 'validation_failed', '/options/delay_seconds'];
        yield 'a choice not offered' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['file_source' => 'nowhere']], 'validation_failed', '/options/file_source'];
        yield 'a list as text' => [['taskKey' => '5184af5c', 'runAll' => true, 'options' => ['streaming_platforms' => 'nf']], 'validation_failed', '/options/streaming_platforms'];
        yield 'a task only the app starts' => [['taskKey' => TaskKeys::of(InstallUpdateSystemTask::class)], 'validation_failed', '/taskKey'];
        yield 'a task with its own endpoint' => [['taskKey' => TaskKeys::of(MoveToTrash::class), 'targetPaths' => ['/media/Show/a.mkv']], 'validation_failed', '/taskKey'];
        yield 'a library key nothing has' => [['taskKey' => TaskKeys::scan('scan'), 'options' => ['library_ids' => ['nowhere']]], 'validation_failed', '/options/library_ids/0'];
        yield 'a library by its row number' => [['taskKey' => TaskKeys::scan('scan'), 'options' => ['library_ids' => [2]]], 'validation_failed', '/options/library_ids/0'];
        yield 'a connection key nothing has' => [['taskKey' => TaskKeys::of(\App\Tasks\System\SyncTitleTagsSystemTask::class), 'options' => ['connection_ids' => ['nowhere']]], 'validation_failed', '/options/connection_ids/0'];
        yield 'a task key no task has' => [['taskKey' => 'deadbeef', 'runAll' => true], 'validation_failed', '/taskKey'];
        yield 'a task handle' => [['taskKey' => 'add-release-group-tags', 'runAll' => true], 'validation_failed', '/taskKey'];
        yield 'preset uids as a string' => [['presetUids' => 'uid-netflix'], 'validation_failed', '/presetUids'];
        yield 'an unknown preset uid' => [['presetUids' => ['uid-netflix', 'uid-gone']], 'validation_failed', '/presetUids'];
    }

    /**
     * A body the launch cannot read is refused before any work starts, naming the field.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('badBodies')]
    public function testABadBodyIsRefusedNamingItsField(array $body, string $code, string $field): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch($this->launchRequest($body));

        $problem = $this->body($response);
        self::assertSame([400, $code, $field], [$response->getStatusCode(), $problem['code'], JsonPointer::at($problem, '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** @return iterable<string, array{Request}> */
    public static function bodiesThatAreNotObjects(): iterable
    {
        foreach (['JSON that does not decode' => '{"taskKey": "abcdef12",', 'a JSON array' => '["abcdef12"]'] as $label => $raw) {
            yield $label => [Request::fromInputs(
                ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/v1/jobs', 'CONTENT_TYPE' => 'application/json'],
                [],
                [],
                ['Content-Type' => 'application/json'],
                static fn(): string => $raw,
            )];
        }
    }

    /** A body that is not a JSON object is refused as such, rather than read as an empty launch. */
    #[DataProvider('bodiesThatAreNotObjects')]
    public function testABodyThatIsNotAnObjectIsABadRequest(Request $request): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch($request);

        self::assertSame([400, 'bad_request', 'The body is not a JSON object.'], [$response->getStatusCode(), $this->body($response)['code'], $this->body($response)['detail']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** An item read or an action refuses a query parameter it does not take, before any work. */
    public function testAnItemReadAndAnActionRefuseAnUnknownParameter(): void
    {
        $this->jobs->expects(self::never())->method('getById');
        $this->lifecycle->expects(self::never())->method('cancel');

        $read = $this->controller()->get(new Request('GET', '/api/v1/jobs/51', ['include' => 'files'], [], [], ['id' => 51]));
        $cancel = $this->controller()->cancel(new Request('POST', '/api/v1/jobs/51/cancel', ['force' => 'true'], [], [], ['id' => 51]));

        self::assertSame([400, 'include'], [$read->getStatusCode(), JsonPointer::at($this->body($read), '/errors/0/field')]);
        self::assertSame([400, 'force'], [$cancel->getStatusCode(), JsonPointer::at($this->body($cancel), '/errors/0/field')]);
        OpenApiResponseValidator::assertMatches($read, '/jobs/{id}', 'GET');
        OpenApiResponseValidator::assertMatches($cancel, '/jobs/{id}/cancel', 'POST');
    }

    /** A read the database fails is an internal error, as every v1 read answers it. */
    public function testAFailedReadIsAnInternalError(): void
    {
        $this->jobs->method('listBeforeId')->willReturn(Result::databaseFailure('The database is locked.'));
        $this->jobs->method('getById')->willReturn(Result::databaseFailure('The database is locked.'));

        $list = $this->controller()->list(new Request('GET', '/api/v1/jobs'));
        $item = $this->controller()->get(new Request('GET', '/api/v1/jobs/51', [], [], [], ['id' => 51]));

        self::assertSame([500, 'internal_error'], [$list->getStatusCode(), $this->body($list)['code']]);
        self::assertSame([500, 'internal_error'], [$item->getStatusCode(), $this->body($item)['code']]);
        OpenApiResponseValidator::assertMatches($list, '/jobs', 'GET');
        OpenApiResponseValidator::assertMatches($item, '/jobs/{id}', 'GET');
    }

    /** A body that is not JSON is refused, because a form post cannot say which fields it meant. */
    public function testAFormBodyIsRefused(): void
    {
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller()->launch(new Request('POST', '/api/v1/jobs', [], ['Content-Type' => 'application/x-www-form-urlencoded'], ['taskKey' => 'abcdef12']));

        self::assertSame([400, 'bad_request'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** @return iterable<string, array{Result<mixed>, int, string}> */
    public static function refusedLaunches(): iterable
    {
        yield 'already running' => [Result::noOp('Already running.'), 409, 'conflict'];
        yield 'outside the library' => [Result::invalidArgumentFailure('/elsewhere is not in your library.'), 400, 'task_launch_failed'];
    }

    /**
     * The launch's own refusal reaches the caller with its reason.
     *
     * @param Result<mixed> $launch
     */
    #[DataProvider('refusedLaunches')]
    public function testARefusedLaunchCarriesItsReason(Result $launch, int $status, string $code): void
    {
        $this->expectLaunch($launch);

        $response = $this->controller()->launch($this->launchRequest(['taskKey' => TaskKeys::of(AddReleaseGroupTags::class), 'runAll' => true]));

        self::assertSame([$status, $code, $launch->getMessage()], [$response->getStatusCode(), $this->body($response)['code'], $this->body($response)['detail']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs', 'POST');
    }

    /** A cancel answers the job as it stands once the request is made. */
    public function testACancelAnswersTheJobAfterTheRequest(): void
    {
        $this->jobs->method('getById')->willReturnOnConsecutiveCalls(
            Result::successWithObject(self::job(51, ['status' => 'running'])),
            Result::successWithObject(self::job(51, ['status' => 'cancel_requested', 'cancel_requested_at' => '2026-10-31 08:20:00'])),
        );
        $this->lifecycle->expects(self::once())->method('cancel')->with(51)->willReturn(Result::successWithArray(['status' => 'cancel_requested']));

        $response = $this->controller()->cancel(new Request('POST', '/api/v1/jobs/51/cancel', [], [], [], ['id' => 51]));

        $job = JsonPointer::array($this->body($response), '/data');
        self::assertSame([200, 'cancel_requested', '2026-10-31T08:20:00Z'], [$response->getStatusCode(), $job['status'], $job['cancelRequestedAt']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/cancel', 'POST');
    }

    public function testACancelThatFailsIsAnInternalError(): void
    {
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51, ['status' => 'running'])));
        $this->lifecycle->method('cancel')->willReturn(Result::databaseFailure('The database is locked.'));

        $response = $this->controller()->cancel(new Request('POST', '/api/v1/jobs/51/cancel', [], [], [], ['id' => 51]));

        self::assertSame([500, 'internal_error'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/cancel', 'POST');
    }

    /** A run of a task the API does not start is not stopped through it either, whatever state the run is in. */
    #[DataProvider('statesOfARun')]
    public function testACancelOfATaskTheApiDoesNotStartIsAConflict(string $status): void
    {
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51, ['task_key' => TaskKeys::of(MoveToTrash::class), 'status' => $status])));
        $this->lifecycle->expects(self::never())->method('cancel');

        $response = $this->controller()->cancel(new Request('POST', '/api/v1/jobs/51/cancel', [], [], [], ['id' => 51]));

        self::assertSame([409, 'conflict'], [$response->getStatusCode(), $this->body($response)['code']]);
        self::assertStringContainsString('The API does not stop Move to Trash', JsonPointer::string($this->body($response), '/detail'));
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/cancel', 'POST');
    }

    /** @return iterable<string, array{string}> */
    public static function statesOfARun(): iterable
    {
        yield 'queued' => ['queued'];
        yield 'running' => ['running'];
        yield 'completed' => ['completed'];
    }

    /** A retry answers the new job, and its Location names it. It is an API call's run, as a launch is. */
    public function testARetryAnswersTheNewJob(): void
    {
        $this->jobs->method('getById')->willReturnCallback(static fn(int $id): Result => Result::successWithObject(self::job($id, ['retry_of_job_id' => $id === 52 ? 51 : null])));
        $this->lifecycle->expects(self::once())->method('retry')->with(51, 'external')->willReturn(Result::successWithArray(['job_id' => 52]));

        $response = $this->controller()->retry(new Request('POST', '/api/v1/jobs/51/retry', [], [], [], ['id' => 51]));

        self::assertSame([202, '/api/v1/jobs/52', 51], [$response->getStatusCode(), $response->getHeaders()['Location'] ?? null, JsonPointer::at($this->body($response), '/data/retryOfJobId')]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/retry', 'POST');
    }

    /** A run of a task the API does not start is not retried through it, such as a trash a library:write call queued. */
    public function testARetryOfATaskTheApiDoesNotStartIsAConflict(): void
    {
        $this->jobs->method('getById')->willReturn(Result::successWithObject(self::job(51, ['task_key' => TaskKeys::of(MoveToTrash::class)])));
        $this->lifecycle->expects(self::never())->method('retry');

        $response = $this->controller()->retry(new Request('POST', '/api/v1/jobs/51/retry', [], [], [], ['id' => 51]));

        self::assertSame([409, 'conflict'], [$response->getStatusCode(), $this->body($response)['code']]);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/retry', 'POST');
    }

    public function testARetryOfAnUnknownJobIsNotFound(): void
    {
        $this->jobs->method('getById')->willReturn(Result::fileNotFoundFailure('Task run not found: 9'));
        $this->lifecycle->expects(self::never())->method('retry');

        $response = $this->controller()->retry(new Request('POST', '/api/v1/jobs/9/retry', [], [], [], ['id' => 9]));

        self::assertSame(404, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/retry', 'POST');
    }

    /** @param Result<mixed> $result */
    private function expectLaunch(Result $result): void
    {
        $this->lifecycle->expects(self::once())->method('launch')->willReturnCallback(function (array $input) use ($result): Result {
            /** @var array<string, mixed> $input */
            $this->launched = $input;
            return $result;
        });
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function launchRequest(array $body, array $headers = []): Request
    {
        return new Request('POST', '/api/v1/jobs', [], ['Content-Type' => 'application/json', 'Host' => ' app.invalid '] + $headers, $body);
    }

    /** @param array<string, string> $mounts */
    private function controller(?ApiAuthGuard $guard = null, array $mounts = [], ClientFilesystem $filesystem = ClientFilesystem::Posix): JobsController
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($mounts, $filesystem));

        return new JobsController(
            new V1Auth($guard ?? self::createStub(ApiAuthGuard::class)),
            new IdempotentRequests(self::createStub(IdempotencyStore::class), new ResultHandler($logger)),
            $this->jobs,
            $this->lifecycle,
            $this->presets,
            new TaskRegistry(),
            new V1TaskOptions(new LaunchOptionSanitizer($logger), new TaskPresetOptionsValidator(), $this->optionKeys()),
            new CallerPathTranslator(new MountMapResolver($config, $logger), new \App\Core\Utils\ResultHandler($logger)),
            new JobResource(new TaskRegistry(), $this->optionKeys()),
            new V1JobAnswer($this->jobs, new JobResource(new TaskRegistry(), $this->optionKeys()), new ResultHandler($logger), $logger),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** Keys for a library `anime` of row 2 and a connection `sonarr_main` of row 4. */
    private function optionKeys(): OptionKeys
    {
        $directory = self::createStub(ReferenceDirectory::class);
        $directory->method('index')->willReturn(Result::successWithObject(ReferenceIndex::of([
            RowReference::Library->value => [['id' => 2, 'key' => 'anime', 'name' => 'Anime', 'type' => '']],
            RowReference::Connection->value => [['id' => 4, 'key' => 'sonarr_main', 'name' => 'Sonarr', 'type' => 'sonarr']],
        ])));

        return new OptionKeys($directory, new TaskRegistry(), new ResultHandler(new SpyLogger()));
    }

    /**
     * @param list<string> $scopes
     * @param list<array{remote: string, local: string}> $pathMappings
     */
    private static function token(array $scopes = ['tasks:read'], array $pathMappings = []): ApiToken
    {
        return new ApiToken(5, 'Script', 'tbr_jobs', $scopes, null, null, '', '', $pathMappings);
    }

    /** @param array<string, mixed> $row */
    private static function job(int $id, array $row = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($row + [
            'id'                => $id,
            'task_key'          => TaskKeys::of(AddReleaseGroupTags::class),
            'status'            => 'completed',
            'percent'           => 100,
            'target_paths_json' => '["/media/Show"]',
            'trigger_source'    => 'external',
            'queued_at'         => '2026-10-31 08:15:00',
            'created_at'        => '2026-10-31 08:15:00',
            'updated_at'        => '2026-10-31 08:16:00',
        ]));
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        /** @var array<string, mixed> */
        return $body;
    }

    /** @return list<array<string, mixed>> */
    private function data(Response $response): array
    {
        $data = $this->body($response)['data'] ?? null;
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> */
        return $data;
    }
}
