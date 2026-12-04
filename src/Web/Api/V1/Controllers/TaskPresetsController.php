<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetEditor;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\MergePatch;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Resources\OptionKeys;
use App\Web\Api\V1\Resources\TaskPresetResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/task-presets`: the named option sets of tasks, by uid, and creating, editing and
 * deleting them.
 *
 * Every write goes through {@see TaskPresetEditor} or {@see TaskPresetRepository}, the
 * services the Task Dashboard's preset dialogs call, so a preset saved here and one saved
 * in the UI are checked the same way. A built-in preset is read only.
 */
final class TaskPresetsController
{
    public const string SCOPE_READ = 'tasks:read';

    public const string SCOPE_MANAGE = 'tasks:manage';

    /** The fields `POST /api/v1/task-presets` takes. */
    private const array CREATE_FIELDS = ['name', 'taskKey', 'description', 'options'];

    /** The fields `PATCH /api/v1/task-presets/{uid}` takes. A preset keeps its task. */
    private const array UPDATE_FIELDS = ['name', 'description', 'options'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TaskPresetEditor $taskPresetEditor,
        private readonly TaskRegistry $taskRegistry,
        private readonly V1TaskOptions $taskOptions,
        private readonly OptionKeys $optionKeys,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/task-presets`, ordered by id and filtered by `taskKey`. */
    public function list(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['taskKey'], null, offersTotal: true);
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

        $all = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return V1Read::failed($request, 'task presets');
        }
        $taskKey = $request->getStringQueryOrNull('taskKey');
        $matching = array_values(array_filter(
            $all->getValue(),
            static fn(TaskPreset $preset): bool => $preset->uid !== null && ($taskKey === null || $preset->taskKey === $taskKey),
        ));
        usort($matching, static fn(TaskPreset $a, TaskPreset $b): int => $a->id <=> $b->id);
        $after = array_values(array_filter($matching, static fn(TaskPreset $preset): bool => $preset->id > $afterId));
        [$rows, $block] = Page::fromFetched(
            $page,
            array_slice($after, 0, $page->fetchLimit()),
            static fn(TaskPreset $preset): array => ['id' => $preset->id],
            $page->includeTotal ? count($matching) : null,
        );

        return V1Responder::collection($request, array_map($this->presetAnswer(...), $rows), $block);
    }

    /** `GET /api/v1/task-presets/{uid}`. */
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
        $preset = $this->findPreset($request);

        return $preset instanceof Response ? $preset : V1Responder::data($request, $this->presetAnswer($preset));
    }

    /**
     * `POST /api/v1/task-presets` stores a preset of `taskKey`. Absent options are the task's
     * defaults, and a blank name is built from the task's label and the time.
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
        $body = JsonBody::fromRequest($request, self::CREATE_FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        $fields->require('taskKey');
        $taskKey = $fields->string('taskKey');
        $name = $fields->string('name');
        $description = $fields->string('description');
        $options = $fields->object('options');
        $problem = $fields->problem();
        if ($problem !== null || $taskKey === null) {
            return V1Responder::problem($request, $problem ?? Problem::invalidField('/taskKey', 'required', 'taskKey is required.'));
        }
        $options = $this->checkedOptions($taskKey, $options);
        if ($options instanceof Problem) {
            return V1Responder::problem($request, $options);
        }

        $created = $this->taskPresetEditor->create($taskKey, $name ?? '', $description ?? '', $options);
        if ($created->isFailure()) {
            return $this->refused($request, $created);
        }
        $preset = $this->taskPresetRepository->getById($created->getValue())->log($this->resultHandler, __METHOD__);
        if ($preset->isFailure() || $preset->getValue()->uid === null) {
            return V1Read::failed($request, 'task preset');
        }

        return V1Responder::data($request, $this->presetAnswer($preset->getValue()), 201)
            ->withHeader('Location', '/api/v1/task-presets/' . $preset->getValue()->uid);
    }

    /**
     * `PATCH /api/v1/task-presets/{uid}`, a JSON Merge Patch of the name, the description and
     * the options. An option the patch sets to null leaves the preset, so a run takes it from
     * the tiers below.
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
        $body = JsonBody::fromRequest($request, self::UPDATE_FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        $name = $fields->string('name');
        $description = $fields->string('description');
        $options = $fields->object('options');
        if ($fields->isNull('name')) {
            return V1Responder::problem($request, Problem::invalidField('/name', 'required', 'name cannot be cleared.'));
        }
        if ($fields->isNull('options')) {
            return V1Responder::problem($request, Problem::invalidField('/options', 'invalid', 'options cannot be cleared. Set an option to null to return it to its default.'));
        }
        $problem = $fields->problem();
        if ($problem !== null) {
            return V1Responder::problem($request, $problem);
        }
        $preset = $this->findPreset($request);
        if ($preset instanceof Response) {
            return $preset;
        }
        if ($preset->isBuiltIn()) {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, sprintf('%s is a built-in preset, which is read only.', $preset->presetName)));
        }
        $options = $this->checkedOptions($preset->taskKey, $options, patch: true);
        if ($options instanceof Problem) {
            return V1Responder::problem($request, $options);
        }

        $updated = $this->taskPresetEditor->update(
            $preset->id,
            $name,
            $fields->has('description') ? ($description ?? '') : null,
            $options === null ? null : MergePatch::apply($preset->options, $options),
        );
        if ($updated->isFailure()) {
            return $this->refused($request, $updated);
        }
        $reread = $this->taskPresetRepository->getById($preset->id)->log($this->resultHandler, __METHOD__);
        if ($reread->isFailure()) {
            return V1Read::failed($request, 'task preset');
        }

        return V1Responder::data($request, $this->presetAnswer($reread->getValue()));
    }

    /**
     * `DELETE /api/v1/task-presets/{uid}`. A built-in preset, and a preset a schedule or a
     * trigger uses, is refused.
     */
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
        $preset = $this->findPreset($request);
        if ($preset instanceof Response) {
            return $preset;
        }

        $deleted = $this->taskPresetRepository->deletePreset($preset->id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailureOrNoOp()) {
            // A delete takes no body, so a refusal is the preset's state rather than a bad field.
            return V1Responder::problem($request, new Problem(
                $deleted->isInvalidArgumentFailure() ? ErrorCode::Conflict : ErrorCode::InternalError,
                ReaderMessage::of($deleted),
            ));
        }

        return V1Responder::noContent($request);
    }

    /** The preset the route's uid names, or the response that says why there is none. */
    private function findPreset(Request $request): TaskPreset|Response
    {
        $uid = $request->getStringRoute('uid');
        $all = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return V1Read::failed($request, 'task preset');
        }
        foreach ($all->getValue() as $preset) {
            if ($preset->uid === $uid) {
                return $preset;
            }
        }

        return V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No task preset has the uid %s.', $uid)));
    }

    /**
     * The options as the preset stores them, or the problem naming each one the task does not
     * declare, whose key names nothing here, or whose value is not of its type. A request that
     * names an unknown task is answered by the editor.
     *
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>|Problem|null
     */
    private function checkedOptions(string $taskKey, ?array $options, bool $patch = false): array|Problem|null
    {
        $definition = $this->taskRegistry->get(trim($taskKey));

        return $definition === null || $options === null ? $options : $this->taskOptions->checked($definition, $options, $patch);
    }

    /**
     * A preset as v1 answers it, its libraries and connections named by key.
     *
     * @return array<string, mixed>
     */
    private function presetAnswer(TaskPreset $preset): array
    {
        return TaskPresetResource::toArray($preset, $this->optionKeys->toCaller($preset->taskKey, $preset->options));
    }

    /** @param Result<mixed> $refusal */
    private function refused(Request $request, Result $refusal): Response
    {
        return V1Responder::problem($request, new Problem(
            $refusal->isInvalidArgumentFailure() ? ErrorCode::ValidationFailed : ErrorCode::InternalError,
            ReaderMessage::of($refusal),
        ));
    }
}
