<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\IncludeSpec;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\TaskResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/tasks`: the tasks a job can run, each named by its key, which never changes.
 */
final class TasksController
{
    public const string SCOPE_READ = 'tasks:read';

    private const array INCLUDES = ['presets'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TaskResource $taskResource,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/tasks`, ordered by key. */
    public function list(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null, includes: self::INCLUDES, offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $page = $collection->page;
        $include = $collection->include;
        $after = null;
        if ($page->after !== null) {
            $after = $page->after['key'] ?? null;
            if (!is_string($after) || $after === '') {
                return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
            }
        }

        $offered = $this->offered();
        $definitions = [];
        foreach ($offered as $definition) {
            if ($after === null || strcmp($definition->getKey(), $after) > 0) {
                $definitions[] = $definition;
            }
        }
        usort($definitions, static fn(TaskDefinition $a, TaskDefinition $b): int => strcmp($a->getKey(), $b->getKey()));
        [$rows, $block] = Page::fromFetched(
            $page,
            array_slice($definitions, 0, $page->fetchLimit()),
            static fn(TaskDefinition $definition): array => ['key' => $definition->getKey()],
            $page->includeTotal ? count($offered) : null,
        );

        $presets = $include->has('presets') ? $this->presetsByTask() : null;
        if ($presets instanceof Problem) {
            return V1Responder::problem($request, $presets);
        }

        return V1Responder::collection($request, array_map(
            fn(TaskDefinition $definition): array => $this->taskResource->toArray($definition, $presets === null ? null : ($presets[$definition->getKey()] ?? [])),
            $rows,
        ), $block);
    }

    /** `GET /api/v1/tasks/{key}`. */
    public function get(Request $request): Response
    {
        $caller = $this->auth->authorize($request, self::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, ['include']);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $include = IncludeSpec::fromRequest($request, self::INCLUDES);
        if ($include instanceof Problem) {
            return V1Responder::problem($request, $include);
        }

        $key = $request->getStringRoute('key');
        $definition = $this->taskRegistry->get($key);
        if ($definition === null || !$definition->startsFromAnotherApp()) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, $this->taskRegistry->retiredRefusal($key) ?? sprintf('No task has the key %s.', $key)));
        }

        $presets = $include->has('presets') ? $this->presetsByTask() : null;
        if ($presets instanceof Problem) {
            return V1Responder::problem($request, $presets);
        }

        return V1Responder::data($request, $this->taskResource->toArray($definition, $presets === null ? null : ($presets[$key] ?? [])));
    }

    /**
     * The tasks a launch may name: what Run Task and a trigger start, and the scan tasks. Upkeep
     * the app runs itself, and a file operation with an endpoint of its own, are left out.
     *
     * @return list<TaskDefinition>
     */
    private function offered(): array
    {
        return array_values(array_filter($this->taskRegistry->all(), static fn(TaskDefinition $definition): bool => $definition->startsFromAnotherApp()));
    }

    /** @return array<string, list<TaskPreset>>|Problem */
    private function presetsByTask(): array|Problem
    {
        $loaded = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The task presets could not be read. The log names the request ID.');
        }
        $byTask = [];
        foreach ($loaded->getValue() as $preset) {
            $byTask[$preset->taskKey][] = $preset;
        }

        return $byTask;
    }
}
