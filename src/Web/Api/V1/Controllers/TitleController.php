<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\TitleAppTagEditService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\IncludeSpec;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\PageRequest;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Queries\LibraryPathRecord;
use App\Web\Api\V1\Queries\LibraryQuery;
use App\Web\Api\V1\Queries\TagQuery;
use App\Web\Api\V1\Queries\TitleFilter;
use App\Web\Api\V1\Queries\TitleQuery;
use App\Web\Api\V1\Queries\TitleRecord;
use App\Web\Api\V1\Queries\VolumeQuery;
use App\Web\Api\V1\Resources\TitleResource;
use App\Web\Api\V1\Resources\TitleTagResource;
use App\Web\Api\V1\Resources\VolumeResource;
use App\Web\Api\V1\Search\SearchRules;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\LibraryScanService;

/**
 * `/api/v1/titles`: titles, their volumes and their tags, a rescan of one and its tag set. A
 * title's files and history are served by {@see FileController}.
 */
final class TitleController
{
    public const array FILTERS = ['libraryKey', 'kind', 'tagKey', 'tvdbId', 'tmdbId', 'imdbId', 'updatedSince'];

    public const array SORTS = ['id', 'name', 'year', 'addedAt'];

    public const array INCLUDES = ['tags', 'volumes'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly TitleQuery $titles,
        private readonly VolumeQuery $volumes,
        private readonly LibraryQuery $libraries,
        private readonly CallerPathTranslator $paths,
        private readonly TagQuery $tags,
        private readonly LibraryScanService $libraryScanService,
        private readonly TitleAppTagEditService $titleAppTagEditService,
        private readonly \App\Library\TitleTags\TitleTagService $titleTagService,
        private readonly MercurePublisher $mercurePublisher,
        private readonly V1JobAnswer $jobAnswer,
        private readonly SearchRules $searchRules,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/titles`, with `library:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, self::FILTERS, self::SORTS, 'name', self::INCLUDES, offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $libraryPaths = $this->libraries->activePaths()->log($this->resultHandler, __METHOD__);
        if ($libraryPaths->isFailure()) {
            return V1Read::failed($request, 'titles');
        }
        $filter = $this->filter($request, $libraryPaths->getValue());
        if ($filter instanceof Problem) {
            return V1Responder::problem($request, $filter);
        }
        \assert($collection->sort !== null);
        $order = KeysetOrder::build($collection->sort, TitleQuery::SORT_EXPRESSIONS, 't.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }

        $page = $this->titles->page($filter, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        $total = $collection->page->includeTotal ? $this->titles->count($filter)->log($this->resultHandler, __METHOD__) : null;
        if ($page->isFailure() || $total?->isFailure() === true) {
            return V1Read::failed($request, 'titles');
        }
        $records = array_map(static fn(array $entry): TitleRecord => $entry['record'], $page->getValue());
        $shaper = $this->shaper($caller, $records, $collection->include, $libraryPaths->getValue());
        if ($shaper === null) {
            return V1Read::failed($request, 'titles');
        }

        return V1Read::collection(
            $request,
            $collection,
            $page->getValue(),
            static fn(array $entry): array => $shaper($entry['record']),
            $total?->getValue(),
        );
    }

    /**
     * `POST /api/v1/titles/search`, with `library:read`: the titles holding a live file that a
     * condition tree or a filter preset matches, paged as `GET /titles` pages.
     */
    public function search(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], self::SORTS, 'name', self::INCLUDES);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $body = JsonBody::fromRequest($request, SearchRules::FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $match = $this->searchRules->match($body, $caller);
        if ($match instanceof Problem) {
            return V1Responder::problem($request, $match);
        }
        $foreign = SearchRules::foreignCursor($collection->page->after, $match);
        if ($foreign !== null) {
            return V1Responder::problem($request, $foreign);
        }
        \assert($collection->sort !== null);
        $order = KeysetOrder::build($collection->sort, TitleQuery::SORT_EXPRESSIONS, 't.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }

        $page = $this->titles->searchPage($match->state(), $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        $libraryPaths = $this->libraries->activePaths()->log($this->resultHandler, __METHOD__);
        if ($page->isFailure() || $libraryPaths->isFailure()) {
            return V1Read::failed($request, 'search');
        }
        $records = array_map(static fn(array $entry): TitleRecord => $entry['record'], $page->getValue());
        $shaper = $this->shaper($caller, $records, $collection->include, $libraryPaths->getValue());
        if ($shaper === null) {
            return V1Read::failed($request, 'search');
        }
        $entries = array_map(static function (array $entry) use ($match): array {
            $entry['keyset'][SearchRules::CURSOR_KEY] = $match->fingerprint;
            return $entry;
        }, $page->getValue());

        return V1Read::collection($request, $collection, $entries, static fn(array $entry): array => $shaper($entry['record']), warnings: $match->warnings);
    }

    /** `GET /api/v1/titles/{id}`, with `library:read`. */
    public function show(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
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
        $title = $this->findTitle($request);
        if ($title instanceof Response) {
            return $title;
        }
        $libraryPaths = $this->libraries->activePaths()->log($this->resultHandler, __METHOD__);
        $shaper = $libraryPaths->isFailure() ? null : $this->shaper($caller, [$title], $include, $libraryPaths->getValue());
        if ($shaper === null) {
            return V1Read::failed($request, 'title');
        }

        return V1Responder::data($request, $shaper($title));
    }

    /** `GET /api/v1/titles/{id}/volumes`, with `library:read`. */
    public function volumes(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $title = $this->findTitle($request);
        if ($title instanceof Response) {
            return $title;
        }
        $order = KeysetOrder::build(new SortSpec([['field' => 'number', 'descending' => false]]), VolumeQuery::VOLUME_SORT_EXPRESSIONS, 'v.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->volumes->volumePage($title->id, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'volumes');
        }

        return V1Read::collection($request, $collection, $page->getValue(), static fn(array $entry): array => VolumeResource::toArray($entry['record']));
    }

    /** `GET /api/v1/titles/{id}/tags`, with `library:read`. */
    public function tags(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $title = $this->findTitle($request);
        if ($title instanceof Response) {
            return $title;
        }
        $order = KeysetOrder::build(new SortSpec([['field' => 'name', 'descending' => false]]), TitleQuery::TAG_SORT_EXPRESSIONS, 'tg.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->titles->tagPage($title->id, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'title tags');
        }

        return V1Read::collection($request, $collection, $page->getValue(), static fn(array $entry): array => TitleTagResource::toArray($entry['record']));
    }

    /**
     * `POST /api/v1/titles/{id}/rescan`, with `library:write`: one scan of the title's folder,
     * the job the media page's Scan Folders queues. It answers the queued job.
     */
    public function rescan(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->rescanOnce($request, $caller));
    }

    /** The work of {@see rescan()}, which runs once per `Idempotency-Key`. */
    private function rescanOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $gates = V1ScanRequest::gates($request, 'scan_and_update');
        if ($gates instanceof Problem) {
            return V1Responder::problem($request, $gates);
        }
        $title = $this->findTitle($request);
        if ($title instanceof Response) {
            return $title;
        }
        if (trim($title->path) === '') {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, sprintf('Title %d has no folder to scan.', $title->id)));
        }

