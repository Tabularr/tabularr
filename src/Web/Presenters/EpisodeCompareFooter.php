<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What the footer of Compare Episodes offers for the order compared: Set in Tabularr, which is
 * shown as already set while Tabularr uses the order, and the button of each media server that
 * holds the series, Set in Plex, Set in Jellyfin, or Set in Emby, as the series' Episode Matching
 * card offers it. Who uses the order is what the marks in the order's box show, so each button's
 * tooltip says its state, and the sentence beside the buttons keeps to what the marks cannot say:
 * why a Set failed, and the card's warning before a ready Set.
 */
final readonly class EpisodeCompareFooter
{
    /**
     * @param list<EpisodeCompareServer> $servers
     */
    private function __construct(
        public string $name,
        public bool $usedInTabularr,
        public array $servers,
    ) {}

    /**
     * @param EpisodeOrderLine $line The order compared.
     * @param list<EpisodeCompareServer> $servers The button of each media server that holds the series.
     * @param bool $usedInTabularr Whether Tabularr numbers the series by the order compared, which
     *                             a line's own mark does not say, because each provider's title row
     *                             holds an order of its own.
     */
    public static function of(EpisodeOrderLine $line, array $servers, bool $usedInTabularr): self
    {
        return new self($line->name(), $usedInTabularr, $servers);
    }

    /**
     * What the footer says of the media servers: why a Set failed and the card's warning before a
     * ready Set, each once, because two servers of a type can say the same.
     */
    public function serversText(): string
    {
        $sentences = array_map(static fn(EpisodeCompareServer $server): string => $server->sentenceText(), $this->servers);

        return implode(' ', array_values(array_unique(array_filter($sentences, static fn(string $sentence): bool => $sentence !== ''))));
    }

    /** Whether the last Set of the order failed on a server, which the footer's line says in its error tone. */
    public function anyFailed(): bool
    {
        return array_any($this->servers, static fn(EpisodeCompareServer $server): bool => $server->failed);
    }

    /** The tooltip of Set in Tabularr: that Tabularr uses the order while it does, or what the button does. */
    public function tabularrTooltip(): string
    {
        return $this->usedInTabularr
            ? 'Tabularr numbers this series by ' . $this->name . ' already.'
            : 'Numbers the TMDB episodes of this series by ' . $this->name . ' in Tabularr.';
    }
}
