<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTaskRefusal;
use App\Tasks\Triggers\TriggerUid;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Resources\TriggerResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/triggers`: the stored triggers, and creating, editing and deleting them. An app
 * fires one at its hook under `/hooks/triggers/`. Every write goes through
 * {@see TriggerRepository}, which Settings, Triggers saves through and which validates it.
 */
final class TriggersController
{
    public const string SCOPE_READ = 'tasks:read';

    public const string SCOPE_MANAGE = 'tasks:manage';

    /** The fields `POST /api/v1/triggers` and `PATCH /api/v1/triggers/{uid}` take. */
    private const array FIELDS = ['name', 'source', 'taskKey', 'presetUids', 'enabled'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly TriggerRepository $triggerRepository,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TriggerResource $triggerResource,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** `GET /api/v1/triggers`, ordered by id. */
    public function list(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null, offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $page = $collection->page;
        $afterId = 0;
        if ($page->after !== null) {
            $afterId = Cast::toPositiveIntOrNull($page->after['id'] ?? null);
            if ($afterId === null) {
                return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
            }
        }

        $all = $this->triggerRepository->listAll()->log($this->resultHandler, __METHOD__);
        $presetUids = $this->presetUids();
        if ($all->isFailure() || $presetUids instanceof Problem) {
            return V1Read::failed($request, 'triggers');
        }
        $triggers = array_values(array_filter($all->getValue(), static fn(Trigger $trigger): bool => $trigger->id > $afterId));
        usort($triggers, static fn(Trigger $a, Trigger $b): int => $a->id <=> $b->id);
        [$rows, $block] = Page::fromFetched(
            $page,
            array_slice($triggers, 0, $page->fetchLimit()),
            static fn(Trigger $trigger): array => ['id' => $trigger->id],
            $page->includeTotal ? count($all->getValue()) : null,
        );

        return V1Responder::collection($request, array_map(
            fn(Trigger $trigger): array => $this->triggerResource->toArray($trigger, $presetUids),
            $rows,
        ), $block);
    }

    /** `GET /api/v1/triggers/{uid}`. */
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
        $found = $this->find($request);
        if ($found instanceof Response) {
            return $found;
        }
        $presetUids = $this->presetUids();
        if ($found->isFailure() || $presetUids instanceof Problem) {
            return V1Read::failed($request, 'trigger');
        }

        return V1Responder::data($request, $this->triggerResource->toArray($found->getValue(), $presetUids));
    }

    /**
     * `POST /api/v1/triggers` stores a trigger, enabled unless `enabled` says otherwise. It
     * has no token until Settings, Triggers chooses one, because tokens are not a v1
     * resource, and it cannot fire until then.
     */
    public function create(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_MANAGE);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->createOnce($request, $caller));
    }

    /** The work of {@see create()}, which runs once per `Idempotency-Key`. */
    private function createOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::fromRequest($request, self::FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        foreach (['name', 'source', 'taskKey'] as $required) {
            $fields->require($required);
        }
        $name = $fields->string('name');
        $source = $fields->string('source');
        $taskKey = $fields->string('taskKey');
        $uids = $fields->stringList('presetUids');
        $enabled = $fields->bool('enabled');
        $problem = $fields->problem();
        if ($problem !== null || $name === null || $source === null || $taskKey === null) {
            return V1Responder::problem($request, $problem ?? new Problem(ErrorCode::ValidationFailed, 'name, source, and taskKey are required.'));
        }
        $presetUids = $this->presetUids();
        if ($presetUids instanceof Problem) {
            return V1Responder::problem($request, $presetUids);
        }
        $presetIds = self::presetIds($uids ?? [], $presetUids);
        if ($presetIds instanceof Problem) {
            return V1Responder::problem($request, $presetIds);
        }

        $created = $this->triggerRepository->create($name, trim($source), trim($taskKey), $presetIds, null, $enabled ?? true)
            ->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return $this->refused($request, $created);
        }

        return $this->answer($request, $created->getValue(), 201);
    }

    /**
     * `PATCH /api/v1/triggers/{uid}`, a JSON Merge Patch of the name, source, task, presets and
     * whether the trigger is enabled. The trigger keeps its token. A patch that would leave on a
     * trigger whose task a trigger can no longer start is refused with the sentence the Triggers
     * page shows, and writes nothing, because the trigger would be turned off without a word: one
     * that turns it on, and one that gives such a task to a trigger that is on and does not say
     * `enabled: false`.
     */
    public function update(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_MANAGE);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::fromRequest($request, self::FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        $name = $fields->string('name');
        $source = $fields->string('source');
        $taskKey = $fields->string('taskKey');
        $uids = $fields->stringList('presetUids');
        $enabled = $fields->bool('enabled');
        foreach (['name', 'source', 'taskKey', 'enabled'] as $kept) {
            if ($fields->isNull($kept)) {
                return V1Responder::problem($request, Problem::invalidField('/' . $kept, 'required', sprintf('%s cannot be cleared.', $kept)));
            }
        }
        $problem = $fields->problem();
        if ($problem !== null) {
            return V1Responder::problem($request, $problem);
        }
        $found = $this->find($request);
        if ($found instanceof Response) {
            return $found;
        }
        $presetUids = $this->presetUids();
        if ($found->isFailure() || $presetUids instanceof Problem) {
            return V1Read::failed($request, 'trigger');
        }
        $trigger = $found->getValue();
        $presetIds = $fields->has('presetUids') ? self::presetIds($uids ?? [], $presetUids) : $trigger->presetIds;
        if ($presetIds instanceof Problem) {
            return V1Responder::problem($request, $presetIds);
        }
        $newTaskKey = trim($taskKey ?? $trigger->taskKey);
        $isOn = $trigger->isEnabled && TriggerTaskRefusal::forTask($this->taskRegistry, $trigger->taskKey) === '';
        // A refused patch stores nothing, so one that changes the task says the trigger keeps its
        // task, and one that only turns the trigger on says it stays off.
        $taskRefusal = $newTaskKey !== $trigger->taskKey
            ? TriggerTaskRefusal::forNewTask($this->taskRegistry, $newTaskKey)
            : TriggerTaskRefusal::forTask($this->taskRegistry, $newTaskKey);
        if ($taskRefusal !== '' && ($enabled ?? $isOn)) {
            return V1Responder::problem($request, new Problem(ErrorCode::ValidationFailed, $taskRefusal));
        }

        $updated = $this->triggerRepository->update(
            $trigger->id,
            $name ?? $trigger->name,
            trim($source ?? $trigger->source),
            trim($taskKey ?? $trigger->taskKey),
            $presetIds,
            $trigger->tokenId,
        )->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return $this->refused($request, $updated);
        }
        // The trigger is compared as it read before the patch, because one that read off for its
        // task holds a stored switch that is still on, and the update above turned that off.
        if ($enabled !== null && $enabled !== $isOn) {
            $written = $this->triggerRepository->setEnabled($trigger->id, $enabled)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $this->refused($request, $written);
            }
        }

        return $this->answer($request, $trigger->id, 200);
    }

    /** `DELETE /api/v1/triggers/{uid}` deletes a trigger and its activity. Its hook then answers 404. */
    public function delete(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_MANAGE);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $found = $this->find($request);
        if ($found instanceof Response) {
            return $found;
        }
        if ($found->isFailure()) {
            return V1Read::failed($request, 'trigger');
        }
        $deleted = $this->triggerRepository->delete($found->getValue()->id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return V1Responder::problem($request, new Problem(ErrorCode::InternalError, ReaderMessage::of($deleted)));
        }

        return V1Responder::noContent($request);
    }

    /**
     * The row ids of the presets `$uids` names, in its order.
     *
     * @param list<string> $uids
     * @param array<int, string> $presetUids Every preset's uid, keyed by its row id.
     * @return list<int>|Problem
     */
    private static function presetIds(array $uids, array $presetUids): array|Problem
    {
        $idsByUid = array_flip($presetUids);
        $ids = [];
        foreach ($uids as $uid) {
            if (!isset($idsByUid[$uid])) {
                return Problem::invalidField('/presetUids', 'unknown_value', sprintf('No task preset has the uid %s.', $uid));
            }
            $ids[] = $idsByUid[$uid];
        }

        return $ids;
    }

    /** @param Result<mixed> $refusal */
    private function refused(Request $request, Result $refusal): Response
    {
        if ($refusal->isFileNotFoundFailure()) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, ReaderMessage::of($refusal)));
        }

        return V1Responder::problem($request, new Problem(
            $refusal->isInvalidArgumentFailure() ? ErrorCode::ValidationFailed : ErrorCode::InternalError,
            ReaderMessage::of($refusal),
        ));
    }

    /** The trigger as it now stands. A create adds its `Location`. */
    private function answer(Request $request, int $id, int $status): Response
    {
        $found = $this->triggerRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $presetUids = $this->presetUids();
        if ($found->isFailure() || $presetUids instanceof Problem) {
            return V1Read::failed($request, 'trigger');
        }
        $response = V1Responder::data($request, $this->triggerResource->toArray($found->getValue(), $presetUids), $status);

        return $status === 201 ? $response->withHeader('Location', '/api/v1/triggers/' . $found->getValue()->uid) : $response;
    }

    /**
     * The read of the trigger the route's uid names, or the `404` when none has it. A read that
     * failed comes back as it is, for the caller to answer.
     *
     * @return Result<Trigger>|Response
     */
    private function find(Request $request): Result|Response
    {
        $uid = $request->getStringRoute('uid');
        $found = TriggerUid::isValid($uid) ? $this->triggerRepository->getByUid($uid)->log($this->resultHandler, __METHOD__) : null;

        return $found === null || $found->isFileNotFoundFailure()
            ? V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No trigger has the uid %s.', $uid)))
            : $found;
    }

    /** @return array<int, string>|Problem Every preset's uid, keyed by its row id. */
    private function presetUids(): array|Problem
    {
        $loaded = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The task presets could not be read. The log names the request ID.');
        }
        $uids = [];
        foreach ($loaded->getValue() as $preset) {
            if ($preset->uid !== null) {
                $uids[$preset->id] = $preset->uid;
            }
        }

        return $uids;
    }
}
