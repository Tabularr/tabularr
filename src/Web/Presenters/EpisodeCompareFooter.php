<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What the footer of Compare Episodes offers for the order compared: Set in Tabularr, which is
 * shown as already set while Tabularr uses the order, and Set in Plex, which is disabled with a
 * sentence saying why when Plex cannot be set to the order, so the person never lands in Set
 * Episode Order in Plex with no order chosen.
 *
 * An order Plex showed the series in when Tabularr last read it leaves Set in Plex pressable,
 * because a person can change the order in Plex itself, and Set in Plex reads Plex when it is
 * pressed. The sentence says when Tabularr last read the series' order from Plex.
 */
final readonly class EpisodeCompareFooter
{
    /** Plex can be set to the order. */
    public const string PLEX_READY = 'ready';

    /** No media server that sets episode orders shows the series, so Set in Plex is not drawn. */
    public const string PLEX_NONE = 'none';

    /** Plex showed the series in the order when Tabularr last read it. */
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
        public string $readAt,
    ) {}

    /**
     * @param EpisodeOrderLine $line The order compared.
     * @param bool $plexShows Whether a media server that sets episode orders shows the series.
     * @param string $wish The order as Set Episode Order in Media Servers names it, '' where Plex has no id for it.
     * @param string $readAt When Tabularr last read the series' order from Plex, as words that
     *                       follow "read", such as "on 2026-12-07 at 08:15", or '' where it is not known.
     * @param bool $usedInTabularr Whether Tabularr numbers the series by the order compared, which
     *                             a line's own mark does not say, because each provider's title row
     *                             holds an order of its own.
     */
    public static function of(EpisodeOrderLine $line, bool $plexShows, string $wish, string $readAt, bool $usedInTabularr): self
    {
        $plex = match (true) {
            !$plexShows                                         => self::PLEX_NONE,
            $line->inPlexNow !== ''                             => self::PLEX_NOW,
            $line->offered === EpisodeOrderLine::OFFERED && $wish !== '' => self::PLEX_READY,
            $line->offered === EpisodeOrderLine::OFFERED_UNKNOWN => self::PLEX_AFTER_REFRESH,
            $line->offered === EpisodeOrderLine::NOT_OFFERED || $line->offered === '' => self::PLEX_NOT_OFFERED,
            default                                             => self::PLEX_STOPPED,
        };

        $pressable = $plex === self::PLEX_READY || ($plex === self::PLEX_NOW && $wish !== '');

        return new self($line->name(), $usedInTabularr, $plex, $pressable ? $wish : '', $readAt);
    }

    /** Whether Set in Plex is drawn at all. */
    public function showsSetInPlex(): bool
    {
        return $this->plex !== self::PLEX_NONE;
    }

    /** Whether Set in Plex can be pressed, which it can wherever Plex can be set to the order. */
    public function canSetInPlex(): bool
    {
        return $this->wish !== '';
    }

    /**
     * The sentence beside Set in Plex: why it cannot be pressed, or which order Plex showed the
     * series in when Tabularr last read it, with when Tabularr read it where that is known.
     */
    public function plexSentence(): string
    {
        return (string) $this->plexSentenceText();
    }

    /** {@see plexSentence()}, with the order's name kept apart for the view. */
    public function plexSentenceText(): OrderNamedText
    {
        $when = $this->readAt !== '' ? ' ' . $this->readAt : '';

        return match (true) {
            $this->plex === self::PLEX_NONE => OrderNamedText::of(),
            $this->plex === self::PLEX_NOW  => OrderNamedText::of('Plex showed this series in ', OrderNamedText::name($this->name), ' when Tabularr last read its order from Plex' . $when . '.'),
            default                         => OrderNamedText::joined($this->whyNotInPlexText(), $when !== '' ? 'Tabularr last read this series\' order from Plex' . $when . '.' : ''),
        };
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
