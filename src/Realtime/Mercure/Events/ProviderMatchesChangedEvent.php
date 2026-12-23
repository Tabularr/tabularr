<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * A person decided a match on Metadata Matches, such as a confirmed candidate, a hidden title, or an
 * episode order, which changes what its views and the top bar count. Each open page fetches the
 * counts it shows again, and takes away the card of each title the decision took off its view,
 * which the event names, so a second tab never keeps a card that is already decided.
 *
 * A run of Set Episode Order in Media Servers names the series it set with `redraw`, because a series it set
 * may still belong to the view it is on, so a view that shows one of them is drawn again instead
 * and the server says which cards stay. While the run reads a series it set again soon after its
 * change, because the server is still applying the order, it names those series with `applying` too,
 * which the tab that started the run draws as well, so the card there says Updating while the run
 * reads, where it otherwise draws the cards of its own run once, when the run ends.
 *
 * A read of the media servers that Tabularr owed after files of these series were renamed names them
 * with `server_reads`, and a page draws only the cards that say Updating for it. A run started from
 * a card or one of its dialogs, such as Rename Files in Media Manager from Reorder Files, names its
 * series with `run_id`, and a page whose card already shows that run draws nothing.
 */
final readonly class ProviderMatchesChangedEvent implements MercureEvent
{
    /**
     * @param list<int> $titleIds The titles the decision took off the view they were on, or with
     *                            `$redraw` the series a run set.
     * @param bool $redraw Whether a view that shows one of the titles is drawn again rather than
     *                     losing its card.
     * @param bool $applying Whether the titles are series whose server is still applying the order a
     *                       run set, which every tab draws again, the one that started the run too.
     * @param bool $serverReads Whether the titles are series whose media servers were read again after a rename.
     * @param int $runId The run that was started on the titles, 0 for none.
     */
    public function __construct(private array $titleIds = [], private bool $redraw = false, private bool $applying = false, private bool $serverReads = false, private int $runId = 0) {}

    public function eventType(): string
    {
        return MercureEvents::PROVIDER_MATCHES_CHANGED;
    }

    /** @return array{version: int, event_type: string, title_ids: list<int>, redraw: bool, applying: bool, server_reads: bool, run_id: int} */
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => MercureEvents::PROVIDER_MATCHES_CHANGED,
            'title_ids'  => $this->titleIds,
            'redraw'     => $this->redraw,
            'applying'   => $this->applying,
            'server_reads' => $this->serverReads,
            'run_id'     => $this->runId,
        ];
    }
}
