<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Events\EventDomain;
use App\Core\Events\EventEntry;
use App\Core\Events\EventRepository;
use App\Core\Utils\ResultHandler;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\EventResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/events`: the Events page's rows, newest first.
 */
final class EventController
{
    /** The levels `level` takes, each admitting itself and every level above it. */
    public const array LEVELS = ['info', 'warning', 'error'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly EventRepository $events,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/events`, with `system:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'system:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['level', 'domain', 'jobId'], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $level = QueryParameters::oneOf($request, 'level', self::LEVELS);
        $domain = QueryParameters::oneOf($request, 'domain', array_map(static fn(EventDomain $case): string => $case->value, EventDomain::cases()));
        $jobId = QueryParameters::positiveInt($request, 'jobId');
        foreach ([$level, $domain, $jobId] as $value) {
            if ($value instanceof Problem) {
                return V1Responder::problem($request, $value);
            }
        }
        \assert(!$level instanceof Problem && !$domain instanceof Problem && !$jobId instanceof Problem);
        $before = $collection->page->after['id'] ?? null;
        if ($collection->page->after !== null && !is_int($before)) {
            return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
        }
        \assert($before === null || is_int($before));

        $page = $this->events->pageBefore(
            $before,
            $level,
            $domain === null ? null : EventDomain::from($domain),
            $jobId,
            $collection->page->fetchLimit(),
        )->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'events');
        }
        $fetched = array_map(
            static fn(EventEntry $event): array => ['event' => $event, 'keyset' => ['id' => $event->id]],
            $page->getValue(),
        );

        return V1Read::collection($request, $collection, $fetched, static fn(array $entry): array => EventResource::toArray($entry['event']));
    }
}
