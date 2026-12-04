<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Utils\ResultHandler;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Queries\VolumeQuery;
use App\Web\Api\V1\Resources\EntryResource;
use App\Web\Api\V1\Resources\VolumeResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/volumes` and `/api/v1/entries`: the seasons and discs of a title, and their
 * episodes and tracks.
 */
final class VolumeController
{
    public function __construct(
        private readonly V1Auth $auth,
        private readonly VolumeQuery $volumes,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/volumes/{id}`, with `library:read`. */
    public function show(Request $request): Response
    {
        $refused = $this->refuse($request);
        if ($refused !== null) {
            return $refused;
        }
        $id = $request->getStrictRouteId();
        $volume = $id === null ? null : $this->volumes->findVolume($id)->log($this->resultHandler, __METHOD__);
        if ($volume?->isFailure() === true) {
            return V1Read::failed($request, 'volume');
        }
        $record = $volume?->getValue();
        if ($record === null) {
            return V1Read::notFound($request, 'volume', $id);
        }

        return V1Responder::data($request, VolumeResource::toArray($record));
    }

    /** `GET /api/v1/volumes/{id}/entries`, with `library:read`. */
    public function entries(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $id = $request->getStrictRouteId();
        $volume = $id === null ? null : $this->volumes->findVolume($id)->log($this->resultHandler, __METHOD__);
        if ($volume?->isFailure() === true) {
            return V1Read::failed($request, 'volume');
        }
        $record = $volume?->getValue();
        if ($record === null) {
            return V1Read::notFound($request, 'volume', $id);
        }
        $order = KeysetOrder::build(new SortSpec([['field' => 'number', 'descending' => false]]), VolumeQuery::ENTRY_SORT_EXPRESSIONS, 'e.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->volumes->entryPage($record->id, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'entries');
        }

        return V1Read::collection($request, $collection, $page->getValue(), static fn(array $entry): array => EntryResource::toArray($entry['record']));
    }

    /** `GET /api/v1/entries/{id}`, with `library:read`. */
    public function entry(Request $request): Response
    {
        $refused = $this->refuse($request);
        if ($refused !== null) {
            return $refused;
        }
        $id = $request->getStrictRouteId();
        $entry = $id === null ? null : $this->volumes->findEntry($id)->log($this->resultHandler, __METHOD__);
        if ($entry?->isFailure() === true) {
            return V1Read::failed($request, 'entry');
        }
        $record = $entry?->getValue();
        if ($record === null) {
            return V1Read::notFound($request, 'entry', $id);
        }

        return V1Responder::data($request, EntryResource::toArray($record));
    }

    /** The answer for a caller without `library:read` or a request with a query parameter, or null. */
    private function refuse(Request $request): ?Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);

        return $unknown === null ? null : V1Responder::problem($request, $unknown);
    }
}
