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

    /**
     * @param string $logo The key of the app's logo, {@see Logo::keys()} or {@see TABULARR}.
     * @param string $name The app's or the server's name, which the icon's accessible name gives.
     * @param string $why The tooltip, which names the app and says why it uses the order.
     * @param int|null $line The index of the order among the series' lines, or null when the season
     *                       table has no row for it, which a line under the table then says.
     * @param string $state '' for an app that uses the order, {@see WAITING} for one that is being
     *                      moved to it, or {@see FAILED} for one whose move failed.
     */
    public function __construct(
        public string $logo,
        public string $name,
        public string $why,
        public ?int $line,
        public string $state = '',
    ) {}

    /**
     * The app's icon in the Used By column, named by its tooltip for a screen reader. Tabularr's
     * icon is the brand's mark, the light one on the Light theme and the dark one on the Dark
     * theme, because Tabularr is no connection type and has no file of the logos. While the app is
     * being moved to the order the spinner stands in the icon's place, marked with
     * `data-order-waiting`, which draws the table again when a task ends, and a move that failed
     * is the failure's mark.
     */
    public function appIconHtml(): string
    {
        $label = ViewEscape::escape($this->why);

        return match (true) {
            $this->state === self::WAITING => '<span class="pm-users__logo pm-users__logo--waiting" role="img" aria-label="' . $label . '" data-order-waiting>' . Spinner::html() . '</span>',
            $this->state === self::FAILED  => '<span class="pm-users__logo pm-users__logo--failed" role="img" aria-label="' . $label . '">' . Icon::ErrorAlert->html() . '</span>',
            $this->logo === self::TABULARR => '<span class="pm-users__logo pm-users__logo--tabularr" role="img" aria-label="' . $label . '"><span class="logo" aria-hidden="true"></span></span>',
            default                        => '<span class="pm-users__logo" role="img" aria-label="' . $label . '">' . Logo::html($this->logo) . '</span>',
        };
    }
}
