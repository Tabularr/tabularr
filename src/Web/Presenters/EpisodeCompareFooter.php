<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What the footer of Compare Episodes offers for the order compared: Set in Tabularr, which is
 * shown as already set while Tabularr uses the order, and the button of each media server that
 * holds the series, Set in Plex, Set in Jellyfin, or Set in Emby, as the series' Episode Matching
 * card offers it. A server's button that cannot be pressed has the card's reason in the sentence
 * beside the buttons, so the person never opens Set Episode Order in Media Servers on an order the
 * server cannot show.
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
     */
    public static function of(EpisodeOrderLine $line, array $servers): self
    {
        return new self($line->name(), $line->inUse, $servers);
    }

    /**
     * What the footer says of the media servers: each sentence of a server whose button cannot be
     * pressed, is busy, or failed, once each, because two servers of a type can say the same.
     */
    public function serversText(): OrderNamedText
    {
        $said = [];
        $sentences = [];
        foreach ($this->servers as $server) {
            $sentence = $server->sentenceText($this->name);
            $key = (string) $sentence;
            if ($key === '' || isset($said[$key])) {
                continue;
            }
            $said[$key] = true;
            $sentences[] = $sentence;
        }

        return OrderNamedText::joined(...$sentences);
    }

    /** Whether the last Set of the order failed on a server, which the footer's line says in its error tone. */
    public function anyFailed(): bool
    {
        return array_any($this->servers, static fn(EpisodeCompareServer $server): bool => $server->failed);
    }

    /** The tooltip of Set in Tabularr, which says that Tabularr uses the order while it does. */
    public function tabularrTooltip(): string
    {
        return (string) $this->tabularrText();
    }

    /** {@see tabularrTooltip()}, with the order's name kept apart, for the footer's line. */
    public function tabularrText(): OrderNamedText
    {
        return $this->usedInTabularr
            ? OrderNamedText::of('Tabularr numbers this series by ', OrderNamedText::name($this->name), ' already.')
            : OrderNamedText::of('Numbers the TMDB episodes of this series by ', OrderNamedText::name($this->name), ' in Tabularr.');
    }
}
