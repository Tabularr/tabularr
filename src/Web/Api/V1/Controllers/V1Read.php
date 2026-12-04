<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The answers every v1 read shares: a page of a collection, a missing resource and a read
 * the database could not serve.
 */
final class V1Read
{
    /**
     * A page from rows fetched one past the limit, each carrying its keyset.
     *
     * @template T of array{keyset: array<string, scalar|null>}
     * @param list<T> $fetched
     * @param \Closure(T): mixed $toArray
     * @param list<string> $warnings
     */
    public static function collection(Request $request, CollectionRequest $collection, array $fetched, \Closure $toArray, ?int $total = null, array $warnings = []): Response
    {
        [$rows, $page] = Page::fromFetched(
            $collection->page,
            $fetched,
            static fn(array $entry): array => $entry['keyset'],
            $total,
        );

        return V1Responder::collection($request, array_map($toArray, $rows), $page, $warnings);
    }

    public static function notFound(Request $request, string $resource, int|string|null $id): Response
    {
        return V1Responder::problem($request, new Problem(
            ErrorCode::NotFound,
            $id === null ? sprintf('No %s has this ID.', $resource) : sprintf('No %s has the ID %s.', $resource, $id),
        ));
    }

    public static function failed(Request $request, string $what): Response
    {
        return V1Responder::problem($request, new Problem(ErrorCode::InternalError, sprintf('The %s could not be read. The log names the request ID.', $what)));
    }
}
