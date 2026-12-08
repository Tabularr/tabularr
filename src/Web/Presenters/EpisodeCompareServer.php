<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;

/**
 * One media server's button in the footer of Compare Episodes, drawn from the panel the series'
 * Episode Matching card shows for that server, so Compare Episodes offers what the card offers:
 * Set in Plex, Set in Jellyfin, or Set in Emby for each media server that holds the series, with
 * the card's state of each. The button is ready where the card's panel offers its Set, busy while
 * Tabularr sets the order there, pressed where the server shows the series in the order already,
 * and off with the panel's reason otherwise, such as an order the server does not list.
 */
final readonly class EpisodeCompareServer
{
    /**
     * @param EpisodeOrderReach $panel The card's panel of the server.
     * @param bool $failed Whether the last Set of this order on the server failed, which the
     *                     panel's sentence then says.
     */
    public function __construct(public EpisodeOrderReach $panel, public bool $failed = false) {}

    /**
     * The button of each media server that holds the series, from the card's panels of the order on
     * line `$card`, in the card's order of servers.
     *
     * @return list<self>
     */
    public static function listOf(EpisodeOrderReviewRow $row, int $card, DateFormatter $dates, ?string $today = null): array
    {
        $servers = [];
        foreach ($row->reaches($card, $dates, $today) as $panel) {
            if ($panel->place !== EpisodeOrderReach::SERVER) {
                continue;
            }
            $failed = array_any($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->kind !== ''
                && $user->line === $card
                && $user->state === EpisodeOrderUser::FAILED
                && $user->name === $panel->name
                && $user->connectionKey === $panel->connection);
            $servers[] = new self($panel, $failed);
        }

        return $servers;
    }

    /** Whether the button can be pressed: the card's panel offers its Set on an order the server lists. */
    public function canSet(): bool
    {
        return $this->panel->state === EpisodeOrderReach::ACTION
            && $this->panel->action === EpisodeOrderWayAction::SetInPlex
            && $this->panel->wish !== '';
    }

    /** Whether Tabularr is setting the order on the server now. */
    public function isBusy(): bool
    {
        return $this->panel->state === EpisodeOrderReach::WORKING;
    }

    /** Whether the server shows the series in the order already, with every file right. */
    public function isDone(): bool
    {
        return $this->panel->state === EpisodeOrderReach::DONE;
    }

    /**
     * The sentence the footer says of the server, which keeps to what the marks in the order's box
     * cannot say: why the last Set failed, or the card's warning before a ready Set. Every other
     * state leaves the line to the marks and the button's tooltip.
     */
    public function sentenceText(): string
    {
        return match (true) {
            $this->failed    => $this->panel->why,
            $this->canSet()  => $this->panel->warn,
            default          => '',
        };
    }

    /**
     * The button's tooltip: what a ready Set would do and what to mind first, that the server shows
     * the series in the order already, or why the button is off, such as an order the server does
     * not list.
     */
    public function tooltip(string $orderName): string
    {
        return match (true) {
            $this->isDone() => $this->panel->name . ' shows this series in ' . $orderName . ' already.',
            default         => trim(implode(' ', array_filter([$this->panel->why, $this->canSet() ? $this->panel->warn : ''], static fn(string $part): bool => $part !== ''))),
        };
    }
}
