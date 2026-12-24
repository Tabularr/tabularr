<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPauseReason;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistoryFilter;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\FileRestoreSystemTask;
use App\Tasks\User\Manage\MoveToTrash;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\LaunchScope;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Resources\ApiWord;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/jobs`: the runs of tasks, newest first, and launching, canceling and retrying them.
 *
 * Every launch, cancel and retry goes through {@see TaskLifecycleService}, the service the
 * Task Dashboard calls, so a job started here and one started in the UI behave the same. A
 * request that starts work answers `202` with the job and a `Location` naming it, and never
 * waits for the run.
 */
final class JobsController
{
    public const string SCOPE_READ = 'tasks:read';

    public const string SCOPE_RUN = 'tasks:run';

    /** The fields `POST /api/v1/jobs` takes. */
    private const array LAUNCH_FIELDS = ['taskKey', 'presetUids', 'targetPaths', 'runAll', 'options', 'triggerSource'];

    /** The trigger source a launch records when the caller names none. */
    private const string DEFAULT_TRIGGER_SOURCE = 'external';

    /** The longest `triggerSource` label, which the jobs page and a notification's Started By show. */
    private const int TRIGGER_SOURCE_MAX_LENGTH = 64;

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly TaskJobRepository $taskJobRepository,
        private readonly TaskLifecycleService $taskLifecycleService,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly V1TaskOptions $taskOptions,
        private readonly CallerPathTranslator $callerPathTranslator,
        private readonly JobResource $jobResource,
        private readonly V1JobAnswer $jobAnswer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** `GET /api/v1/jobs`, filtered by `status` and `triggerSource`. */
    public function list(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['status', 'triggerSource'], null, offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $page = $collection->page;
        $status = $request->getStringQueryOrNull('status');
        if ($status !== null && JobLifecycle::tryFrom($status) === null) {
            $statuses = implode(', ', array_map(static fn(JobLifecycle $case): string => $case->value, JobLifecycle::cases()));
            return V1Responder::problem($request, Problem::invalidField('status', 'unknown_value', sprintf('status takes %s.', $statuses)));
        }
        $beforeId = null;
        if ($page->after !== null) {
            $beforeId = Cast::toPositiveIntOrNull($page->after['id'] ?? null);
            if ($beforeId === null) {
                return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
            }
        }

        $source = $request->getStringQueryOrNull('triggerSource');
        $filter = new TaskHistoryFilter($status, $source === null ? null : ApiWord::storedSource($source), showReviewed: true);
        $jobs = $this->taskJobRepository->listBeforeId($filter, $beforeId, $page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($jobs->isFailure()) {
            return V1Read::failed($request, 'jobs');
        }
        $total = null;
        if ($page->includeTotal) {
            // The status and trigger source indexes answer a filtered count in milliseconds.
            $counted = $this->taskJobRepository->countHistory($filter)->log($this->resultHandler, __METHOD__);
            if ($counted->isFailure()) {
                return V1Read::failed($request, 'jobs');
            }
            $total = $counted->getValue();
        }
        [$rows, $block] = Page::fromFetched($page, $jobs->getValue(), static fn(TaskJob $job): array => ['id' => $job->id], $total);

        return V1Responder::collection($request, array_map($this->jobResource->toArray(...), $rows), $block);
    }

    /** `GET /api/v1/jobs/{id}`. */
    public function get(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }

        $job = $this->jobAnswer->job($request->getStrictRouteId() ?? 0);

        return $job instanceof Problem
            ? V1Responder::problem($request, $job)
            : V1Responder::data($request, $this->jobResource->toArray($job));
    }

    /**
     * `POST /api/v1/jobs` launches a task by `taskKey` or by ordered `presetUids`.
     *
     * Naming `targetPaths` records that the caller has finished writing those files, which is
     * what asking to process them now means. That writer handover is derived from the request
     * and never read from it, and it is withdrawn when a file changes after the launch. A
     * launch with `runAll` runs the task over its whole scope and declares nothing. A task
     * that needs a target is refused when the launch sends neither, see {@see LaunchScope}.
     */
    public function launch(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_RUN);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->launchOnce($request, $caller));
    }

    /** The work of {@see launch()}, which runs once per `Idempotency-Key`. */
    private function launchOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::fromRequest($request, self::LAUNCH_FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $input = $this->launchInput($body, $caller);
        if ($input instanceof Problem) {
            return V1Responder::problem($request, $input);
        }

        $launched = $this->taskLifecycleService->launch($input)->asAnswer()->log($this->resultHandler, __METHOD__);

        return $this->jobAnswer->launched($request, $launched);
    }

    /**
     * `POST /api/v1/jobs/{id}/cancel` asks a job to stop, and answers the job as it then stands.
     *
     * A run of a task the API does not start is not stopped here either, because a token that
     * may not start Install Update, Empty Trash, or Change Media Location would otherwise
     * end one partway. A person stops such a run on the Tasks page.
     */
    public function cancel(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_RUN);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::optionalFromRequest($request, []);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $id = $request->getStrictRouteId() ?? 0;
        $job = $this->jobAnswer->job($id);
        if ($job instanceof Problem) {
            return V1Responder::problem($request, $job);
        }

        $definition = $this->taskRegistry->get($job->taskKey);
        if ($definition !== null && !$definition->startsFromAnotherApp()) {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, sprintf(
                NameMark::fromStars('The API does not stop %s, because it is not a task that *Run Task* or a trigger starts. Stop it on the *Tasks* page of Tabularr.'),
                $definition->getLabel(),
            )));
        }

        $canceled = $this->taskLifecycleService->cancel($id)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($canceled->isFailure()) {
            $this->logger->notice('The API could not cancel job #' . $id . ': ' . $canceled->getMessage(), LogCategory::forClass(self::class));
            return V1Responder::problem($request, $canceled->getFailureReason() === WorkPauseReason::DatabaseCompaction
                ? new Problem(ErrorCode::Unavailable, 'Tabularr is compacting its database, so it cannot cancel this task until that has finished. The task goes on. Send the request again after the time in Retry-After.', retryAfterSeconds: SettingsRegistry::API_COMPACTION_RETRY_AFTER_SECONDS)
                : new Problem(ErrorCode::InternalError, ReaderMessage::of($canceled)));
        }
        $job = $this->jobAnswer->job($id);

        return $job instanceof Problem
            ? V1Responder::problem($request, $job)
            : V1Responder::data($request, $this->jobResource->toArray($job));
    }

    /**
     * `POST /api/v1/jobs/{id}/retry` runs a finished job again, and answers the new job. The
     * retry records the origin `external`, as `POST /api/v1/jobs` does.
     */
    public function retry(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_RUN);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->retryOnce($request, $caller));
    }

    /** The work of {@see retry()}, which runs once per `Idempotency-Key`. */
    private function retryOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::optionalFromRequest($request, []);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $id = $request->getStrictRouteId() ?? 0;
        $job = $this->jobAnswer->job($id);
        if ($job instanceof Problem) {
            return V1Responder::problem($request, $job);
        }
        $definition = $this->taskRegistry->get($job->taskKey);
        if ($definition !== null && !$definition->startsFromAnotherApp()) {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, self::notOffered($definition)));
        }

        // The stored paths were translated when the job was created, so they are not
        // translated again. The retry is an API call's run, as a launch here is.
        $retried = $this->taskLifecycleService->retry($id, self::DEFAULT_TRIGGER_SOURCE)->asAnswer()->log($this->resultHandler, __METHOD__);

        return $this->jobAnswer->launched($request, $retried);
    }

    /**
     * The launch input a `POST /api/v1/jobs` body asks for, or the problem that refuses it.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>|Problem
     */
    private function launchInput(array $body, V1Caller $caller): array|Problem
    {
        $taskKey = $body['taskKey'] ?? '';
        if (!is_string($taskKey)) {
            return Problem::invalidField('/taskKey', 'invalid', 'taskKey is a task key, eight hex digits.');
        }
        $presets = $this->presets($body['presetUids'] ?? []);
        if ($presets instanceof Problem) {
            return $presets;
        }
        $presetIds = array_values(array_unique(array_map(static fn(TaskPreset $preset): int => $preset->id, $presets)));
        if (trim($taskKey) === '' && $presetIds === []) {
            return Problem::invalidField('/taskKey', 'required', 'Name a task with taskKey or presets with presetUids.');
        }

        $rawPaths = $body['targetPaths'] ?? null;
        if ($rawPaths !== null && !is_array($rawPaths)) {
            return Problem::invalidField('/targetPaths', 'invalid', 'targetPaths is a list of paths.');
        }
        $named = CallerPathTranslator::namedPaths($rawPaths);
        if ($named === null) {
            return Problem::invalidField('/targetPaths', 'empty', LaunchScope::EMPTY_PATHS);
        }
        $runAll = $body['runAll'] ?? false;
        if (!is_bool($runAll)) {
            return Problem::invalidField('/runAll', 'invalid', 'runAll is true or false.');
        }
        $options = $body['options'] ?? [];
        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            return Problem::invalidField('/options', 'invalid', 'options is an object of option keys and values.');
        }
        $optionRefusal = LaunchScope::optionRefusal($options, '/');
        if ($optionRefusal !== null) {
            return $optionRefusal;
        }
        /** @var array<string, mixed> $options */
        // The presets name the task when the body names presets, as the launch reads them.
        $definition = $this->taskRegistry->get($presets !== [] ? $presets[0]->taskKey : trim($taskKey));
        $checked = $definition === null ? $options : $this->taskOptions->checked($definition, $options);
        if ($checked instanceof Problem) {
            return $checked;
        }
        $options = $checked;
        $scopeRefusal = LaunchScope::refusal($definition, $named !== [], $runAll, '/', $presets, $options);
        if ($scopeRefusal !== null) {
            return $scopeRefusal;
        }
        // A script task that is switched off keeps the engine's sentence, which says why.
        if ($definition === null && $this->taskRegistry->scriptLaunchRefusal(trim($taskKey)) === null) {
            return Problem::invalidField('/taskKey', 'unknown_value', sprintf('No task has the key %s. GET /tasks lists each task\'s key.', trim($taskKey)));
        }
        if ($definition !== null && !$definition->startsFromAnotherApp()) {
            return Problem::invalidField($presets !== [] ? '/presetUids' : '/taskKey', 'not_offered', self::notOffered($definition));
        }
        $targetPaths = $this->callerPathTranslator->toServer($named, $caller->token);

        $triggerSource = $body['triggerSource'] ?? self::DEFAULT_TRIGGER_SOURCE;
        if (!is_string($triggerSource) || mb_strlen(trim($triggerSource)) > self::TRIGGER_SOURCE_MAX_LENGTH || preg_match('/\p{Cc}/u', $triggerSource) === 1) {
            return Problem::invalidField('/triggerSource', 'invalid', sprintf('triggerSource is a label of at most %d characters on one line, such as servarr.', self::TRIGGER_SOURCE_MAX_LENGTH));
        }

        return [
            'task_key'        => trim($taskKey),
            'preset_ids'      => $presetIds,
            'target_paths'    => $targetPaths,
            'run_all'         => $runAll,
            'options'         => $options,
            'trigger_source'  => trim($triggerSource) !== '' ? trim($triggerSource) : self::DEFAULT_TRIGGER_SOURCE,
            // The route decides how the run behaves, and the caller's label only names it.
            'origin'          => self::DEFAULT_TRIGGER_SOURCE,
            'writer_handover' => $targetPaths !== [],
        ];
    }

    /**
     * Why a launch or a retry through the API does not start this task. A file operation with an
     * endpoint of its own names it, because that endpoint asks for its own scope.
     */
    private static function notOffered(TaskDefinition $definition): string
    {
        $endpoint = match ($definition->getClassName()) {
            MoveToTrash::class => ' POST /api/v1/files/{id}/trash moves a file to the trash.',
            FileRestoreSystemTask::class => ' POST /api/v1/files/{id}/restore restores an ended version.',
            default => '',
        };

        return sprintf(NameMark::fromStars('The API does not start %s, which is not a task *Run Task* or a trigger starts. GET /tasks lists the tasks it starts.%s'), $definition->getLabel(), $endpoint);
    }

    /**
     * The presets `presetUids` names, in its order.
     *
     * @return list<TaskPreset>|Problem
     */
    private function presets(mixed $raw): array|Problem
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return Problem::invalidField('/presetUids', 'invalid', 'presetUids is a list of task preset uids.');
        }
        if ($raw === []) {
            return [];
        }
        $loaded = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The task presets could not be read. The log names the request ID.');
        }
        $byUid = [];
        foreach ($loaded->getValue() as $preset) {
            if ($preset->uid !== null) {
                $byUid[$preset->uid] = $preset;
            }
        }

        $presets = [];
        foreach ($raw as $uid) {
            if (!is_string($uid) || !isset($byUid[$uid])) {
                return Problem::invalidField('/presetUids', 'unknown_value', sprintf('No task preset has the uid %s.', Cast::toString($uid)));
            }
            $presets[] = $byUid[$uid];
        }

        return $presets;
    }
}
