<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * One app that uses an order of a series, which the Used By column of a season table marks with
 * the app's icon on that order's row: Tabularr on the order it numbers the series by, Sonarr on
 * TheTVDB's order it numbers the files in, and each media server on the order it shows the series
 * in. The users of a series keep one order, Tabularr, then the media manager, then the media
 * servers, so their icons line up across the rows, and all of them in one row means every app
 * agrees.
 */
final readonly class EpisodeOrderUser
{
    /** The logo key of Tabularr itself, which is no connection type and has no file of the logos. */
    public const string TABULARR = 'tabularr';

    /**
     * The state of an app that is being moved to the order: Tabularr while it fetches the episodes
     * in an order a person set or took back, and a media server while Tabularr sets its order.
     */
    public const string WAITING = 'waiting';

    /** The state of an app whose move to the order failed, which the tooltip says why. */
    public const string FAILED = 'failed';

    /** The kind of a media server that shows a series in the order set on it, which Plex is. */
    public const string SHOW_ORDER = 'show-order';

    /**
     * The kind of a media server that numbers each episode by its file and shows the provider's
     * episode at that number in the series' display order, which Jellyfin and Emby are.
     */
    public const string DISPLAY_ORDER = 'display-order';

    /**
     * @param string $logo The key of the app's logo, {@see Logo::keys()} or {@see TABULARR}.
     * @param string $name The app's or the server's name, which the icon's accessible name gives.
     * @param string $why The tooltip, which names the app and says why it uses the order.
     * @param int|null $line The index of the order among the series' lines, or null when the season
     *                       table has no row for it, which a line under the table then says.
     * @param string $state '' for an app that uses the order, {@see WAITING} for one that is being
     *                      moved to it, or {@see FAILED} for one whose move failed.
     * @param string $kind {@see SHOW_ORDER} or {@see DISPLAY_ORDER} for a media server, '' for
     *                     Tabularr and the media manager.
     * @param int $connectionId The media server's connection, 0 for any other app.
     * @param string $typeLabel The name of the media server's type, such as Jellyfin.
     * @param list<int|null> $lists The rows of the orders a server lists for the series, null for
     *                              one the season table has no row for. A Jellyfin or Emby server
     *                              lists only the rows Tabularr can set it to.
     * @param bool $listsRead Whether the server has listed its orders for the series, which Plex
     *                        does only after it refreshes the series, and Jellyfin and Emby at a
     *                        sync.
     * @param bool $readsNfo Whether the library that holds the series reads NFO files.
     * @param bool $orderUnread Whether Tabularr has not read the order a Plex server shows the
     *                          series in yet, which leaves its line null.
     * @param string $readsFrom The provider a Jellyfin or Emby server reads the series' episodes
     *                          from, TVDB or TMDB, which the IDs on its episodes say, or '' where
     *                          they say neither.
     * @param array<int, string> $wishes The order Set Episode Order opens with to set the server to
     *                                   the order on each row it lists, by the row.
     * @param string $connectionKey The key of the media server's connection, which the dialog opens on.
     * @param string $url Where a click on the app's icon opens the series in that app: Tabularr's
     *                    page of the series, the media manager's series page, or the media
     *                    server's page of the series, or '' for an app with no address to link to.
     * @param string $opens The app's name as the tooltip says where the click goes, such as Sonarr
     *                      or the server's name.
     * @param string $connectionName The name of the media manager's connection, which heads its
     *                               panel under the card, '' for any other app.
     */
    public function __construct(
        public string $logo,
        public string $name,
        public string $why,
        public ?int $line,
        public string $state = '',
        public string $kind = '',
        public int $connectionId = 0,
        public string $typeLabel = '',
        public array $lists = [],
        public bool $listsRead = false,
        public bool $readsNfo = false,
        public bool $orderUnread = false,
        public string $readsFrom = '',
        public array $wishes = [],
        public string $connectionKey = '',
        public string $url = '',
        public string $opens = '',
        public string $connectionName = '',
    ) {}

    /** The same app with the address its icon opens the series at, in the app named `$opens`. */
    public function withLink(string $url, string $opens): self
    {
        return clone($this, ['url' => $url, 'opens' => $opens]);
    }

    /**
     * The app's icon in the Used By column with its tooltip. An app with an address is a link to the
     * series in that app, whose tooltip keeps why the app uses the order and adds where the click
     * goes: a media manager or media server opens in a new tab, and Tabularr's page opens in place,
     * as the title of a card does. `$linkTabularr` is false on the series' own page, where Tabularr's
     * icon would open the page it is on. The waiting and failed states keep their look in a link.
     */
    public function usedByHtml(bool $linkTabularr = true): string
    {
        $linked = $this->url !== '' && ($linkTabularr || $this->logo !== self::TABULARR);
        if (!$linked) {
            return '<span class="pm-users__app" data-tooltip="' . ViewEscape::escape($this->why) . '">' . $this->appIconHtml() . '</span>';
        }
        $tip = $this->why . ' Click to open this series in ' . $this->opens . '.';
        $newTab = $this->logo === self::TABULARR ? '' : ' target="_blank" rel="noreferrer noopener"';

        return '<a class="pm-users__app pm-users__app--link" href="' . ViewEscape::escape($this->url) . '"' . $newTab . ' data-tooltip="' . ViewEscape::escape($tip) . '">' . $this->appIconHtml($tip) . '</a>';
    }

    /**
     * The app's icon in the line under the season table, for an app whose order has no row, which
     * is a link to the series in that app as its icon in the Used By column is. The line prints why
     * the app uses its order beside the icon, so the link's tooltip says only where the click goes.
     */
    public function elsewhereHtml(bool $linkTabularr = true): string
    {
        if ($this->url === '' || (!$linkTabularr && $this->logo === self::TABULARR)) {
            return $this->appIconHtml();
        }
        $tip = 'Click to open this series in ' . $this->opens . '.';
        $newTab = $this->logo === self::TABULARR ? '' : ' target="_blank" rel="noreferrer noopener"';

        return '<a class="pm-users__app pm-users__app--link" href="' . ViewEscape::escape($this->url) . '"' . $newTab . ' data-tooltip="' . ViewEscape::escape($tip) . '">' . $this->appIconHtml($tip) . '</a>';
    }

    /**
     * The same app as a media server, with what the panels of an Episode Matching card read of it.
     *
     * @param list<int|null> $lists
     * @param array<int, string> $wishes
     */
    public function asServer(string $kind, int $connectionId, string $typeLabel, array $lists = [], bool $listsRead = false, bool $readsNfo = false, array $wishes = [], string $connectionKey = ''): self
    {
        return clone($this, ['kind' => $kind, 'connectionId' => $connectionId, 'typeLabel' => $typeLabel, 'lists' => $lists, 'listsRead' => $listsRead, 'readsNfo' => $readsNfo, 'wishes' => $wishes, 'connectionKey' => $connectionKey]);
    }

    /**
     * The app's icon in the Used By column, named by its tooltip for a screen reader. Tabularr's
     * icon is the brand's mark, the light one on the Light theme and the dark one on the Dark
     * theme, because Tabularr is no connection type and has no file of the logos. While the app is
     * being moved to the order the spinner stands in the icon's place, marked with
     * `data-order-waiting`, which draws the table again when a task ends, and a move that failed
     * is the failure's mark.
     */
    public function appIconHtml(?string $label = null): string
    {
        $label = ViewEscape::escape($label ?? $this->why);

        return match (true) {
            $this->state === self::WAITING => '<span class="pm-users__logo pm-users__logo--waiting" role="img" aria-label="' . $label . '" data-order-waiting>' . Spinner::html() . '</span>',
            $this->state === self::FAILED  => '<span class="pm-users__logo pm-users__logo--failed" role="img" aria-label="' . $label . '">' . Icon::ErrorAlert->html() . '</span>',
            $this->logo === self::TABULARR => '<span class="pm-users__logo pm-users__logo--tabularr" role="img" aria-label="' . $label . '"><span class="logo" aria-hidden="true"></span></span>',
            default                        => '<span class="pm-users__logo" role="img" aria-label="' . $label . '">' . Logo::html($this->logo) . '</span>',
        };
    }
}
