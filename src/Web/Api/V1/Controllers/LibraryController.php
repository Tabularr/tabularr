<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Utils\ResultHandler;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Queries\LibraryQuery;
use App\Web\Api\V1\Queries\LibraryRecord;
use App\Web\Api\V1\Resources\LibraryResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\LibraryScanService;

/**
 * `/api/v1/libraries`: the libraries and work folders, with their folders, and a scan of one.
 */
final class LibraryController
{
    public const array SORTS = ['key', 'name'];

    public const array TYPES = ['library', 'work_folder'];

    /** The trigger source of a job a v1 write starts, as `POST /api/v1/jobs` records by default. */
    public const string TRIGGER_SOURCE = 'external';

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly LibraryQuery $libraries,
        private readonly CallerPathTranslator $paths,
        private readonly LibraryScanService $libraryScanService,
        private readonly V1JobAnswer $jobAnswer,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/libraries`, with `library:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['type'], self::SORTS, 'name', offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $kind = QueryParameters::oneOf($request, 'type', self::TYPES);
        if ($kind instanceof Problem) {
            return V1Responder::problem($request, $kind);
        }
        \assert($collection->sort !== null);
        $order = KeysetOrder::build($collection->sort, ['key' => 'l.config_key', 'name' => 'l.name COLLATE NOCASE'], 'l.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }

        $page = $this->libraries->page($kind, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        $total = $collection->page->includeTotal ? $this->libraries->count($kind)->log($this->resultHandler, __METHOD__) : null;
        if ($page->isFailure() || $total?->isFailure() === true) {
            return V1Read::failed($request, 'libraries');
        }
        $path = $this->paths->toCaller($caller->token);

        return V1Read::collection(
            $request,
            $collection,
            $page->getValue(),
            static fn(array $entry): array => LibraryResource::toArray($entry['record'], $path),
            $total?->getValue(),
        );
    }

    /** `GET /api/v1/libraries/{key}`, with `library:read`. */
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
        $record = $this->findLibrary($request);
        if ($record instanceof Response) {
            return $record;
        }
        return V1Responder::data($request, LibraryResource::toArray($record, $this->paths->toCaller($caller->token)));
    }

    /**
     * `POST /api/v1/libraries/{key}/scan`, with `library:write`: one scan of the library's
     * folders, the job Settings, Libraries queues. It answers the queued job.
     */
    public function scan(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->scanOnce($request, $caller));
    }

    /** The work of {@see scan()}, which runs once per `Idempotency-Key`. */
    private function scanOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $gates = V1ScanRequest::gates($request, 'scan');
        if ($gates instanceof Problem) {
            return V1Responder::problem($request, $gates);
        }
        $record = $this->findLibrary($request);
        if ($record instanceof Response) {
            return $record;
        }
        $launched = $this->libraryScanService->launchForLibraries([$record->id], $gates, null, self::TRIGGER_SOURCE);
        if ($launched->isFailureOrNoOp()) {
            return $this->jobAnswer->refused($request, $launched);
        }

        return $this->jobAnswer->queued($request, $launched->getValue()->jobId);
    }

    /** The library the route's key names, or the response that says why there is none. */
    private function findLibrary(Request $request): LibraryRecord|Response
    {
        $key = $request->getStringRoute('key');
        $found = $this->libraries->findByKey($key)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return V1Read::failed($request, 'library');
        }

        return $found->getValue() ?? V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No library has the key %s.', $key)));
    }
}
