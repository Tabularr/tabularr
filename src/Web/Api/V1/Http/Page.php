<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

/**
 * The `page` object of a v1 collection. `nextCursor` is null on the last page, and `total`
 * appears only where a collection counts cheaply and the caller asked for it.
 */
final readonly class Page
{
    public function __construct(
        public int $limit,
        public ?string $nextCursor,
        public ?int $total = null,
    ) {}

    /**
     * The page after a fetch of `limit + 1` rows, which tells whether another page exists
     * without a count. The keyset of the last row kept, with the collection that issued it,
     * becomes the next cursor.
     *
     * @template T
     * @param list<T> $fetched At most `limit + 1` rows, in the collection's order.
     * @param \Closure(T): array<string, scalar|null> $keyset The values the next page seeks past.
     * @return array{list<T>, self}
     */
    public static function fromFetched(PageRequest $request, array $fetched, \Closure $keyset, ?int $total = null): array
    {
        if (count($fetched) <= $request->limit) {
            return [$fetched, new self($request->limit, null, $total)];
        }
        $rows = array_slice($fetched, 0, $request->limit);
        $next = $keyset($rows[$request->limit - 1]);
        if ($request->collection !== '') {
            $next[PageRequest::COLLECTION_KEY] = $request->collection;
        }

        return [$rows, new self($request->limit, Cursor::encode($next), $total)];
    }

    /** @return array{limit: int, nextCursor: string|null, total?: int} */
    public function toArray(): array
    {
        $page = ['limit' => $this->limit, 'nextCursor' => $this->nextCursor];
        if ($this->total !== null) {
            $page['total'] = $this->total;
        }

        return $page;
    }
}
