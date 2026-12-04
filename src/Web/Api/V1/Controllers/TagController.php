<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagDeleteService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Queries\TagQuery;
use App\Web\Api\V1\Queries\TagRecord;
use App\Web\Api\V1\Resources\TagResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/tags`: the app's title tags, and creating, editing and deleting one.
 */
final class TagController
{
    public const array SORTS = ['key', 'name'];

    /** The fields `POST /api/v1/tags` and `PATCH /api/v1/tags/{key}` take. */
    private const array FIELDS = ['name', 'description', 'color', 'icon', 'group', 'archived'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly TagQuery $tags,
        private readonly TitleTagRepository $titleTagRepository,
        private readonly TitleTagService $titleTagService,
        private readonly TagGroupService $groupService,
        private readonly TitleTagDeleteService $deleteService,
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/tags`, with `library:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['archived', 'group'], self::SORTS, 'name', offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $archived = QueryParameters::bool($request, 'archived');
        if ($archived instanceof Problem) {
            return V1Responder::problem($request, $archived);
        }
        $groupId = $this->groupId($request->getStringQueryOrNull('group'), 'group');
        if ($groupId instanceof Problem) {
            return V1Responder::problem($request, $groupId);
        }
        \assert($collection->sort !== null);
        $order = KeysetOrder::build($collection->sort, TagQuery::SORT_EXPRESSIONS, 'tg.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }

        $page = $this->tags->page($archived, $groupId, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        $total = $collection->page->includeTotal ? $this->tags->count($archived, $groupId)->log($this->resultHandler, __METHOD__) : null;
        if ($page->isFailure() || $total?->isFailure() === true) {
            return V1Read::failed($request, 'tags');
        }

        return V1Read::collection(
            $request,
            $collection,
            $page->getValue(),
            static fn(array $entry): array => TagResource::toArray($entry['record']),
            $total?->getValue(),
        );
    }

    /** `GET /api/v1/tags/{key}`, with `library:read`. */
    public function show(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $record = $this->findTag($request);
        if ($record instanceof Response) {
            return $record;
        }
        return V1Responder::data($request, TagResource::toArray($record));
    }

    /**
     * `POST /api/v1/tags`, with `tags:write`: creates a tag, as the media page's New Tag
     * dialog does, and answers it with its `Location`.
     */
    public function create(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'tags:write');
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
        $fields->require('name');
        $name = $fields->string('name');
        $description = $fields->string('description');
        $color = $fields->string('color');
        $icon = $fields->string('icon');
        $group = $fields->string('group');
        $archived = $fields->bool('archived');
        $problem = $fields->problem();
        $groupId = $group === null ? null : $this->groupId($group, '/group');
        if ($groupId instanceof Problem) {
            return V1Responder::problem($request, $groupId);
        }
        if ($problem !== null || $name === null) {
            return V1Responder::problem($request, $problem ?? Problem::invalidField('/name', 'required', 'name is required.'));
        }

        $saved = $this->titleTagService->save(null, $name, $description ?? '', $color, $icon)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->refused($request, $saved);
        }
        $id = $saved->getValue()->id;
        $placed = $this->place($id, $groupId, null, $archived);
        if ($placed !== null) {
            return $this->refused($request, $placed);
        }
        $this->publishCatalogChange();

        return $this->answer($request, $id, 201);
    }

    /**
     * `PATCH /api/v1/tags/{key}`, with `tags:write`: a JSON Merge Patch of a tag's name,
     * description, color, icon, group and archived state, saved as the tag editor saves them.
     * A color or icon sent stops the tag following its group's.
     */
    public function update(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'tags:write');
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
        $description = $fields->string('description');
        $color = $fields->string('color');
        $icon = $fields->string('icon');
        $group = $fields->string('group');
        $archived = $fields->bool('archived');
        $groupId = $group === null ? null : $this->groupId($group, '/group');
        if ($groupId instanceof Problem) {
            return V1Responder::problem($request, $groupId);
        }
        if ($fields->isNull('name')) {
            return V1Responder::problem($request, Problem::invalidField('/name', 'required', 'name cannot be cleared.'));
        }
        if ($fields->isNull('archived')) {
            return V1Responder::problem($request, Problem::invalidField('/archived', 'invalid', 'archived is true or false.'));
        }
        $problem = $fields->problem();
        if ($problem !== null) {
            return V1Responder::problem($request, $problem);
        }
        $record = $this->findTag($request);
        if ($record instanceof Response) {
            return $record;
        }
        $found = $this->titleTagRepository->findById($record->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure() || $found->getValue() === null) {
            return V1Read::failed($request, 'tag');
        }
        $tag = $found->getValue();

        $saved = $this->titleTagService->save(
            $tag->id,
            $name ?? $tag->label,
            $fields->has('description') ? ($description ?? '') : $tag->description,
            $fields->has('color') ? $color : $tag->color,
            $fields->has('icon') ? $icon : $tag->icon,
            $tag->sortOrder,
            followGroupColor: $fields->has('color') ? false : null,
            followGroupIcon: $fields->has('icon') ? false : null,
        )->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->refused($request, $saved);
        }
        $placed = $this->place($tag->id, $fields->has('group') ? $groupId : $tag->groupId, $tag->groupId, $archived === $tag->isArchived ? null : $archived);
        if ($placed !== null) {
            return $this->refused($request, $placed);
        }
        $this->publishCatalogChange();

        return $this->answer($request, $tag->id, 200);
    }

    /**
     * `DELETE /api/v1/tags/{key}`, with `tags:write`: deletes a tag and takes it off every title,
     * as the Delete Tag dialog does. A tag a rule or a policy still names is refused, and the
     * apps keep their copies of the tag.
     */
    public function delete(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'tags:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $record = $this->findTag($request);
        if ($record instanceof Response) {
            return $record;
        }
        $deleted = $this->deleteService->delete($record->id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            // A delete takes no body, so a refusal is the tag's state rather than a bad field.
            return V1Responder::problem($request, new Problem(
                $deleted->isInvalidArgumentFailure() ? ErrorCode::Conflict : ErrorCode::InternalError,
                ReaderMessage::of($deleted),
            ));
        }
        $this->publishCatalogChange();

        return V1Responder::noContent($request);
    }

    /**
     * Moves the tag to `$groupId` when it differs from `$currentGroupId`, and archives or
     * restores it when `$archived` is not null. It answers the refusal, or null.
     *
     * @return Result<mixed>|null
     */
    private function place(int $id, ?int $groupId, ?int $currentGroupId, ?bool $archived): ?Result
    {
        if ($groupId !== $currentGroupId) {
            $grouped = $this->groupService->setGroup([$id], $groupId)->log($this->resultHandler, __METHOD__);
            if ($grouped->isFailure()) {
                return $grouped;
            }
        }
        if ($archived !== null) {
            $written = $this->titleTagService->setArchived($id, $archived)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
        }

        return null;
    }

    /** @param Result<mixed> $refusal */
    private function refused(Request $request, Result $refusal): Response
    {
        return V1Responder::problem($request, new Problem(
            $refusal->isInvalidArgumentFailure() ? ErrorCode::ValidationFailed : ErrorCode::InternalError,
            ReaderMessage::of($refusal),
        ));
    }

    private function answer(Request $request, int $id, int $status): Response
    {
        $found = $this->tags->find($id)->log($this->resultHandler, __METHOD__);
        $record = $found->isSuccess() ? $found->getValue() : null;
        if ($record === null) {
            return V1Read::failed($request, 'tag');
        }
        $response = V1Responder::data($request, TagResource::toArray($record), $status);
        return $status === 201 ? $response->withHeader('Location', '/api/v1/tags/' . rawurlencode($record->key)) : $response;
    }

    /** The tag the route's key names, or the response that says why there is none. */
    private function findTag(Request $request): TagRecord|Response
    {
        $key = $request->getStringRoute('key');
        $found = $this->tags->findByKey($key)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return V1Read::failed($request, 'tag');
        }

        return $found->getValue() ?? V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No tag has the key %s.', $key)));
    }

    /**
     * The id of the tag group a request names by name, null for none, or the problem for a
     * name no group has.
     */
    private function groupId(?string $name, string $field): int|Problem|null
    {
        if ($name === null) {
            return null;
        }
        $found = $this->tags->groupIdByName($name)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The tag groups could not be read. The log names the request ID.');
        }

        return $found->getValue() ?? Problem::invalidField($field, 'unknown_value', sprintf('No tag group is named %s.', $name));
    }

    /** Tells the open pages that the tag catalog changed, as the UI's tag writes do. */
    private function publishCatalogChange(): void
    {
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())
            ->log($this->resultHandler, __METHOD__);
    }
}
