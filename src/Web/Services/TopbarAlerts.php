<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Web\Config\AppDestination;
use App\Web\Presenters\AppLink;

/**
 * The alert pages the top bar and its Pages menu show, each with its count and the address its
 * link opens, read once for one drawing of the bar by {@see TopbarCounts::alerts()}.
 *
 * A page's link opens the page itself, and its name is the page's waiting name unless the page
 * gives its own, as Metadata Matches does to say which area its count waits under. The bar follows the count events of every page shown, and of Metadata Matches while it
 * is left out only because nothing waits, so the bar shows it again as soon as something does.
 */
final readonly class TopbarAlerts
{
    /**
     * @param list<AppDestination> $pages  The alert pages shown, in the order the bar draws them.
     * @param array<string, int>    $counts Each shown page's count, keyed by its page id.
     * @param array<string, string> $links  The address of each shown page's link, keyed by its page id.
     * @param list<AppDestination> $watched The pages whose count events the bar follows, which are
     *                                      the shown pages and any page that may come back.
     * @param array<string, string> $names  The name and tooltip of a shown page that gives its own, keyed by its page id.
     */
    public function __construct(
        public array $pages,
        public array $counts,
        public array $links,
        public array $watched,
        public array $names = [],
    ) {}

    /** The name and tooltip of a page's link, such as "Staged Files, 12 waiting". */
    public function name(AppDestination $page): string
    {
        return $this->names[$page->pageId()] ?? (string) $page->waitingName($this->count($page));
    }

    /** The count of a page, which is zero for a page the bar does not show. */
    public function count(AppDestination $page): int
    {
        return $this->counts[$page->pageId()] ?? 0;
    }

    /** The address a page's link opens. */
    public function link(AppDestination $page): string
    {
        return $this->links[$page->pageId()] ?? AppLink::url($page);
    }
}
