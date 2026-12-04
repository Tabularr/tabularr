<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * The paging, sort and include a v1 collection request asked for, read in one step that
 * also refuses a query parameter the collection does not take.
 */
final readonly class CollectionRequest
{
    public function __construct(
        public PageRequest $page,
        public ?SortSpec $sort,
        public IncludeSpec $include,
    ) {}

    /**
     * @param list<string> $filters The collection's filter parameters.
     * @param non-empty-list<string>|null $sorts The fields `sort` takes, or null when the collection has one fixed order.
     * @param string $defaultSort The sort a request without `sort` gets.
     * @param list<string> $includes The related resources `include` takes.
     * @param bool $offersTotal Whether the collection counts cheaply enough to take `includeTotal`.
     */
    public static function fromRequest(
        Request $request,
        array $filters,
        ?array $sorts,
        string $defaultSort = '',
        array $includes = [],
        bool $offersTotal = false,
    ): self|Problem {
        $allowed = [...QueryParameters::PAGING, ...$filters];
        if ($offersTotal) {
            $allowed[] = 'includeTotal';
        }
        if ($sorts !== null) {
            $allowed[] = 'sort';
        }
        if ($includes !== []) {
            $allowed[] = 'include';
        }
        $unknown = QueryParameters::refuseUnknown($request, $allowed);
        if ($unknown !== null) {
            return $unknown;
        }

        $page = PageRequest::fromRequest($request);
        if ($page instanceof Problem) {
            return $page;
        }
        $sort = $sorts === null ? null : SortSpec::fromRequest($request, $sorts, $defaultSort);
        if ($sort instanceof Problem) {
            return $sort;
        }
        $include = IncludeSpec::fromRequest($request, $includes);
        if ($include instanceof Problem) {
            return $include;
        }

        return new self($page, $sort, $include);
    }
}
