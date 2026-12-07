<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What the footer of Compare Episodes offers for the order compared: Set in Tabularr, which is
 * shown as already set while Tabularr uses the order, and Set in Plex, which is disabled with a
 * sentence saying why when Plex cannot be set to the order, so the person never lands in Set
 * Episode Order in Plex with no order chosen.
 */
final readonly class EpisodeCompareFooter
{
    /** Plex can be set to the order. */
    public const string PLEX_READY = 'ready';

    /** No media server that sets episode orders shows the series, so Set in Plex is not drawn. */
    public const string PLEX_NONE = 'none';

    /** Plex shows the series in the order already. */
    public const string PLEX_NOW = 'now';

    /** Plex does not offer the order for the series. */
    public const string PLEX_NOT_OFFERED = 'not-offered';

    /** Plex lists TMDB's other orders for the series only after it refreshes the series. */
    public const string PLEX_AFTER_REFRESH = 'after-refresh';

    /** Plex stopped offering TheTVDB's orders. */
    public const string PLEX_STOPPED = 'stopped';

    private function __construct(
        public string $name,
        public bool $usedInTabularr,
        public string $plex,
        public string $wish,
    ) {}

    /**
     * @param EpisodeOrderLine $line The order compared.
     * @param bool $plexShows Whether a media server that sets episode orders shows the series.
     * @param string $wish The order as Set Episode Order in Plex names it, '' where Plex has no id for it.
     */
    public static function of(EpisodeOrderLine $line, bool $plexShows, string $wish): self
    {
        $plex = match (true) {
            !$plexShows                                         => self::PLEX_NONE,
            $line->inPlexNow !== ''                             => self::PLEX_NOW,
            $line->offered === EpisodeOrderLine::OFFERED && $wish !== '' => self::PLEX_READY,
            $line->offered === EpisodeOrderLine::OFFERED_UNKNOWN => self::PLEX_AFTER_REFRESH,
            $line->offered === EpisodeOrderLine::NOT_OFFERED || $line->offered === '' => self::PLEX_NOT_OFFERED,
            default                                             => self::PLEX_STOPPED,
        };

        return new self($line->name(), $line->inUse, $plex, $plex === self::PLEX_READY ? $wish : '');
    }

    /** Whether Set in Plex is drawn at all. */
    public function showsSetInPlex(): bool
    {
        return $this->plex !== self::PLEX_NONE;
    }

    /** Whether Set in Plex can be pressed. */
    public function canSetInPlex(): bool
    {
        return $this->plex === self::PLEX_READY;
    }

    /**
     * Why Set in Plex cannot be pressed, naming another way where one helps, or '' when it can.
     * The footer shows it beside the disabled button.
     */
    public function whyNotInPlex(): string
    {
        return (string) $this->whyNotInPlexText();
    }

    /** {@see whyNotInPlex()}, with the order's name kept apart for the view. */
    public function whyNotInPlexText(): OrderNamedText
    {
        $name = OrderNamedText::name($this->name);

        return match ($this->plex) {
            self::PLEX_NOW           => OrderNamedText::of('Plex shows this series in ', $name, ' already.'),
            self::PLEX_NOT_OFFERED   => OrderNamedText::of('Plex does not offer ', $name, ' for this series. Write .plexmatch Files has Plex show each file as the right episode in the order Plex uses.'),
            self::PLEX_AFTER_REFRESH => OrderNamedText::of('Plex lists TMDB\'s other orders for this series once it refreshes the series, and it has not listed ', $name, ' yet.'),
            self::PLEX_STOPPED       => OrderNamedText::of('Plex stopped offering TVDB\'s orders, so it cannot be set to ', $name, '. Write .plexmatch Files has Plex show each file as the right episode in the order Plex uses.'),
            default                  => OrderNamedText::of(),
        };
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
