<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Auth\ApiToken;
use App\Config\Model\MountMap;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRefusalCause;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTargetFile;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\ApiAuthResult;
use App\Web\Api\CallerPathTranslator;
use App\Web\Controllers\TriggerHookController;
use App\Web\Http\Request;
use App\Web\Http\RequestBody;
use App\Web\Http\Response;
use App\Web\Setup\AddressCheckCode;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Json\JsonPointer;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The trigger hook at `/hooks/triggers/{id}`, with each source's request read by its own
 * adapter and every resolved request leaving one receipt.
 */
#[AllowMockObjectsWithoutExpectations]
final class TriggerHookControllerTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;
    use \Tests\Support\ProvidesDefaultExtensionGroups;
    /** The uid every test trigger's URL names. */
    private const string UID = '7a1b2c3d4e5f60718293a4b5c6d7e8f9';

    /** @var ApiAuthGuard&Stub */
    private ApiAuthGuard $guard;
    /** @var TaskLifecycleService&\PHPUnit\Framework\MockObject\MockObject */
    private TaskLifecycleService $lifecycle;
    private TriggerHookController $controller;
    private \Tests\Support\Logging\SpyLogger $logger;
    private TaskPresetRepository&Stub $presets;
    private \App\Tasks\System\CleanUpAfterUpgradesLauncher&\PHPUnit\Framework\MockObject\MockObject $upgradeLauncher;
    /** @var list<array{type: string, message: string}> events the adapter recorded */
    private array $recordedEvents = [];
    /** @var list<array{trigger: int, outcome: string, event: ?string, paths: int, reason: ?string, job: ?int}> receipts the endpoint wrote */
    private array $receipts = [];

    /** @var list<array{int, string}> trigger id and reason of each refusal the endpoint stored */
    private array $refusals = [];
    /** @var list<string> each refusal the endpoint counted or accepted call it noted, as trigger id and cause */
    private array $runs = [];
    /** The trigger the next request resolves to. */
    private ?Trigger $trigger = null;
    /** @var TriggerRepository&Stub */
    private TriggerRepository $triggers;
    private \App\MediaManager\OwedReadReopener&\PHPUnit\Framework\MockObject\MockObject $reopener;
    /** The `tasks.default_check_file_use` setting the rescan launcher reads. */
    private bool $checkFileUse = false;
    /** The rescan holds the rescan launcher reads, built on first use. */
    private ?\Tests\Support\Tasks\RescanHoldsFactory $rescanHolds = null;
    private AddressCheckCode $checkCode;
    /** @var list<string> the subtitle paths the hook reported to New Subtitles */
    private array $reported = [];

    /** @var list<int> the media files the hook asked a check against the speech for */
    private array $speechAsked = [];

    protected function setUp(): void
    {
        $this->logger = new \Tests\Support\Logging\SpyLogger();
        $this->guard = self::createStub(ApiAuthGuard::class);
        $this->lifecycle = $this->createMock(TaskLifecycleService::class);
        $this->presets = self::createStub(TaskPresetRepository::class);
        $this->upgradeLauncher = $this->createMock(\App\Tasks\System\CleanUpAfterUpgradesLauncher::class);
        $this->triggers = self::createStub(TriggerRepository::class);
        $this->reopener = $this->createMock(\App\MediaManager\OwedReadReopener::class);
        $this->triggers->method('getById')->willReturnCallback(
            fn(int $id): Result => $this->trigger !== null && $this->trigger->id === $id
                ? Result::successWithObject($this->trigger)
                : Result::fileNotFoundFailure('Trigger not found: ' . $id),
        );
        $this->triggers->method('getByUid')->willReturnCallback(
            fn(string $uid): Result => $this->trigger !== null && $this->trigger->uid === $uid
                ? Result::successWithObject($this->trigger)
                : Result::fileNotFoundFailure('Trigger not found: ' . $uid),
        );
        $this->triggers->method('getByRetiredHookPath')->willReturnCallback(
            fn(string $path): Result => $this->trigger !== null && $this->trigger->retiredHookPath === $path
                ? Result::successWithObject($this->trigger)
                : Result::fileNotFoundFailure('No trigger answered at ' . $path),
        );

        $this->checkCode = new AddressCheckCode(sys_get_temp_dir() . '/tabularr-check-' . bin2hex(random_bytes(6)) . '.key');
        $this->controller = new TriggerHookController(
            $this->guard,
            $this->lifecycle,
            new TaskRegistry(),
            $this->presets,
            new ResultHandler($this->logger),
            // A real resolver over an empty mount map. This suite is about the adapter,
            // not path translation, so nothing must be rewritten under it.
            new CallerPathTranslator(new MountMapResolver($this->emptyMountMapConfig(), $this->logger), new \App\Core\Utils\ResultHandler($this->logger)),
            $this->logger,
            $this->spyRecorder(),
            \Tests\Support\Connections\WebhookReadersFactory::create(),
            $this->upgradeLauncher,
            $this->triggers,
            $this->spyReceipts(),
            $this->targetFile(),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $this->reopener,
            $this->rescanLauncher(),
            $this->checkCode,
            \Tests\Support\Web\TriggerCallerReaderFactory::create(self::createStub(\App\Config\Config::class)),
            $this->bazarrArrivals(),
            $this->newSubtitles(),
        );
    }

    /** The real rescan launcher over a task handler it never calls, reading this suite's setting. */
    private function rescanLauncher(): \App\Tasks\System\MediaManagerRescanLauncher
    {
        $config = self::createStub(\App\Config\Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'tasks.default_check_file_use' && $this->checkFileUse);

        return new \App\Tasks\System\MediaManagerRescanLauncher(
            self::createStub(\App\Tasks\Execution\TaskHandler::class),
            new TaskRegistry(),
            new \App\Library\FileUse\FileUseInspector([]),
            $config,
            $this->logger,
            ($this->rescanHolds ??= new \Tests\Support\Tasks\RescanHoldsFactory())->repository,
            new ResultHandler($this->logger),
        );
    }

    /** The real file chooser over the real task catalog and this suite's preset double. */
    private function targetFile(): TriggerTargetFile
    {
        return new TriggerTargetFile(new TaskRegistry(), $this->presets, RunOptionsFactory::with([]), $this->extensionGroups(), new ResultHandler($this->logger));
    }

    /** Captures the receipts the endpoint writes, so each outcome can be counted. */
    private function spyReceipts(): TriggerReceiptRepository
    {
        $this->receipts = [];
        $receipts = self::createStub(TriggerReceiptRepository::class);
        $receipts->method('record')->willReturnCallback(
            function (int $triggerId, TriggerOutcome $outcome, ?string $event, int $pathCount, ?string $reason = null, ?int $jobId = null): Result {
                $this->receipts[] = ['trigger' => $triggerId, 'outcome' => $outcome->value, 'event' => $event, 'paths' => $pathCount, 'reason' => $reason, 'job' => $jobId];
                return Result::successWithInt(0);
            },
        );
        $receipts->method('recordRefusal')->willReturnCallback(
            function (int $triggerId, string $reason, TriggerRefusalCause $cause): Result {
                $this->refusals[] = [$triggerId, $reason];
                $this->runs[] = $triggerId . ':' . $cause->value;
                return Result::successWithInt(1);
            },
        );
        $receipts->method('countRefusal')->willReturnCallback(
            function (int $triggerId, TriggerRefusalCause $cause): Result {
                $this->runs[] = $triggerId . ':' . $cause->value;
                return Result::successWithInt(1);
            },
        );
        $receipts->method('recordAccepted')->willReturnCallback(
            function (int $triggerId): Result {
                $this->runs[] = $triggerId . ':accepted';
                return Result::successWithInt(1);
            },
        );

        return $receipts;
    }

    /**
     * A trigger bound to the token {@see allowAuth()} presents.
     *
     * @param list<int> $presetIds
     */
    private function trigger(string $source, string $taskKey, array $presetIds = [], bool $enabled = true, ?int $tokenId = 1): Trigger
    {
        return $this->trigger = new Trigger(7, 'Sonarr imports', $source, $taskKey, $tokenId, $enabled, $presetIds, '', '', uid: self::UID);
    }

    /** The `detail` of a problem answer. */
    private function detailOf(Response $response): mixed
    {
        $body = json_decode($response->getBody(), true);

        return is_array($body) ? ($body['detail'] ?? null) : null;
    }

    /** @return list<string> the outcome of every receipt written, in order */
    private function outcomes(): array
    {
        return array_column($this->receipts, 'outcome');
    }

    /** Captures what the adapter recorded, so a no-op webhook can be shown to record nothing. */
    private function spyRecorder(): \App\Core\Events\EventRecorder
    {
        $this->recordedEvents = [];
        $recorder = self::createStub(\App\Core\Events\EventRecorder::class);
        $recorder->method('record')->willReturnCallback(
            function (\App\Core\Events\EventType $type, string $message): void {
                $this->recordedEvents[] = ['type' => $type->value, 'message' => $message];
            },
        );

        return $recorder;
    }

    /** Config whose mount map is empty, so mapClientToServer() is an identity. */
    private function emptyMountMapConfig(): \App\Config\Config
    {
        $config = self::createStub(\App\Config\Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return $config;
    }

    /** @param list<array{remote: string, local: string}> $pathMappings */
    private function allowAuth(array $pathMappings = []): void
    {
        $token = new ApiToken(1, 'Sonarr', 'tbr_x_full', ['triggers:fire'], null, null, '', '', $pathMappings);
        $this->guard->method('authenticate')->willReturn(ApiAuthResult::success($token));
    }

    /** Replacement facts use the authenticated caller's translation before reaching the queue. */
    public function testAnUpgradeQueuesTranslatedReplacementFactsAndKeepsItsResponse(): void
    {
        $this->allowAuth([['remote' => '/remote', 'local' => '/local']]);
        $this->upgradeLauncher->expects(self::once())->method('queue')->with([[
            'type' => 'sonarr', 'file' => '/local/Show/old.mkv', 'title' => '/local/Show', 'upgrade' => '/local/Show/new.mkv', 'id' => '',
        ]])->willReturn(Result::successWithArray(['job_id' => 41]));
        $this->lifecycle->expects(self::once())->method('launch')->willReturnCallback(static function (array $input): Result {
            self::assertSame(['/local/Show/new.mkv'], $input['target_paths']);
            self::assertTrue($input['writer_handover']);
            return Result::successWithArray(['job_id' => 42]);
        });
        $response = $this->controller->fire($this->request([
            'eventType' => 'Download', 'isUpgrade' => true,
            'series' => ['path' => '/remote/Show'], 'episodeFile' => ['path' => '/remote/Show/new.mkv'],
            'deletedFiles' => [['path' => '/remote/Show/old.mkv']],
        ], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));
        self::assertSame(202, $response->getStatusCode());
        self::assertStringContainsString('42', $response->getBody());
    }

    public function testANonUpgradeDoesNotQueueReplacementCleanup(): void
    {
        $this->allowAuth();
        $this->upgradeLauncher->expects(self::never())->method('queue');
        $this->lifecycle->expects(self::once())->method('launch')->willReturn(Result::successWithArray(['job_id' => 42]));
        $response = $this->controller->fire($this->request([
            'eventType' => 'Download', 'isUpgrade' => false,
            'series' => ['path' => '/Show'], 'episodeFile' => ['path' => '/Show/new.mkv'],
            'deletedFiles' => [['path' => '/Show/old.mkv']],
        ], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));
        self::assertSame(202, $response->getStatusCode());
    }


    /** A guard that refuses, whose refusal the controller answers as problem details. */
    private function refuseAuth(ApiAuthResult $result): void
    {
        $this->guard->method('authenticate')->willReturn($result);
    }

    /**
     * A media manager's POST to trigger 7. A `task_key` and `preset_ids` in `$query` become
     * the trigger's own, which is where the endpoint reads them.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function request(array $body, array $query = [], string $arr = 'sonarr'): Request
    {
        $taskKey = is_string($query['task_key'] ?? null) ? $query['task_key'] : '';
        $presetIds = array_values(array_map(Cast::toInt(...), is_array($query['preset_ids'] ?? null) ? $query['preset_ids'] : []));
        unset($query['task_key'], $query['preset_ids']);
        $this->trigger($arr, $taskKey, $presetIds);

        return new Request('POST', '/hooks/triggers/' . self::UID, $query, [], $body, ['uid' => self::UID]);
    }

    /** @param array<string, mixed> $query */
    private function bazarrRequest(array $query = [], string $taskKey = '', string $presetId = ''): Request
    {
        $this->trigger(Trigger::SOURCE_BAZARR, $taskKey, $presetId !== '' ? [(int) $presetId] : []);

        return new Request('GET', '/hooks/triggers/' . self::UID, $query, [], [], ['uid' => self::UID]);
    }

    public function testUnauthenticatedReturns401(): void
    {
        $refusal = ApiAuthResult::unauthenticated('no token');
        $this->guard->method('authenticate')->willReturn($refusal);
        $this->refuseAuth($refusal);

        $response = $this->controller->fire($this->request(['eventType' => 'Download']));
        $this->assertSame(401, $response->getStatusCode());
    }

    /**
     * A trigger whose source no installed connection type reads, such as one saved while a
     * module was installed, is refused rather than answering the benign 200 a real event
     * with no path gets. Otherwise its app's connection test would pass and launch nothing.
     */
    public function testATriggerWhoseSourceHasNoReaderIsRejectedAndLaunchesNothing(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');

        $download = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
            'unserved',
        ));
        $test = $this->controller->fire($this->request(['eventType' => 'Test'], [], 'unserved'));

        self::assertSame(400, $download->getStatusCode());
        self::assertSame(400, $test->getStatusCode());
        self::assertStringContainsString('bad_request', $download->getBody());
        self::assertSame(['webhook.rejected', 'webhook.rejected'], array_column($this->recordedEvents, 'type'));
        self::assertSame(['rejected', 'rejected'], $this->outcomes());
    }

    /** An unauthenticated request is answered the same whether its uid names a trigger, so it maps nothing. */
    public function testAnUnauthenticatedRequestLearnsNothingOfTheTrigger(): void
    {
        $refusal = ApiAuthResult::unauthenticated('no token');
        $this->guard->method('authenticate')->willReturn($refusal);
        $this->refuseAuth($refusal);
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class));

        $known = $this->controller->fire($this->request(['eventType' => 'Download']));
        $other = str_repeat('0', 32);
        $unknown = $this->controller->fire(new Request('POST', '/hooks/triggers/' . $other, [], [], ['eventType' => 'Download'], ['uid' => $other]));

        self::assertSame([401, 401], [$known->getStatusCode(), $unknown->getStatusCode()]);
        self::assertSame(
            $this->detailOf($known),
            $this->detailOf($unknown),
        );
        self::assertSame([], $this->receipts);
    }

    /**
     * A request the token check refuses is stored as its trigger's refusal, with the reason,
     * so the Triggers page shows a sender whose token is gone. It writes no receipt.
     */
    public function testARefusedTokenIsStoredAsTheTriggersRefusal(): void
    {
        $this->refuseAuth(ApiAuthResult::unauthenticated(ApiAuthGuard::INVALID_TOKEN));

        $response = $this->controller->fire($this->request(['eventType' => 'Download']));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([[7, 'The API token is invalid, revoked, or expired.']], $this->refusals);
        self::assertSame([], $this->receipts);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusalCauses(): iterable
    {
        yield 'no token' => [ApiAuthGuard::MISSING_TOKEN, '7:no_token'];
        yield 'a token in the URL' => [ApiAuthGuard::QUERY_TOKEN, '7:url_token'];
        yield 'a wrong token' => [ApiAuthGuard::INVALID_TOKEN, '7:bad_token'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusalCauses')]
    public function testARefusedRequestIsStoredWithItsCause(string $error, string $run): void
    {
        $this->refuseAuth(ApiAuthResult::unauthenticated($error));
        $this->controller->fire($this->request(['eventType' => 'Download']));

        self::assertSame([$run], $this->runs);
    }

    /**
     * A refused call tells the guard whether its trigger address names a trigger of this
     * Tabularr, so the lock warning can say that a program still calls a trigger of an
     * earlier installation.
     */
    public function testARefusedCallSaysWhetherItsTriggerAddressNamesATrigger(): void
    {
        $subjects = [];
        $this->guard->method('authenticate')->willReturnCallback(
            function (Request $request, string $scope, bool $basic, ?\Closure $subject) use (&$subjects): ApiAuthResult {
                $subjects[] = $subject !== null ? $subject() : null;

                return ApiAuthResult::unauthenticated(ApiAuthGuard::INVALID_TOKEN);
            },
        );
        $this->controller->fire($this->request(['eventType' => 'Download']));
        $other = str_repeat('0', 32);
        $this->controller->fire(new Request('POST', '/hooks/triggers/' . $other, [], [], ['eventType' => 'Download'], ['uid' => $other]));

        self::assertSame([\App\Auth\ApiCallSubject::Trigger, \App\Auth\ApiCallSubject::UnknownTrigger], $subjects);
    }

    /** A throttled request writes nothing, so the throttle costs no database work. */
    public function testAThrottledRequestStoresNoRefusal(): void
    {
        $this->refuseAuth(ApiAuthResult::throttled('Too many failed tokens.', 30));

        $response = $this->controller->fire($this->request(['eventType' => 'Download']));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame([], $this->refusals);
        self::assertSame([], $this->runs);
    }

    /** A `?rename=` on the URL no longer reaches the run. The trigger's presets are its only options. */
    public function testTheTriggersPresetsAreItsOnlyOptions(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(fn(array $input): bool => $input['options'] === []
                && $input['preset_ids'] === [7]
                && $input['trigger_source'] === 'sonarr'))
            ->willReturn(Result::successWithArray(['job_id' => 9]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class), 'preset_ids' => ['7'], 'rename' => '0'],
        ));

        self::assertSame(202, $response->getStatusCode());
    }

    public function testTestEventSucceedsWithoutLaunching(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');

        $response = $this->controller->fire($this->request(['eventType' => 'Test'], ['task_key' => TaskKeys::of(CleanSubtitleFiles::class)]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('reachable', $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidTestSelections')]
    public function testConnectionTestRejectsMissingOrUnknownTask(string $arr, string $taskKey): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $response = $this->controller->fire($this->request(
            ['eventType' => 'Test'],
            ['task_key' => $taskKey],
            $arr,
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('validation_failed', $response->getBody());
        self::assertCount(1, $this->recordedEvents);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidTestSelections(): array
    {
        return [
            'Sonarr missing' => ['sonarr', ''],
            'Sonarr unknown' => ['sonarr', 'deleted-task'],
            'Radarr missing' => ['radarr', ''],
            'Radarr unknown' => ['radarr', 'deleted-task'],
        ];
    }

    public function testConnectionTestRejectsMissingPreset(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->presets->method('getByIdsOrdered')->willReturn(Result::fileNotFoundFailure('Preset not found: 99'));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Test'],
            ['preset_ids' => ['99']],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Preset not found', $response->getBody());
    }

    public function testConnectionTestAcceptsValidPresetWithoutLaunching(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $preset = self::assertSucceeded(\App\Tasks\Execution\Models\TaskPreset::fromRow(['id' => 7, 'task_key' => TaskKeys::of(AddReleaseGroupTags::class), 'options_json' => '{"release_groups":["Netflix"]}']));
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([$preset]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Test'],
            ['preset_ids' => ['7']],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->recordedEvents);
    }

    public function testConnectionTestRejectsPresetWhoseTaskWasRemoved(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $preset = self::assertSucceeded(\App\Tasks\Execution\Models\TaskPreset::fromRow(['id' => 7, 'task_key' => 'deleted-task']));
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([$preset]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Test'],
            ['preset_ids' => ['7']],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Unknown task key', $response->getBody());
    }

    public function testNoFilePathIsBenignNoOp(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download'], // no episodeFile
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));
        // 200 so Sonarr doesn't mark the connection failed / retry-storm.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('ignored', $response->getBody());
    }

    /** A body the app does not read is answered 413 and never taken for a payload that names no file. */
    public function testABodyThatIsNotReadIsRejectedAndLaunchesNothing(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], RequestBody::oversized(), ['uid' => self::UID]));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('content_too_large', $response->getBody());
        self::assertSame(['rejected'], $this->outcomes());
        self::assertStringContainsString('its body could not be read', $this->recordedEvents[0]['message']);
    }

    public function testMalformedPayloadRemainsVisibleAsOneRejectedWebhook(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');

        $response = $this->controller->fire($this->request(
            [],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        self::assertSame(200, $response->getStatusCode(), 'The adapter stays retry-safe for Sonarr.');
        self::assertCount(1, $this->recordedEvents);
        self::assertSame('webhook.rejected', $this->recordedEvents[0]['type']);
        self::assertStringContainsString('did not identify an event or file', $this->recordedEvents[0]['message']);
    }

    public function testSonarrImportLaunchesTaskWithEpisodeFilePath(): void
    {
        $this->allowAuth();
        $this->reopener->expects(self::once())->method('reopenTitlesOf')->with(['/media/Series/Show/S01E01.mkv']);
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(function (array $input): bool {
                return $input['task_key'] === TaskKeys::of(AddReleaseGroupTags::class)
                    && $input['target_paths'] === ['/media/Series/Show/S01E01.mkv']
                    && $input['trigger_source'] === 'sonarr';
            }))
            ->willReturn(Result::successWithArray(['job_id' => 42, 'status' => 'queued']));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/Series/Show/S01E01.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));
        $this->assertSame(202, $response->getStatusCode());
        $this->assertStringContainsString('42', $response->getBody());
    }

    /**
     * A Rename event moves a file the library already holds, so only a trigger that starts a
     * library scan acts on it. A webhook added before task triggers left On Rename unchecked still
     * sends it, and the trigger then starts nothing and says why in its activity.
     */
    public function testARenameStartsNothingForATaskTriggerAndSaysSo(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->never())->method('launch');
        $this->reopener->expects($this->never())->method('reopenTitlesOf');

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Rename', 'renamedEpisodeFiles' => [['path' => '/media/Series/Show/S01E01.mkv']]],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('ignored', $response->getBody());
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame('Rename', $this->receipts[0]['event']);
        self::assertSame(
            'The Rename event started nothing, because only a trigger that starts a library scan acts on a renamed file. Uncheck On Rename in this webhook in Sonarr to stop it.',
            $this->receipts[0]['reason'],
        );
    }

    /** A trigger that starts a library scan takes a Rename event, so the scan finds the file under its new name. */
    public function testARenameStartsTheScanOfATriggerThatScans(): void
    {
        $this->allowAuth();
        $scan = (new TaskRegistry())->scanKeyFor('scan');
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(static fn(array $input): bool => $input['task_key'] === $scan && $input['target_paths'] === ['/media/Series/Show/S01E01.mkv']))
            ->willReturn(Result::successWithArray(['job_id' => 5, 'status' => 'queued']));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Rename', 'renamedEpisodeFiles' => [['path' => '/media/Series/Show/S01E01.mkv']]],
            ['task_key' => $scan],
        ));

        self::assertSame(202, $response->getStatusCode());
    }

    /** Webhook launches keep the engine rescan choice and reach an app-only connection after output changes. */
    public function testWebhookOutputRescansAnAppConnectionWithoutAGlobalDefault(): void
    {
        $this->allowAuth();
        $launched = [];
        $this->lifecycle->expects(self::once())->method('launch')->willReturnCallback(
            /** @param array<string, mixed> $input */
            static function (array $input) use (&$launched): Result {
                $launched = $input;
                return Result::successWithArray(['job_id' => 42, 'status' => 'queued']);
            },
        );
        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/Series/Show/S01E01.mkv']],
            ['task_key' => 'fix-subtitles'],
        ));
        self::assertSame(202, $response->getStatusCode());
        self::assertSame('sonarr', $launched['trigger_source']);
        self::assertSame(['/media/Series/Show/S01E01.mkv'], $launched['target_paths']);
        $runOptions = new \App\Config\Cli\RunOptions([]);
        $runOptions->applyMasterDefaults(['tasks.default_ask_connections_to_rescan' => false]);
        $groups = self::createStub(\App\Library\Extensions\ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(\App\Library\Extensions\ExtensionGroupDefaults::merge([]));
        $applier = new \App\Tasks\Execution\Support\TaskOptionApplier($runOptions, new \App\Tasks\Execution\TaskRunOptions(), $groups);
        $options = $launched['options'] ?? [];
        self::assertIsArray($options);
        $perRunOptions = [];
        foreach ($options as $name => $value) {
            self::assertIsString($name);
            $perRunOptions[$name] = $value;
        }
        self::assertTrue($applier->apply([], $perRunOptions)->isSuccess());
        self::assertTrue($runOptions->isAskConnectionsToRescan());

        $meta = \App\Connections\Servarr\Models\ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $context = new \App\Connections\Servarr\Models\ServarrContext($meta, '/media/Series/Show', 'http://sonarr', 'key', 1, scanRequests: ScanRequests::App);
        $contexts = self::createStub(\App\Connections\Servarr\Services\ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $contexts->method('extractExternalId')->willReturn('123');
        $lookup = self::createStub(\App\Connections\Servarr\Resolution\ServarrTitleResolver::class);
        $lookup->method('resolve')->willReturn(Result::successWithArray(['id' => 7]));
        $commands = $this->createMock(\App\Connections\Servarr\Updates\ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('sendRescanCommand')->with($context, 7, 'RescanSeries')->willReturn(true);
        // No title holds the file here, so the rescan is sent without a wait.
        $satellites = self::createStub(\App\MediaManager\Repositories\MediaManagerSatelliteRepository::class);
        $satellites->method('findTitlePathOf')->willReturn(Result::success());
        $logger = self::createStub(LoggerInterface::class);
        $processor = new \App\Connections\Servarr\Updates\ServarrProcessor(
            $logger,
            $contexts,
            $lookup,
            $commands,
            self::createStub(\App\Connections\Servarr\Updates\ServarrTagProcessor::class),
            self::createStub(\App\Connections\Servarr\Updates\ServarrFolderRenameProcessor::class),
            self::createStub(\App\Connections\Servarr\Services\ServarrCustomFormatProcessor::class),
            self::createStub(\App\Connections\Servarr\Clients\ServarrFilesClient::class),
            self::createStub(\App\Connections\Servarr\Updates\ServarrFileEditorProcessor::class),
            $satellites,
            self::createStub(\App\Connections\Servarr\Updates\LidarrUpdateProcessor::class),
            new ResultHandler($logger),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitleHolder::class),
            new \Tests\Support\Connections\Servarr\NoOwedPathSender(),
            self::createStub(\App\Connections\Servarr\Clients\ServarrLanguageClient::class),
        );
        $broadcaster = new \App\MediaServer\Notify\LibraryChangeBroadcaster(
            new \App\Connections\Servarr\Updates\ServarrSyncCoordinator($processor, $logger, self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()),
            self::createStub(\App\MediaServer\Notify\MediaServerNotifier::class),
            self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
        );
        $broadcaster->afterInPlaceChange(['/media/Series/Show/S01E01.mkv'], $runOptions->isAskConnectionsToRescan(), false, ['/media/Series/Show/S01E01.mkv']);
    }

    /** Accepted work is deferred to the task outcome, so a routine receipt records nothing. */
    public function testAWebhookThatQueuedWorkRecordsNoImmediateReceiptEvent(): void
    {
        $this->allowAuth();
        $this->lifecycle->method('launch')
            ->willReturn(Result::successWithArray(['job_id' => 42, 'status' => 'queued']));

        $this->controller->fire($this->request(
            [
                'eventType'   => 'Download',
                'series'      => ['title' => 'The Apartment Job'],
                'episodeFile' => ['path' => '/media/Series/Show/S01E01.mkv'],
            ],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        $this->assertSame([], $this->recordedEvents);
    }

    /**
     * The Test button, a ping and a payload with no file path all queue nothing, so
     * none of them belong in a history of what the app did.
     *
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noOpWebhookBodies')]
    public function testAWebhookThatQueuedNothingRecordsNothing(array $body): void
    {
        $this->allowAuth();
        $this->lifecycle->method('launch')->willReturn(Result::successWithArray(['job_id' => 1]));

        $this->controller->fire($this->request($body, ['task_key' => TaskKeys::of(CleanSubtitleFiles::class)]));

        $this->assertSame([], $this->recordedEvents);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function noOpWebhookBodies(): array
    {
        return [
            'test button' => [['eventType' => 'Test']],
            'no file path' => [['eventType' => 'Rename']],
        ];
    }

    public function testRadarrImportUsesMovieFilePath(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(fn(array $input): bool => $input['target_paths'] === ['/media/Movies/Movie/Movie.mkv']
                && $input['trigger_source'] === 'radarr'))
            ->willReturn(Result::successWithArray(['job_id' => 7]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'movieFile' => ['path' => '/media/Movies/Movie/Movie.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
            'radarr',
        ));
        $this->assertSame(202, $response->getStatusCode());
    }

    public function testWebhookPassesOrderedPresetIdsToLifecycle(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(function (array $input): bool {
                return $input['task_key'] === ''
                    && $input['preset_ids'] === [7, 12]
                    && $input['target_paths'] === ['/media/x.mkv'];
            }))
            ->willReturn(Result::successWithArray(['job_id' => 8]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['preset_ids' => ['7', '12']],
        ));

        $this->assertSame(202, $response->getStatusCode());
    }

    /**
     * The webhook DECLARES that its caller finished writing the paths it named, and
     * that declaration is what the mtime probe's handover exception reads back off
     * the `jobs` row.
     *
     * It is stamped here, at the endpoint that knows its own contract, rather than
     * inferred downstream from `trigger_source`. Inferring it is what left Bazarr
     * out: its launches carry a label that was never in the Servarr list, so every
     * Bazarr-triggered clean deferred its own target file. Every path-carrying event
     * this adapter accepts fires after the arr has finished importing. `Test` and
     * a payload with no path both return before this point.
     */
    public function testTheWebhookDeclaresThatTheArrFinishedWritingTheFile(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects($this->once())
            ->method('launch')
            ->with($this->callback(fn(array $input): bool => $input['writer_handover'] === true))
            ->willReturn(Result::successWithArray(['job_id' => 11]));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/Series/Show/S01E01.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        $this->assertSame(202, $response->getStatusCode());
    }

    /**
     * Sonarr calls a trigger again for the same video at an upgrade and a rename, so a preset
     * that removes the track in one position alone starts nothing: each call would remove the
     * track that moved into the position. The trigger stays on, and its Activity says why.
     */
    public function testACallWhosePresetRemovesATrackByPositionAloneIsIgnoredAndLaunchesNothing(): void
    {
        $this->allowAuth();
        $task = TaskKeys::of(\App\Tasks\User\Audio\RemoveAudioTracks::class);
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(7, 'Second track', $task, null, ['track_positions' => ['2']], '2026-12-01 00:00:00', '2026-12-01 00:00:00', null, null),
        ]));
        $this->lifecycle->expects(self::never())->method('launch');
        $sentence = 'Remove Audio Tracks cannot be started by a trigger with Audio Positions to Remove as its only rule, because another app calls a trigger again for the same video, and each call removes the audio track that moved into that position.';

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => $task, 'preset_ids' => ['7']],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => ['ignored' => true, 'reason' => $sentence]], json_decode($response->getBody(), true));
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame(NameMark::fromStars('*Remove Audio Tracks* cannot be started by a trigger with *Audio Positions to Remove* as its only rule, because another app calls a trigger again for the same video, and each call removes the audio track that moved into that position.'), $this->receipts[0]['reason'], 'The receipt keeps the marks the Activity page draws.');
        self::assertNotNull($this->trigger);
        self::assertTrue($this->trigger->isEnabled);
        self::assertSame([['type' => 'webhook.rejected', 'message' => 'Trigger "Sonarr imports" started nothing for a Sonarr request. ' . $this->receipts[0]['reason']]], $this->recordedEvents, 'The event keeps the marks the Events page draws.');
    }

    /**
     * Bazarr calls a trigger once for each subtitle it saves beside a video, so Add Blank Forced
     * Subtitle Tracks with Skip Already Forced Files off would add one more blank forced track at
     * each call. The call starts nothing, its Activity says why, and the Events page has the
     * sentence too, so a person who never opens the trigger still learns it.
     */
    public function testACallWhosePresetAddsAForcedTrackAtEachCallIsIgnoredOnTheEventsPageToo(): void
    {
        $this->allowAuth();
        $task = TaskKeys::of(\App\Tasks\User\Subtitles\AddBlankForcedSubtitleTracks::class);
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(7, 'Every forced', $task, null, ['skip_existing_forced' => false], '2026-12-01 00:00:00', '2026-12-01 00:00:00', null, null),
        ]));
        $this->lifecycle->expects(self::never())->method('launch');
        $sentence = 'Add Blank Forced Subtitle Tracks cannot be started by a trigger with Skip Already Forced Files off, because another app calls a trigger again for the same video, and each call adds another blank forced track to it.';

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => $task, 'preset_ids' => ['7']],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => ['ignored' => true, 'reason' => $sentence]], json_decode($response->getBody(), true));
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame(NameMark::fromStars('*Add Blank Forced Subtitle Tracks* cannot be started by a trigger with *Skip Already Forced Files* off, because another app calls a trigger again for the same video, and each call adds another blank forced track to it.'), $this->receipts[0]['reason'], 'The receipt keeps the marks the Activity page draws.');
        self::assertNotNull($this->trigger);
        self::assertTrue($this->trigger->isEnabled);
        self::assertSame([['type' => 'webhook.rejected', 'message' => 'Trigger "Sonarr imports" started nothing for a Sonarr request. ' . $this->receipts[0]['reason']]], $this->recordedEvents, 'The event keeps the marks the Events page draws.');
    }

    public function testSoftSkipReturns200(): void
    {
        $this->allowAuth();
        $this->lifecycle->method('launch')->willReturn(Result::noOp('Already running.'));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('skipped', $response->getBody());
        $this->assertNormalLog($this->logger, 'A hook launch was skipped: Already running.');
        $this->assertSame([], $this->recordedEvents);
        self::assertSame(['skipped'], $this->outcomes());
        self::assertSame('Already running.', $this->receipts[0]['reason']);
    }

    /**
     * A launch refusal returns at warning, and a warning line is its own Events row. The
     * trigger's rejection is the one row, so the Result logs at notice and its reason moves
     * onto the rejection and the receipt.
     */
    public function testARejectedTaskLaunchRecordsOneEventCarryingItsReason(): void
    {
        $this->allowAuth();
        $refusal = 'This task only runs on files in your library, and /media/x.mkv is not in it.';
        $this->lifecycle->method('launch')->willReturn(Result::invalidArgumentFailure($refusal, \App\Core\Models\LogLevel::Warning));

        $response = $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertContains('A hook launch was refused: ' . $refusal, $this->logger->messagesAt(\App\Core\Models\LogLevel::Notice));
        self::assertSame([], array_filter(
            $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning),
            static fn(string $line): bool => str_contains($line, $refusal),
        ));
        self::assertSame(
            ['Trigger "Sonarr imports" rejected a Sonarr request because its task could not be started. ' . $refusal],
            array_column($this->recordedEvents, 'message'),
        );
        self::assertSame([$refusal], array_column($this->receipts, 'reason'));
    }

    /** A fault is not a refusal, so it keeps its own level beside the rejection. */
    public function testALaunchErrorKeepsItsLevel(): void
    {
        $this->allowAuth();
        $this->lifecycle->method('launch')->willReturn(Result::databaseFailure('The jobs table is locked', \App\Core\Models\LogLevel::Error));

        $this->controller->fire($this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        ));

        self::assertNotSame([], array_filter(
            $this->logger->messagesAt(\App\Core\Models\LogLevel::Error),
            static fn(string $line): bool => str_contains($line, 'The jobs table is locked'),
        ));
        self::assertSame([ReaderMessage::DATABASE_ERROR], array_column($this->receipts, 'reason'));
    }

    /** Bazarr 1.6.2 calls after deleting a subtitle too, and a deletion is nothing to process. */
    public function testABazarrDeleteLaunchesNothingAndIsIgnored(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Shows/Example', 'action_type' => 'delete', 'subtitle_path' => '/media/Shows/Example/E01.en.srt', 'media_path' => '/media/Shows/Example/E01.mkv'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('ignored', $response->getBody());
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame(['delete'], array_column($this->receipts, 'event'));
        self::assertSame([], $this->recordedEvents);
        self::assertSame([], $this->reported, 'A deletion reports nothing to New Subtitles.');
    }

    /**
     * Bazarr names the subtitle and the video once it has finished both, so a subtitle task
     * runs at once on the subtitle with a writer handover and no settle wait.
     */
    public function testABazarrSubtitleRunsAtOnceOnTheSubtitleForASubtitleTask(): void
    {
        [$subtitle, $video] = $this->episodeWithSubtitle();
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launchDelayed');
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [$subtitle]
                && $input['writer_handover'] === true
                && $input['trigger_source'] === 'bazarr'))
            ->willReturn(Result::successWithArray(['job_id' => 85]));

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => dirname($video), 'action_type' => 'add', 'subtitle_path' => $subtitle, 'media_path' => $video],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['queued'], $this->outcomes());
        self::assertSame(['add'], array_column($this->receipts, 'event'));
        self::assertSame([1], array_column($this->receipts, 'paths'));
        self::assertSame([$subtitle], $this->reported, 'A subtitle written over a file Tabularr holds is reported at once.');
        self::assertSame([77], $this->speechAsked, 'The subtitle that now waits is asked a check against the speech, which the setting decides.');
    }

    /** A task whose include_extensions names containers reads the video beside the new subtitle. */
    public function testABazarrSubtitleRunsOnTheVideoForAContainerTask(): void
    {
        [$subtitle, $video] = $this->episodeWithSubtitle();
        $this->allowAuth();
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [$video] && $input['writer_handover'] === true))
            ->willReturn(Result::successWithArray(['job_id' => 86]));

        $this->controller->fire($this->bazarrRequest(
            ['path' => dirname($video), 'action_type' => 'add', 'subtitle_path' => $subtitle, 'media_path' => $video],
            taskKey: TaskKeys::of(CleanEmbeddedSubtitles::class),
        ));

        self::assertSame([$subtitle], $this->reported, 'The subtitle is reported although the task runs on the video.');
    }

    /** The trigger's preset is the tier that decides, above the task's own default. */
    public function testThePresetsIncludeExtensionsChoosesTheFile(): void
    {
        [$subtitle, $video] = $this->episodeWithSubtitle();
        $this->allowAuth();
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new \App\Tasks\Execution\Models\TaskPreset(12, 'Videos only', TaskKeys::of(CleanSubtitleFiles::class), null, ['include_extensions' => ['mkv']], '', '', null, null),
        ]));
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [$video] && $input['preset_ids'] === [12]))
            ->willReturn(Result::successWithArray(['job_id' => 87]));

        $this->controller->fire($this->bazarrRequest(
            ['path' => dirname($video), 'action_type' => 'add', 'subtitle_path' => $subtitle, 'media_path' => $video],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
            presetId: '12',
        ));
    }

    /** A named file that is not on disk leaves only the folder, which keeps its settle wait. */
    public function testABazarrFileThatIsNotOnDiskFallsBackToTheFolder(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::once())->method('launchDelayed')
            ->with(
                self::callback(static fn(array $input): bool => $input['target_paths'] === ['/media/Shows/Example'] && $input['writer_handover'] === false),
                SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
            )
            ->willReturn(Result::successWithArray(['job_id' => 88]));

        $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Shows/Example', 'action_type' => 'add', 'subtitle_path' => '/media/Shows/Example/E01.en.srt', 'media_path' => '/media/Shows/Example/E01.mkv'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame([], $this->reported, 'A subtitle that is not on disk is not reported.');
        self::assertSame([], $this->speechAsked, 'A subtitle that is not on disk is not checked against the speech.');
    }

    /**
     * A named file on a share that gives no answer is not waited for. The folder runs after its
     * settle wait, as it does for a file that is not there.
     */
    public function testABazarrFileOnASilentShareFallsBackToTheFolder(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::once())->method('launchDelayed')
            ->with(
                self::callback(static fn(array $input): bool => $input['target_paths'] === ['//nas/media/Shows/Example'] && $input['writer_handover'] === false),
                SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
            )
            ->willReturn(Result::successWithArray(['job_id' => 88]));

        $this->controllerWith($this->triggers, \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk))->fire($this->bazarrRequest(
            ['path' => '//nas/media/Shows/Example', 'action_type' => 'add', 'subtitle_path' => '//nas/media/Shows/Example/E01.en.srt', 'media_path' => '//nas/media/Shows/Example/E01.mkv'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked from a child, never in this process.');
    }

    /**
     * Bazarr's Test requests `/api/v1/stats` for a URL containing `/triggers/`. It succeeds
     * when the token fires a trigger, and each such trigger keeps a test receipt.
     */
    public function testStatsAnswersBazarrsTestOnEveryTriggerOfTheToken(): void
    {
        $this->allowAuth();
        $this->triggers->method('listAll')->willReturn(Result::successWithArray([
            new Trigger(7, 'Bazarr subtitles', Trigger::SOURCE_BAZARR, TaskKeys::of(CleanSubtitleFiles::class), 1, true, [], '', '', uid: str_repeat('7', 32)),
            new Trigger(8, 'Another app', Trigger::SOURCE_BAZARR, TaskKeys::of(CleanSubtitleFiles::class), 2, true, [], '', '', uid: str_repeat('8', 32)),
            new Trigger(9, 'Bazarr movies', Trigger::SOURCE_BAZARR, TaskKeys::of(CleanSubtitleFiles::class), 1, false, [], '', '', uid: str_repeat('9', 32)),
        ]));
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller->stats(new Request('GET', '/api/v1/stats', [], [], [], []));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([7, 9], array_column($this->receipts, 'trigger'));
        self::assertSame(['test', 'test'], $this->outcomes());
        self::assertSame([], $this->recordedEvents);
    }

    /** A token that fires no trigger fails Bazarr's Test, and Events says why. */
    public function testStatsIs404ForATokenThatFiresNoTrigger(): void
    {
        $this->allowAuth();
        $this->triggers->method('listAll')->willReturn(Result::successWithArray([
            new Trigger(8, 'Another app', Trigger::SOURCE_BAZARR, TaskKeys::of(CleanSubtitleFiles::class), 2, true, [], '', '', uid: str_repeat('8', 32)),
        ]));

        $response = $this->controller->stats(new Request('GET', '/api/v1/stats', [], [], [], []));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->receipts);
        self::assertSame(['Incoming webhook test rejected because the token "Sonarr" fires no trigger.'], array_column($this->recordedEvents, 'message'));
    }

    /** Setup's address check passes with a code this install issued, sent as a Webhook's password, and starts nothing. */
    public function testCheckAnswersATestCarryingAnIssuedCode(): void
    {
        $this->lifecycle->expects(self::never())->method('launch');
        $basic = 'Basic ' . base64_encode('token:' . $this->checkCode->issue());

        $response = $this->controller->check(new Request('POST', '/hooks/check', [], ['authorization' => $basic], ['eventType' => 'Test']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->receipts);
    }

    /** A request without a code, or with a code another key signed, fails the check. */
    public function testCheckRefusesAMissingOrForeignCode(): void
    {
        $foreign = new AddressCheckCode(sys_get_temp_dir() . '/tabularr-check-' . bin2hex(random_bytes(6)) . '.key');
        $basic = 'Basic ' . base64_encode('token:' . $foreign->issue());

        self::assertSame(401, $this->controller->check(new Request('POST', '/hooks/check'))->getStatusCode());
        self::assertSame(401, $this->controller->check(new Request('POST', '/hooks/check', [], ['authorization' => $basic]))->getStatusCode());
    }

    /** An unauthenticated Test reads no trigger. */
    public function testStatsRefusesAnUnauthenticatedRequest(): void
    {
        $refusal = ApiAuthResult::unauthenticated('no token');
        $this->guard->method('authenticate')->willReturn($refusal);
        $this->refuseAuth($refusal);
        $this->triggers->method('listAll')->willReturnCallback(static fn(): never => self::fail('The triggers were read before authentication.'));

        $response = $this->controller->stats(new Request('GET', '/api/v1/stats', [], [], [], []));

        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * An episode and the subtitle Bazarr wrote beside it, on disk.
     *
     * @return array{0: string, 1: string} the subtitle and the video
     */
    private function episodeWithSubtitle(): array
    {
        $dir = $this->createTemporaryDirectory('bazarr-trigger');
        $video = $dir . '/Show.S01E01.mkv';
        $subtitle = $dir . '/Show.S01E01.en.srt';
        file_put_contents($video, 'video');
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        return [$subtitle, $video];
    }

    public function testBazarrSoftSkipIsInformational(): void
    {
        $this->allowAuth();
        $this->lifecycle->method('launchDelayed')->willReturn(Result::noOp('Already running.'));
        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Shows/Example'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('skipped', $response->getBody());
        $this->assertNormalLog($this->logger, 'A hook launch was skipped: Already running.');
    }

    public function testBazarrConnectionTestReturns200WithoutLaunching(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->controller->fire($this->bazarrRequest(taskKey: TaskKeys::of(CleanSubtitleFiles::class)));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('reachable', $response->getBody());
    }

    public function testBazarrTaskWebhookLaunchesTheParentDirectoryAndReturns200(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(
                self::callback(static function (array $input): bool {
                    return $input['task_key'] === TaskKeys::of(CleanSubtitleFiles::class)
                        && $input['preset_ids'] === []
                        && $input['target_paths'] === ['/media/Shows/Example']
                        && $input['trigger_source'] === 'bazarr'
                        && $input['writer_handover'] === false;
                }),
                SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS,
            )
            ->willReturn(Result::successWithArray(['job_id' => 81, 'status' => 'queued']));

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Shows/Example'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('81', $response->getBody());
    }

    /**
     * A directory cannot vouch for the files under it, so the handover stays false and
     * the wait is what makes the run find the subtitle Bazarr has just written. Both
     * halves are asserted together, because dropping either one brings the defect back:
     * a handover over a whole folder would exempt a file still being written, and no wait
     * leaves the fresh file skipped.
     */
    public function testTheWebhookWaitsForTheFolderToSettleRatherThanVouchingForIt(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(
                self::callback(static fn(array $input): bool => $input['writer_handover'] === false),
                self::greaterThanOrEqual(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS),
            )
            ->willReturn(Result::successWithArray(['job_id' => 84, 'status' => 'queued']));

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Shows/Example'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame(200, $response->getStatusCode());
        // The caller is told how long it waits, so a Bazarr log reading "accepted" is not
        // mistaken for "already done".
        self::assertStringContainsString('startsInSeconds', $response->getBody());
    }

    public function testBazarrPresetWebhookLaunchesOnePreset(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(self::callback(static fn(array $input): bool => $input['task_key'] === TaskKeys::of(CleanSubtitleFiles::class)
                && $input['preset_ids'] === [12]))
            ->willReturn(Result::successWithArray(['job_id' => 82]));

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/media/Movies/Example'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
            presetId: '12',
        ));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testBazarrWebhookTranslatesItsDirectoryThroughTheTokenMapping(): void
    {
        $this->allowAuth([['remote' => '/data/media', 'local' => '/media']]);
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/media/Shows/Example']))
            ->willReturn(Result::successWithArray(['job_id' => 83]));

        $response = $this->controller->fire($this->bazarrRequest(
            ['path' => '/data/media/Shows/Example'],
            taskKey: TaskKeys::of(CleanSubtitleFiles::class),
        ));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRejectedWebhookEventUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $this->allowAuth();
            $this->lifecycle->method('launch')->willReturn(Result::invalidArgumentFailure('Bad task options.'));
            $response = $this->controller->fire($this->request(
                ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
                ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
            ));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('Trigger "Sonarr imports" rejected a Fake Server request because its task could not be started. Bad task options.', $this->recordedEvents[0]['message']);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testLidarrImportLaunchesTheImportedTracks(): void
    {
        $this->assertLidarrFixtureLaunches('import');
    }

    public function testLidarrUpgradeLaunchesOnlyTheReplacementTracks(): void
    {
        $this->assertLidarrFixtureLaunches('upgrade');
    }

    public function testLidarrRenameLaunchesOnlyTheNewTrackPaths(): void
    {
        $this->assertLidarrFixtureLaunches('rename');
    }

    /** Replays one source-derived Lidarr payload through path translation and task launch. */
    private function assertLidarrFixtureLaunches(string $event): void
    {
        $this->allowAuth([['remote' => '/music', 'local' => '/media/Music']]);
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [
                '/media/Music/Example Artist/Example Album/01.flac',
                '/media/Music/Example Artist/Example Album/02.flac',
            ] && $input['trigger_source'] === 'lidarr' && $input['writer_handover'] === true))
            ->willReturn(Result::successWithArray(['job_id' => 92]));
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/Webhooks/Lidarr/' . $event . '.json');
        self::assertNotFalse($json);
        /** @var array<string, mixed> $body */
        $body = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        // Only a trigger that starts a library scan acts on a rename.
        $taskKey = $event === 'rename' ? (new TaskRegistry())->scanKeyFor('scan') : TaskKeys::of(AddReleaseGroupTags::class);
        $response = $this->controller->fire($this->request($body, ['task_key' => $taskKey], 'lidarr'));
        self::assertSame(202, $response->getStatusCode());
        self::assertSame([], $this->recordedEvents);
    }

    public function testLidarrTestValidatesTheSelectionWithoutLaunching(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $response = $this->controller->fire($this->request(
            ['eventType' => 'Test'],
            ['task_key' => TaskKeys::of(CleanSubtitleFiles::class)],
            'lidarr',
        ));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('reachable', $response->getBody());
    }

    public function testLidarrRejectionUsesItsCatalogLabel(): void
    {
        $this->allowAuth();
        $this->controller->fire($this->request(['eventType' => 'Test'], ['task_key' => 'ffffffff'], 'lidarr'));
        self::assertSame('Trigger "Sonarr imports" rejected a Lidarr request because its task selection is invalid. Unknown task key: ffffffff.', $this->recordedEvents[0]['message']);
    }

    /**
     * A title folder holding one episode file, and the payload Sonarr or Radarr sends when it
     * reports that file missing from disk, in the shape a lab Sonarr 4 and Radarr sent.
     *
     * @return array{title: string, file: string, body: array<string, mixed>}
     */
    private function missingFileReport(string $arr): array
    {
        $title = str_replace('\\', '/', $this->createTemporaryDirectory('relink')) . '/Show (2024) {tvdb-1}';
        mkdir($title . '/Season 01', 0777, true);
        $file = $title . '/Season 01/Show (2024) - S01E01.mkv';
        file_put_contents($file, '');
        $body = $arr === 'radarr'
            ? ['eventType' => 'MovieFileDelete', 'deleteReason' => 'missingFromDisk', 'movie' => ['id' => 7, 'folderPath' => $title], 'movieFile' => ['path' => $file]]
            : ['eventType' => 'EpisodeFileDelete', 'deleteReason' => 'missingFromDisk', 'series' => ['id' => 7, 'path' => $title], 'episodeFile' => ['path' => $file]];

        return ['title' => $title, 'file' => $file, 'body' => $body];
    }

    /** @return iterable<string, array{string}> */
    public static function relinkingManagers(): iterable
    {
        yield 'sonarr' => ['sonarr'];
        yield 'radarr' => ['radarr'];
    }

    /**
     * A file reported missing that is still on disk was lost by a scan of a stale path, so the
     * title is rescanned once its reports stop, whatever task the hook names.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('relinkingManagers')]
    public function testAFileReportedMissingWhileOnDiskQueuesADelayedRescanOfItsTitle(string $arr): void
    {
        $this->allowAuth();
        $report = $this->missingFileReport($arr);
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(
                self::callback(static fn(array $input): bool => $input['task_key'] === TaskKeys::of(AskConnectionsToRescan::class)
                    && $input['target_paths'] === [$report['title']]
                    && $input['trigger_source'] === $arr
                    && $input['writer_handover'] === false),
                SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS,
            )
            ->willReturn(Result::successWithArray(['job_id' => 91, 'status' => 'queued']));

        $response = $this->controller->fire($this->request($report['body'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)], $arr));

        self::assertSame(202, $response->getStatusCode());
        self::assertStringContainsString('"jobIds":[91]', $response->getBody());
        self::assertSame([], $this->recordedEvents);
        self::assertSame([['trigger' => 7, 'outcome' => 'queued', 'event' => $report['body']['eventType'], 'paths' => 1, 'reason' => null, 'job' => 91]], $this->receipts);
    }

    /**
     * A Sonarr that reports several files of a title missing while a run already waits for that
     * title, because a file of it is in use, adds each report to that run rather than queue a
     * run of its own, which would end at once saying the other run waits. A report for a title
     * no run waits for still queues its rescan.
     */
    public function testAFileReportedMissingForATitleARunWaitsForJoinsThatRun(): void
    {
        $this->allowAuth();
        $held = $this->missingFileReport('sonarr');
        $holds = $this->rescanHolds ?? self::fail('The rescan launcher has its holds.');
        $holds->job(40, 'queued');
        $holds->hold($held['title'], time(), 40);
        $reports = [$held['body']];
        foreach (['S01E02', 'S01E03'] as $episode) {
            $file = $held['title'] . '/Season 01/Show (2024) - ' . $episode . '.mkv';
            file_put_contents($file, '');
            $reports[] = ['episodeFile' => ['path' => $file]] + $held['body'];
        }
        $other = $this->missingFileReport('sonarr');
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [$other['title']]), SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 93, 'status' => 'queued']));

        $bodies = [];
        foreach ([...$reports, $other['body']] as $body) {
            $response = $this->controller->fire($this->request($body, ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));
            self::assertSame(202, $response->getStatusCode());
            $bodies[] = $response->getBody();
        }

        self::assertSame([40, 40, 40, 93], array_map(static fn(string $body): int => preg_match('/"jobIds":\[(\d+)\]/', $body, $m) === 1 ? (int) $m[1] : 0, $bodies));
        self::assertSame([40, 40, 40, 93], array_column($this->receipts, 'job'));
    }

    /**
     * A report that joins a waiting run answers when that run looks again, from its own queued
     * start, because the run does not start in the settle time a new rescan waits. A run that
     * holds no set time, such as one running now, leaves the field out.
     */
    public function testAJoinedReportAnswersTheJoinedRunsOwnStart(): void
    {
        $this->allowAuth();
        $held = $this->missingFileReport('sonarr');
        $holds = $this->rescanHolds ?? self::fail('The rescan launcher has its holds.');
        $holds->job(40, 'queued', notBefore: \App\Core\Utils\DbClock::fromTimestamp(time() + 1500));
        $holds->hold($held['title'], time(), 40);
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $queued = $this->controller->fire($this->request($held['body'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));
        $holds->job(40, 'running');
        $running = $this->controller->fire($this->request($held['body'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));

        $answer = Cast::toStringKeyedArray(json_decode($queued->getBody(), true))['data'] ?? null;
        self::assertIsArray($answer);
        self::assertSame([40], $answer['jobIds'] ?? null);
        $startsIn = Cast::toInt($answer['startsInSeconds'] ?? -1);
        self::assertGreaterThanOrEqual(1495, $startsIn, $queued->getBody());
        self::assertLessThanOrEqual(1500, $startsIn, $queued->getBody());
        self::assertSame(202, $running->getStatusCode());
        self::assertStringContainsString('"jobIds":[40]', $running->getBody());
        self::assertStringNotContainsString('startsInSeconds', $running->getBody());
    }

    /** @return iterable<string, array{bool, array<string, bool>}> */
    public static function fileUseSettings(): iterable
    {
        yield 'Skip Files in Use on' => [true, ['ask_media_servers' => false, 'asked_by_tabularr' => true, 'check_file_use' => true]];
        yield 'Skip Files in Use off' => [false, ['ask_media_servers' => false, 'asked_by_tabularr' => true]];
    }

    /**
     * A file reported missing can be one a move is still copying, so with Skip Files in Use on
     * the rescan runs with it on and holds the title until the copy settles. With it off the
     * rescan runs at once.
     *
     * @param array<string, bool> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fileUseSettings')]
    public function testTheRescanOfALostFileHoldsATitleInUseWhenSkipFilesInUseIsOn(bool $checkFileUse, array $options): void
    {
        $this->allowAuth();
        $this->checkFileUse = $checkFileUse;
        $report = $this->missingFileReport('sonarr');
        $this->lifecycle->expects(self::once())
            ->method('launchDelayed')
            ->with(
                self::callback(static fn(array $input): bool => $input['task_key'] === TaskKeys::of(AskConnectionsToRescan::class)
                    && $input['options'] === $options),
                SettingsRegistry::MEDIA_MANAGER_RELINK_SETTLE_SECONDS,
            )
            ->willReturn(Result::successWithArray(['job_id' => 92, 'status' => 'queued']));

        $response = $this->controller->fire($this->request($report['body'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));

        self::assertSame(202, $response->getStatusCode());
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportsThatQueueNothing(): iterable
    {
        yield 'the file is gone from disk' => ['missingFromDisk', 'gone'];
        yield 'the file is outside the title folder' => ['missingFromDisk', 'outside'];
        yield 'the file was deleted for an upgrade' => ['upgrade', 'present'];
        yield 'the file was deleted by hand' => ['manual', 'present'];
    }

    /**
     * A file really gone, a path outside the title, and a delete for any other reason queue
     * nothing, launch no task and record no event. Each answers 200, so Sonarr keeps the
     * connection healthy.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportsThatQueueNothing')]
    public function testAReportThatIsNotALostFileQueuesNothing(string $reason, string $file): void
    {
        $this->allowAuth();
        $report = $this->missingFileReport('sonarr');
        $body = $report['body'];
        $body['deleteReason'] = $reason;
        if ($file === 'gone') {
            $body['episodeFile'] = ['path' => $report['title'] . '/Season 01/Gone.mkv'];
        }
        if ($file === 'outside') {
            $outside = dirname($report['title']) . '/Elsewhere.mkv';
            file_put_contents($outside, '');
            $body['episodeFile'] = ['path' => $report['title'] . '/../Elsewhere.mkv'];
        }
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->controller->fire($this->request($body, ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('ignored', $response->getBody());
        self::assertSame([], $this->recordedEvents);
    }

    public function testARescanThatCannotBeQueuedRecordsOneRejection(): void
    {
        $this->allowAuth();
        $report = $this->missingFileReport('sonarr');
        $this->lifecycle->method('launchDelayed')->willReturn(Result::invalidArgumentFailure('The path is outside every library.'));

        $response = $this->controller->fire($this->request($report['body'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['Trigger "Sonarr imports" rejected a Sonarr request because the rescan of a title it reported missing could not be queued. The path is outside every library.'], array_column($this->recordedEvents, 'message'));
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** The hook's report to New Subtitles, which records each subtitle path it is given. */
    private function bazarrArrivals(): \App\Tasks\SubtitleChecks\BazarrSubtitleArrivals
    {
        $arrivals = self::createStub(\App\Tasks\SubtitleChecks\BazarrSubtitleArrivals::class);
        $arrivals->method('waitingFile')->willReturnCallback(function (string $path): int {
            $this->reported[] = $path;

            return 77;
        });

        return $arrivals;
    }

    /** New Subtitles, which records each media file the hook asks a check against the speech for. */
    private function newSubtitles(): \App\Web\Services\NewSubtitlesPage
    {
        $page = self::createStub(\App\Web\Services\NewSubtitlesPage::class);
        $page->method('askSpeechForBazarr')->willReturnCallback(function (int $mediaFileId): Result {
            $this->speechAsked[] = $mediaFileId;

            return Result::successWithInt(1);
        });

        return $page;
    }

    /** The controller over another trigger repository, for a test that asserts how it is read. */
    private function controllerWith(TriggerRepository $triggers, ?\App\Core\Files\UnreachableRootGuard $rootGuard = null): TriggerHookController
    {
        return new TriggerHookController(
            $this->guard,
            $this->lifecycle,
            new TaskRegistry(),
            $this->presets,
            new ResultHandler($this->logger),
            // A real resolver over an empty mount map. This suite is about the adapter,
            // not path translation, so nothing must be rewritten under it.
            new CallerPathTranslator(new MountMapResolver($this->emptyMountMapConfig(), $this->logger), new \App\Core\Utils\ResultHandler($this->logger)),
            $this->logger,
            $this->spyRecorder(),
            \Tests\Support\Connections\WebhookReadersFactory::create(),
            $this->upgradeLauncher,
            $triggers,
            $this->spyReceipts(),
            $this->targetFile(),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $this->reopener,
            $this->rescanLauncher(),
            $this->checkCode,
            \Tests\Support\Web\TriggerCallerReaderFactory::create(self::createStub(\App\Config\Config::class)),
            $this->bazarrArrivals(),
            $this->newSubtitles(),
        );
    }

    /**
     * A valid token that is not the trigger's own gets 403, so a leaked URL fires only its
     * own trigger. The trigger keeps the receipt and Events names it.
     */
    public function testAnotherTokenIsForbiddenAndLaunchesNothing(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $request = $this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        );
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), tokenId: 2);

        $response = $this->controller->fire($request);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame(['Trigger "Sonarr imports" rejected a Sonarr request because the request carried another token.'], array_column($this->recordedEvents, 'message'));
    }

    /** A trigger imported without a token can be fired by none until one is chosen. */
    public function testATriggerWithNoTokenIsForbidden(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $request = $this->request(['eventType' => 'Test'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]);
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), tokenId: null);

        self::assertSame(403, $this->controller->fire($request)->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** A token without `triggers:fire` is refused by the guard, and the trigger it named keeps the receipt. */
    public function testATokenWithoutTheFireScopeLeavesARejectedReceipt(): void
    {
        $token = new ApiToken(1, 'Sonarr', 'tbr_x_full', ['tasks:run'], null, null, '', '', []);
        $refusal = ApiAuthResult::forbidden($token, 'API token lacks the required scope: triggers:fire.');
        $this->guard->method('authenticate')->willReturn($refusal);
        $this->refuseAuth($refusal);
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->controller->fire($this->request(['eventType' => 'Download'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame('Its token lacks the triggers:fire scope.', $this->receipts[0]['reason']);
    }

    /** A disabled trigger answers 200 with ignored, so the caller does not retry, and keeps an ignored receipt. */
    public function testADisabledTriggerIsIgnoredWith200(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $request = $this->request(
            ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']],
            ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)],
        );
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), enabled: false);

        $response = $this->controller->fire($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ignored":true', $response->getBody());
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame([], $this->recordedEvents);
    }

    /**
     * A trigger saved for Retime Subtitle Files before a trigger could no longer start it runs
     * nothing, is turned off, and keeps an ignored receipt that says why, and nothing deletes it.
     */
    public function testAnOldTriggerOfATaskATriggerCannotStartIsTurnedOffAndIgnored(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $switched = [];
        $this->triggers->method('setEnabled')->willReturnCallback(static function (int $id, bool $enabled) use (&$switched): Result {
            $switched[] = [$id, $enabled];

            return Result::success();
        });
        $request = $this->request(['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']], ['task_key' => 'e4fe9391']);
        $this->trigger('sonarr', 'e4fe9391');

        $response = $this->controller->fire($request);

        $reason = 'A trigger cannot start Retime Subtitle Files, because it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it. The trigger stays off, and you can change its task or delete it.';
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ignored":true', $response->getBody());
        self::assertSame([[7, false]], $switched);
        self::assertSame(['ignored'], $this->outcomes());
        self::assertSame($reason, $this->receipts[0]['reason']);
    }

    /**
     * A trigger's URL from before trigger URLs named a uid fires nothing. The trigger's own token
     * is told to copy the URL again and the trigger keeps the refused call, and any other token
     * learns only that no trigger answers there.
     */
    public function testTheOldNumberedUrlFiresNothingAndSaysToCopyTheNewOne(): void
    {
        $this->allowAuth();
        $this->trigger = new Trigger(7, 'Sonarr imports', 'sonarr', TaskKeys::of(AddReleaseGroupTags::class), 1, true, [], '', '', uid: self::UID, retiredHookPath: '/hooks/triggers/7');
        $this->lifecycle->expects(self::never())->method('launch');

        $own = $this->controller->fire(new Request('POST', '/hooks/triggers/7/sonarr-imports', [], [], ['eventType' => 'Download'], ['uid' => '7', 'name' => 'sonarr-imports']));

        self::assertSame([404, NameMark::plain(TriggerHookController::OLD_URL)], [$own->getStatusCode(), $this->detailOf($own)]);
        self::assertSame(['rejected'], $this->outcomes());
        self::assertContains('7:old_url', $this->runs);

        $this->trigger = new Trigger(7, 'Sonarr imports', 'sonarr', TaskKeys::of(AddReleaseGroupTags::class), 2, true, [], '', '', uid: self::UID, retiredHookPath: '/hooks/triggers/7');
        $other = $this->controller->fire(new Request('POST', '/hooks/triggers/7', [], [], [], ['uid' => '7']));
        self::assertSame('No trigger has the uid 7.', $this->detailOf($other));
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** An id no trigger has is answered after authentication and has no trigger to keep a receipt. */
    public function testAnUnknownTriggerIs404AndRecordsOnlyAnEvent(): void
    {
        $this->allowAuth();
        $this->trigger = null;

        $uid = str_repeat('9', 32);
        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . $uid, [], [], [], ['uid' => $uid]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->receipts);
        self::assertSame(['Incoming webhook rejected because no trigger has the uid ' . $uid . '.'], array_column($this->recordedEvents, 'message'));
    }

    /** Bazarr's trigger takes a GET and every other a POST, and the other method is refused. */
    public function testTheMethodTheSourceDoesNotSendIsRefused(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class));
        $get = $this->controller->fire(new Request('GET', '/hooks/triggers/' . self::UID, [], [], [], ['uid' => self::UID]));
        $this->trigger(Trigger::SOURCE_BAZARR, TaskKeys::of(CleanSubtitleFiles::class));
        $post = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, ['path' => '/media/x'], [], [], ['uid' => self::UID]));

        self::assertSame(405, $get->getStatusCode());
        self::assertSame(405, $post->getStatusCode());
        self::assertSame(['rejected', 'rejected'], $this->outcomes());
    }

    /**
     * A script sends its paths as a JSON array or as repeated form fields, which both arrive
     * as one body list, and names them as files it has finished writing. The route names the
     * run's label and origin, so a body's triggerSource changes neither.
     */
    public function testAScriptTriggerLaunchesItsTaskOnTheNamedPaths(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['task_key'] === TaskKeys::of(CleanSubtitleFiles::class)
                && $input['target_paths'] === ['/media/Movies/A/A.en.srt']
                && $input['trigger_source'] === 'script'
                && $input['origin'] === 'script'
                && $input['writer_handover'] === true
                && $input['options'] === []))
            ->willReturn(Result::successWithArray(['job_id' => 61]));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => ['/media/Movies/A/A.en.srt'], 'triggerSource' => 'manual'], ['uid' => self::UID]));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([['trigger' => 7, 'outcome' => 'queued', 'event' => null, 'paths' => 1, 'reason' => null, 'job' => 61]], $this->receipts);
    }

    /**
     * A script that names no path and does not send runAll, as JSON or as form fields, is
     * refused before anything is queued, with a field error that names both fields.
     *
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noScope')]
    public function testAScriptTriggerWithNoPathsAndNoRunAllIsRefused(array $body): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], $body, ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        $message = 'Clean Subtitle Files needs a target. Name its files and folders in targetPaths, or send runAll true to run it over its whole scope.';
        self::assertSame(
            [400, 'validation_failed', [['field' => 'targetPaths', 'code' => 'required', 'message' => $message]]],
            [$response->getStatusCode(), $problem['code'] ?? null, $problem['errors'] ?? null],
        );
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame([$message], array_column($this->receipts, 'reason'));
        self::assertSame(
            ['Trigger "Sonarr imports" rejected a script request because it named no targetPaths and did not send runAll. ' . $message],
            array_column($this->recordedEvents, 'message'),
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function noScope(): iterable
    {
        yield 'no fields' => [[]];
        yield 'runAll false as JSON' => [['runAll' => false]];
        yield 'runAll false as a form field' => [['runAll' => 'false']];
        yield 'runAll 0 as a form field' => [['runAll' => '0']];
        yield 'an empty runAll form field' => [['runAll' => '']];
    }

    /**
     * runAll runs the task over its whole scope, as JSON or as a form field, and vouches for
     * no file.
     *
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runAllBodies')]
    public function testAScriptTriggerWithRunAllRunsTheWholeTask(array $body): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === []
                && $input['run_all'] === true
                && $input['trigger_source'] === 'script'
                && $input['writer_handover'] === false
                && $input['options'] === []))
            ->willReturn(Result::successWithArray(['job_id' => 62]));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], $body, ['uid' => self::UID]));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([['trigger' => 7, 'outcome' => 'queued', 'event' => null, 'paths' => 0, 'reason' => null, 'job' => 62]], $this->receipts);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function runAllBodies(): iterable
    {
        yield 'JSON true' => [['runAll' => true]];
        yield 'a true form field' => [['runAll' => 'true']];
        yield 'a 1 form field' => [['runAll' => '1']];
        yield 'a TRUE form field' => [['runAll' => ' TRUE ']];
    }

    /**
     * A script that sends runAll and paths is refused as ambiguous, whether the paths arrive
     * as a list or as one field.
     *
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsAndRunAll')]
    public function testAScriptTriggerRefusesRunAllWithPaths(array $body): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], $body, ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame([400, 'runAll', 'conflict'], [$response->getStatusCode(), JsonPointer::at($problem, '/errors/0/field'), JsonPointer::at($problem, '/errors/0/code')]);
        self::assertSame(['rejected'], $this->outcomes());
        self::assertStringContainsString('because it sent both targetPaths and runAll.', $this->recordedEvents[0]['message'] ?? '');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function pathsAndRunAll(): iterable
    {
        yield 'a JSON list and true' => [['targetPaths' => ['/media/Movies/A/A.en.srt'], 'runAll' => true]];
        yield 'repeated form fields and true' => [['targetPaths' => ['/media/Movies/A/A.en.srt', '/media/Movies/B'], 'runAll' => 'true']];
        yield 'one path field and 1' => [['targetPaths' => '/media/Movies/A/A.en.srt', 'runAll' => '1']];
    }

    /**
     * A runAll that spells neither true nor false is refused naming the field.
     *
     * @param mixed $runAll
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableRunAll')]
    public function testAScriptTriggerRefusesARunAllThatIsNotABoolean(mixed $runAll): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['runAll' => $runAll], ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame([400, 'runAll', 'invalid'], [$response->getStatusCode(), JsonPointer::at($problem, '/errors/0/field'), JsonPointer::at($problem, '/errors/0/code')]);
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableRunAll(): iterable
    {
        yield 'a word' => ['yes'];
        yield 'a list' => [['true']];
        yield 'a number other than 0 and 1' => [2];
    }

    /**
     * A JSON body's runAll is a boolean, as `POST /api/v1/jobs` reads it, and the text a form
     * field may spell it with is refused there.
     *
     * @param mixed $runAll
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('jsonRunAllText')]
    public function testAScriptTriggersJsonRunAllIsReadAsTheApiReadsIt(mixed $runAll): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], ['Content-Type' => 'application/json'], ['runAll' => $runAll], ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame([400, 'runAll', 'invalid'], [$response->getStatusCode(), JsonPointer::at($problem, '/errors/0/field'), JsonPointer::at($problem, '/errors/0/code')]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function jsonRunAllText(): iterable
    {
        yield 'the text true' => ['true'];
        yield 'the integer 1' => [1];
    }

    /**
     * A script that sends `options.run_all` or `options.scan_gates` is refused before it
     * queues, as `POST /api/v1/jobs` refuses it, and the message names what to send instead.
     *
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('launchKeysInOptions')]
    public function testAScriptTriggerRefusesALaunchKeyInOptions(array $body, string $field, string $sendInstead): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::scan('scan'));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], $body, ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame([400, 'validation_failed', $field, 'unknown_field'], [$response->getStatusCode(), $problem['code'] ?? null, JsonPointer::at($problem, '/errors/0/field'), JsonPointer::at($problem, '/errors/0/code')]);
        self::assertStringContainsString($sendInstead, JsonPointer::string($problem, '/errors/0/message'));
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function launchKeysInOptions(): iterable
    {
        yield 'run_all as a form field' => [['options' => ['run_all' => 'true']], 'options.run_all', 'Send runAll true'];
        yield 'run_all beside runAll' => [['runAll' => 'true', 'options' => ['run_all' => 'true']], 'options.run_all', 'Send runAll true'];
        yield 'scan_gates' => [['runAll' => 'true', 'options' => ['scan_gates' => 'scan-and-update']], 'options.scan_gates', 'launch the scan task that runs it'];
    }

    /** A script trigger for Library Scan whose preset gives it no library is refused before it queues. */
    public function testAScriptTriggerForAScanWithNoScopeIsRefused(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::scan('scan'));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], [], ['uid' => self::UID]));

        $problem = json_decode($response->getBody(), true);
        self::assertIsArray($problem);
        self::assertSame([400, 'targetPaths', 'required'], [$response->getStatusCode(), JsonPointer::at($problem, '/errors/0/field'), JsonPointer::at($problem, '/errors/0/code')]);
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** A script trigger for Library Scan whose preset scans every library launches with no paths. */
    public function testAScriptTriggerForAScanWhosePresetRunsEveryLibraryLaunches(): void
    {
        $this->allowAuth();
        $preset = TaskPreset::fromRow(['id' => 4, 'task_key' => TaskKeys::scan('scan'), 'options_json' => '{"run_all":true}'])->getValue();
        self::assertInstanceOf(TaskPreset::class, $preset);
        $this->presets->method('getByIdsOrdered')->willReturn(Result::successWithArray([$preset]));
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [] && $input['run_all'] === false && $input['preset_ids'] === [4]))
            ->willReturn(Result::successWithArray(['job_id' => 65]));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::scan('scan'), [4]);

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], [], ['uid' => self::UID]));

        self::assertSame(202, $response->getStatusCode());
    }

    /** A task that finds its own work, such as a report, runs with no paths and no runAll. */
    public function testAScriptTriggerForATaskThatNeedsNoTargetRunsWithNeither(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === [] && $input['run_all'] === false))
            ->willReturn(Result::successWithArray(['job_id' => 64]));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(\App\Tasks\System\UpdateLibraryStatisticsSystemTask::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], [], ['uid' => self::UID]));

        self::assertSame(202, $response->getStatusCode());
    }

    /** One path sent as a single field is that path, not a missing list. */
    public function testAScriptTriggerTakesASinglePathField(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/media/Movies/A/A.en.srt']))
            ->willReturn(Result::successWithArray(['job_id' => 63]));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => '/media/Movies/A/A.en.srt'], ['uid' => self::UID]));

        self::assertSame(202, $response->getStatusCode());
    }

    /**
     * An empty placeholder sends `targetPaths` naming nothing. That is refused rather than
     * read as a whole-library run.
     *
     * @param mixed $targetPaths
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyTargetPaths')]
    public function testAScriptTriggerRefusesTargetPathsNamingNoFile(mixed $targetPaths): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => $targetPaths], ['uid' => self::UID]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes());
    }

    /** @return iterable<string, array{mixed}> */
    public static function emptyTargetPaths(): iterable
    {
        yield 'empty field' => [''];
        yield 'blank list entry' => [['  ']];
        yield 'empty list' => [[]];
    }

    /** An empty list beside runAll is still an empty placeholder, refused as one. */
    public function testAScriptTriggerRefusesAnEmptyListBesideRunAll(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => [], 'runAll' => true], ['uid' => self::UID]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"code":"empty"', $response->getBody());
    }

    /**
     * A command run where nothing fills its placeholder, such as the wizard's Bazarr command
     * pasted into a shell, sends the placeholder itself. It is refused as the placeholder it
     * is, and never reaches the launch, whose library check would call it a path.
     *
     * @param mixed $targetPaths
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreplacedPlaceholders')]
    public function testAScriptTriggerRefusesAPlaceholderThatWasNotReplaced(mixed $targetPaths, string $placeholder): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => $targetPaths], ['uid' => self::UID]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"code":"placeholder"', $response->getBody());
        $reason = 'The request named ' . $placeholder . ' rather than a file, because the calling app left its placeholder in place.';
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame([$reason], array_column($this->receipts, 'reason'));
        self::assertSame(
            ['Trigger "Sonarr imports" rejected a script request because it named a placeholder rather than a path. ' . $reason],
            array_column($this->recordedEvents, 'message'),
        );
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unreplacedPlaceholders(): iterable
    {
        yield 'Bazarr placeholder as one field' => ['{{subtitles}}', '{{subtitles}}'];
        yield 'Bazarr placeholder in a list' => [['{{subtitles}}'], '{{subtitles}}'];
        yield 'quoted custom placeholder' => [['"{{path}}"'], '{{path}}'];
        yield 'beside a real path' => [['/media/Movies/A/A.en.srt', ' {{ path }} '], '{{ path }}'];
    }

    /** A real path outside every library still reaches the launch and carries its refusal. */
    public function testAScriptTriggerStillReportsARealPathOutsideEveryLibrary(): void
    {
        $this->allowAuth();
        $refusal = 'This task only runs on files in your library, and /downloads/A.en.srt is not in it.';
        $this->lifecycle->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/downloads/A.en.srt']))
            ->willReturn(Result::invalidArgumentFailure($refusal, \App\Core\Models\LogLevel::Warning));
        $this->trigger(Trigger::SOURCE_SCRIPT, TaskKeys::of(CleanSubtitleFiles::class));

        $response = $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], ['targetPaths' => ['/downloads/A.en.srt']], ['uid' => self::UID]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([$refusal], array_column($this->receipts, 'reason'));
    }

    /** A hand-made Bazarr request with a placeholder for its folder is refused the same way. */
    public function testABazarrWebhookRefusesAPlaceholderThatWasNotReplaced(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->controller->fire($this->bazarrRequest(['path' => '{{directory}}'], taskKey: TaskKeys::of(CleanSubtitleFiles::class)));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"field":"path"', $response->getBody());
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame(
            ['The request named {{directory}} rather than a file, because the calling app left its placeholder in place.'],
            array_column($this->receipts, 'reason'),
        );
    }

    /** The problem names the Bazarr field that carried the placeholder, not the folder's. */
    public function testABazarrWebhookNamesTheFieldThatCarriedThePlaceholder(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->controller->fire($this->bazarrRequest([
            'path'          => '/media/Movies/A',
            'subtitle_path' => '{{subtitles}}',
            'media_path'    => '/media/Movies/A/A.mkv',
        ], taskKey: TaskKeys::of(CleanSubtitleFiles::class)));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"field":"subtitle_path"', $response->getBody());
        self::assertSame(['rejected'], $this->outcomes());
    }

    /**
     * Every request that resolves to a trigger writes exactly one receipt, whatever it led to.
     *
     * @return iterable<string, array{string, string, array<string, mixed>, ?Result<mixed>}>
     */
    public static function oneReceiptPerOutcome(): iterable
    {
        $download = ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']];
        yield 'queued' => ['queued', 'sonarr', $download, Result::successWithArray(['job_id' => 5])];
        yield 'skipped' => ['skipped', 'sonarr', $download, Result::noOp('Already running.')];
        yield 'ignored' => ['ignored', 'sonarr', ['eventType' => 'Rename'], null];
        yield 'test' => ['test', 'sonarr', ['eventType' => 'Test'], null];
        yield 'rejected' => ['rejected', 'sonarr', $download, Result::invalidArgumentFailure('Bad task options.')];
        yield 'script queued' => ['queued', 'script', ['targetPaths' => ['/media/x.mkv']], Result::successWithArray(['job_id' => 6])];
    }

    /**
     * @param array<string, mixed> $body
     * @param Result<mixed>|null $launch
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('oneReceiptPerOutcome')]
    public function testEveryOutcomeWritesOneReceipt(string $outcome, string $source, array $body, ?Result $launch): void
    {
        $this->allowAuth();
        if ($launch !== null) {
            $this->lifecycle->method('launch')->willReturn($launch);
        }
        $this->trigger($source, TaskKeys::of(CleanSubtitleFiles::class));

        $this->controller->fire(new Request('POST', '/hooks/triggers/' . self::UID, [], [], $body, ['uid' => self::UID]));

        self::assertSame([$outcome], $this->outcomes());
    }

    public function testConnectionTestRejectsUnsetTaskOptionsAndRecordsTheReason(): void
    {
        $this->allowAuth();
        $this->lifecycle->expects(self::never())->method('launch');
        $response = $this->controller->fire($this->request(['eventType' => 'Test'], ['task_key' => TaskKeys::of(AddReleaseGroupTags::class)]));
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('validation_failed', $response->getBody());
        $reason = 'Add Release Group Tags requires Release Groups to Tag.';
        self::assertStringContainsString($reason, $response->getBody());
        self::assertSame(['rejected'], $this->outcomes());
        self::assertSame('Test', $this->receipts[0]['event']);
        self::assertSame(0, $this->receipts[0]['paths']);
        self::assertSame(NameMark::fromStars('*Add Release Group Tags* requires *Release Groups to Tag*.'), $this->receipts[0]['reason'], 'The receipt keeps the marks the Activity page draws.');
        self::assertNull($this->receipts[0]['job']);
    }

}