        $launched = $this->libraryScanService->launchForFolders([$title->path], $gates, LibraryController::TRIGGER_SOURCE);
        if ($launched->isFailureOrNoOp()) {
            return $this->jobAnswer->refused($request, $launched);
        }

        return $this->jobAnswer->queued($request, $launched->getValue()->jobId);
    }

    /**
     * `PATCH /api/v1/titles/{id}/tags`, with `tags:write`: replaces the tags a person gave
     * the title, as Edit Title Tags saves them, and answers every tag the title then carries.
     * Tags from rules and apps stay.
     */
    public function updateTags(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'tags:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::fromRequest($request, ['manualTagKeys']);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        $fields->require('manualTagKeys');
        $tagKeys = $fields->stringList('manualTagKeys');
        $problem = $fields->problem();
        if ($problem !== null || $tagKeys === null) {
            return V1Responder::problem($request, $problem ?? new Problem(ErrorCode::ValidationFailed, 'manualTagKeys is required.'));
        }
        $title = $this->findTitle($request);
        if ($title instanceof Response) {
            return $title;
        }
        $tagIds = [];
        foreach ($tagKeys as $tagKey) {
            $tag = $this->tags->findByKey($tagKey)->log($this->resultHandler, __METHOD__);
            if ($tag->isFailure()) {
                return V1Read::failed($request, 'tag');
            }
            $record = $tag->getValue();
            if ($record === null) {
                return V1Responder::problem($request, Problem::invalidField('/manualTagKeys', 'unknown_value', sprintf('No tag has the key %s.', $tagKey)));
            }
            $tagIds[] = $record->id;
        }

        // The save sends the queued pushes to the apps before it returns, so the lock goes first.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // The keys name the tags a person gave the title, so a tag a rule or a connection gave it
        // last stays unless the list names it.
        $kept = $this->titleTagService->tagsNotGivenByAPerson($title->id)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return V1Read::failed($request, 'title tags');
        }
        $saved = $this->titleAppTagEditService->save($title->id, array_values(array_unique([...$kept->getValue(), ...$tagIds])), [])->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return V1Responder::problem($request, new Problem(
                $saved->isInvalidArgumentFailure() ? ErrorCode::ValidationFailed : ErrorCode::InternalError,
                ReaderMessage::of($saved),
            ));
        }
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles([$title->id]))
            ->log($this->resultHandler, __METHOD__);

        $order = KeysetOrder::build(new SortSpec([['field' => 'name', 'descending' => false]]), TitleQuery::TAG_SORT_EXPRESSIONS, 'tg.id', null);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->titles->tagPage($title->id, $order, PageRequest::MAX_LIMIT)->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'title tags');
        }

        return V1Responder::data($request, array_map(
            static fn(array $entry): array => TitleTagResource::toArray($entry['record']),
            $page->getValue(),
        ));
    }

    /**
     * The id of the tag a `tagKey` filter names, null for no filter, or the problem for a key no
     * tag has.
     */
    private function tagIdOf(?string $key): int|Problem|null
    {
        if ($key === null) {
            return null;
        }
        $found = $this->tags->findByKey($key)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The tags could not be read. The log names the request ID.');
        }

        return $found->getValue()->id ?? Problem::invalidField('tagKey', 'unknown_value', sprintf('No tag has the key %s.', $key));
    }

    /** The title the route names, or the response that says why there is none. */
    private function findTitle(Request $request): TitleRecord|Response
    {
        $id = $request->getStrictRouteId();
        $title = $id === null ? null : $this->titles->find($id)->log($this->resultHandler, __METHOD__);
        if ($title?->isFailure() === true) {
            return V1Read::failed($request, 'title');
        }
        $record = $title?->getValue();

        return $record ?? V1Read::notFound($request, 'title', $id);
    }

    /**
     * @param list<LibraryPathRecord> $libraryPaths
     */
    private function filter(Request $request, array $libraryPaths): TitleFilter|Problem
    {
        $libraryKey = $request->getStringQueryOrNull('libraryKey');
        $kind = QueryParameters::oneOf($request, 'kind', TitleResource::KINDS);
        $tagId = $this->tagIdOf($request->getStringQueryOrNull('tagKey'));
        $tvdbId = QueryParameters::positiveInt($request, 'tvdbId');
        $tmdbId = QueryParameters::positiveInt($request, 'tmdbId');
        $updatedSince = QueryParameters::instant($request, 'updatedSince');
        foreach ([$kind, $tagId, $tvdbId, $tmdbId, $updatedSince] as $value) {
            if ($value instanceof Problem) {
                return $value;
            }
        }
        \assert(!$kind instanceof Problem && !$tagId instanceof Problem);
        \assert(!$tvdbId instanceof Problem && !$tmdbId instanceof Problem && !$updatedSince instanceof Problem);

        $paths = null;
        if ($libraryKey !== null) {
            if (!in_array($libraryKey, array_map(static fn(LibraryPathRecord $libraryPath): string => $libraryPath->libraryKey, $libraryPaths), true)) {
                return Problem::invalidField('libraryKey', 'unknown_value', sprintf('No library with a folder has the key %s.', $libraryKey));
            }
            $paths = [];
            foreach ($libraryPaths as $libraryPath) {
                if ($libraryPath->libraryKey === $libraryKey) {
                    $paths[] = $libraryPath->path;
                }
            }
        }

        return new TitleFilter($paths, $kind, $tagId, $tvdbId, $tmdbId, $request->getStringQueryOrNull('imdbId'), $updatedSince);
    }

    /**
     * The function that shapes each of these titles for this caller, with the includes read
     * for all of them at once, or null when an include could not be read.
     *
     * @param list<TitleRecord> $records
     * @param list<LibraryPathRecord> $libraryPaths
     * @return (\Closure(TitleRecord): array<string, mixed>)|null
     */
    private function shaper(V1Caller $caller, array $records, IncludeSpec $include, array $libraryPaths): ?\Closure
    {
        $ids = array_map(static fn(TitleRecord $title): int => $title->id, $records);
        $tags = null;
        if ($include->has('tags')) {
            $tagResult = $this->titles->tagsOf($ids)->log($this->resultHandler, __METHOD__);
            if ($tagResult->isFailure()) {
                return null;
            }
            $tags = $tagResult->getValue();
        }
        $volumes = null;
        if ($include->has('volumes')) {
            $volumeResult = $this->volumes->volumesOf($ids)->log($this->resultHandler, __METHOD__);
            if ($volumeResult->isFailure()) {
                return null;
            }
            $volumes = $volumeResult->getValue();
        }
        $path = $this->paths->toCaller($caller->token);

        return static fn(TitleRecord $title): array => TitleResource::toArray(
            $title,
            LibraryQuery::libraryOf($title->path, $libraryPaths)?->libraryKey,
            $path,
            $tags === null ? null : ($tags[$title->id] ?? []),
            $volumes === null ? null : ($volumes[$title->id] ?? []),
        );
    }
}
