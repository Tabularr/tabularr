<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\Response;

/**
 * Tells every open page that a decision on Metadata Matches changed what it counts, so the top bar's
 * count, the overview, and a view open in another tab follow the decision at once rather than on
 * the next page load.
 *
 * It publishes on the tasks topic, which every page subscribes to, and mercure.js turns the event
 * into the body event {@see self::EVENT} that those regions follow. The decision's own answer
 * carries the same body event in `HX-Trigger`, so the tab that decided follows even while the
 * Mercure hub is away.
 */
final readonly class ProviderMatchesNotifier
{
    /** The body event after which the top bar, the overview, and a view of Metadata Matches fetch their counts again. */
    public const string EVENT = 'provider-matches-changed';

    public function __construct(
        private MercurePublisher $publisher,
        private ResultHandler $resultHandler,
    ) {}

    /** Tells every open page to fetch its counts again. A publish that fails is logged and the next page load catches up. */
    public function changed(): void
    {
        $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent())
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The body event after which a view of Metadata Matches draws its page again in place, which
     * a Hide, a Hide All, or an Unhide that took rows off the page raises, so the later rows move up.
     */
    public const string REFILL_EVENT = 'review-matches-refill';

    /** Tells every open page, and adds the body event to the answer of the tab that decided. */
    public function answer(Response $response): Response
    {
        $this->changed();

        return $response->withHeader('HX-Trigger', self::EVENT);
    }

    /**
     * {@see answer()} for an action that took rows off the page of a view: the answer swaps
     * nothing, and the tab that acted draws the same page again in place on {@see self::REFILL_EVENT},
     * so the rows stay where they are until the redraw puts the later rows in their place. A
     * failure answers with {@see answer()} instead, whose line in the row says why.
     */
    public function refill(Response $response): Response
    {
        $this->changed();

        return $response->withHeader('HX-Trigger', self::EVENT . ', ' . self::REFILL_EVENT)->withHeader('HX-Reswap', 'none');
    }
}
