<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Web\Http\Request;

/**
 * What a New Subtitles action acts on: the rows a person checked, or, after Select All Shown,
 * every waiting row that the filters match on every page. A selection by the filters is resolved
 * again when the action runs, so a row that arrived after the page was drawn and matches is part
 * of it.
 *
 * Only a row that waits has a box a person can check, so a selection by the filters takes the
 * waiting rows alone, and on All it leaves the checked and the ignored rows the page lists as
 * they are. Checked and Ignored draw no box and no bar, so a selection by their filters holds
 * nothing.
 */
final readonly class NewSubtitlesSelection
{
    /** @param list<int> $ids */
    private function __construct(
        public array $ids,
        public ?NewSubtitlesQuery $matching,
    ) {}

    /** The selection a request posts: `all=1` with the filters' fields, or `ids[]`. */
    public static function fromRequest(Request $request): self
    {
        if ($request->getBoolInput('all')) {
            $query = NewSubtitlesQuery::fromRequest($request);

            return $query->isSelectable() ? self::matching($query) : new self([], null);
        }
        $ids = $request->getInputParam('ids', []);
        $ids = is_array($ids) ? $ids : [$ids];

        return self::ids(array_values(array_map(static fn(mixed $id): int => Cast::toInt($id, 0), $ids)));
    }

    /** @param list<int> $ids */
    public static function ids(array $ids): self
    {
        return new self(array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))), null);
    }

    /** Every waiting row the query's filters match, on every page. */
    public static function matching(NewSubtitlesQuery $query): self
    {
        return new self([], $query->withStatus(NewSubtitlesView::Waiting));
    }

    /** Whether the selection holds nothing, which an action refuses. */
    public function isEmpty(): bool
    {
        return $this->matching === null && $this->ids === [];
    }
}
