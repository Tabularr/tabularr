<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Utils\ResultHandler;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Queries\ConnectionQuery;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Resources\ConnectionResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/connections`: the services the app talks to, without anything they authenticate
 * with.
 */
final class ConnectionController
{
    public const array SORTS = ['key', 'name'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly ConnectionQuery $connections,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/connections`, with `system:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['role', 'type', 'enabled'], self::SORTS, 'name', offersTotal: true);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $role = QueryParameters::oneOf($request, 'role', array_keys(ConnectionResource::ROLES));
        if ($role instanceof Problem) {
            return V1Responder::problem($request, $role);
        }
        $enabled = QueryParameters::bool($request, 'enabled');
        if ($enabled instanceof Problem) {
            return V1Responder::problem($request, $enabled);
        }
        $types = $role === null ? null : ConnectionResource::ROLES[$role]->types();
        $type = $request->getStringQueryOrNull('type');
        if ($type !== null) {
            $types = $types === null || in_array($type, $types, true) ? [$type] : [];
        }
        \assert($collection->sort !== null);
        $order = KeysetOrder::build($collection->sort, ConnectionQuery::SORT_EXPRESSIONS, 'c.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }

        $page = $this->connections->page($types, $enabled, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        $total = $collection->page->includeTotal ? $this->connections->count($types, $enabled)->log($this->resultHandler, __METHOD__) : null;
        if ($page->isFailure() || $total?->isFailure() === true) {
            return V1Read::failed($request, 'connections');
        }

        return V1Read::collection(
            $request,
            $collection,
            $page->getValue(),
            static fn(array $entry): array => ConnectionResource::toArray($entry['record']),
            $total?->getValue(),
        );
    }

    /** `GET /api/v1/connections/{key}`, with `system:read`. */
    public function show(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $key = $request->getStringRoute('key');
        $connection = $this->connections->findByKey($key)->log($this->resultHandler, __METHOD__);
        if ($connection->isFailure()) {
            return V1Read::failed($request, 'connection');
        }
        $record = $connection->getValue();
        if ($record === null) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('No connection has the key %s.', $key)));
        }

        return V1Responder::data($request, ConnectionResource::toArray($record));
    }
}
