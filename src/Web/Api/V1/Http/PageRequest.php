<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * The `limit` and `cursor` a v1 collection request asked for.
 *
 * Every collection pages by cursor, because an offset scan of a large library is slow
 * and a keyset seek is constant. See docs/API.md "Paging, sorting and including".
 */
final readonly class PageRequest
{
    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 500;

    /** The member of a cursor that names the collection it was issued by. */
    public const string COLLECTION_KEY = 'of';

    /**
     * @param array<string, scalar|null>|null $after The keyset the page starts after, null for the first page.
     * @param string $collection The collection a cursor of this page names, from the request's path.
     */
    public function __construct(
        public int $limit,
        public ?array $after,
        public bool $includeTotal = false,
        public string $collection = '',
    ) {}

    /** Reads `limit`, `cursor` and `includeTotal`, or the problem that names the bad one. */
    public static function fromRequest(Request $request): self|Problem
    {
        $limit = self::DEFAULT_LIMIT;
        $rawLimit = $request->getStringQueryOrNull('limit');
        if ($rawLimit !== null) {
            if (preg_match('/^[0-9]+$/', $rawLimit) !== 1 || (int) $rawLimit < 1 || (int) $rawLimit > self::MAX_LIMIT) {
                return Problem::invalidField('limit', 'out_of_range', sprintf('limit is a whole number from 1 to %d.', self::MAX_LIMIT));
            }
            $limit = (int) $rawLimit;
        }

        $collection = self::collectionOf($request);
        $after = null;
        $rawCursor = $request->getStringQueryOrNull('cursor');
        if ($rawCursor !== null) {
            $after = Cursor::decode($rawCursor);
            if ($after === null) {
                return Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.');
            }
            if (($after[self::COLLECTION_KEY] ?? null) !== $collection) {
                return Problem::invalidField('cursor', 'invalid', 'cursor was issued by another collection.');
            }
            unset($after[self::COLLECTION_KEY]);
        }

        $rawTotal = $request->getStringQueryOrNull('includeTotal');
        if ($rawTotal !== null && !in_array($rawTotal, ['true', 'false'], true)) {
            return Problem::invalidField('includeTotal', 'invalid', 'includeTotal is true or false.');
        }

        return new self($limit, $after, $rawTotal === 'true', $collection);
    }

    /**
     * The collection a request pages, as eight hex digits of its path. A title's files and
     * another title's files are two collections, so a cursor of one never seeks in the other.
     */
    private static function collectionOf(Request $request): string
    {
        return substr(hash('xxh3', $request->getPath()), 0, 8);
    }

    /** How many rows to fetch, one more than the page holds, so a next page shows without a count. */
    public function fetchLimit(): int
    {
        return $this->limit + 1;
    }
}
