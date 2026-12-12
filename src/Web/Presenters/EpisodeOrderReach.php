<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One panel under an Episode Matching card's season table: one place the card's order has to
 * reach, such as Tabularr, a Plex server, or the files on disk, and what that place needs. A panel
 * says Done, a button, Not needed, Not possible, Not counted, Not yet, Not read yet, no chip
 * where the season table counts what the server shows wrong, Change in the server, or Refresh in Plex with its reason, names no order but the card's, which its sentences call "this order", and its button
 * acts on the card's order alone.
 */
final readonly class EpisodeOrderReach
{
    /** The place shows the series in the card's order already. */
    public const string DONE = 'done';

    /** A button moves the place to the card's order. */
    public const string ACTION = 'action';

    /** The place is being moved to the card's order, and the card is drawn again when that ends. */
    public const string WORKING = 'working';

    /** The place needs nothing for the card's order. */
    public const string NOT_NEEDED = 'not-needed';

    /** Tabularr cannot move the place to the card's order, which the reason says why. */
    public const string NOT_POSSIBLE = 'not-possible';

    /**
     * Tabularr has not counted the files in the card's order yet, so the panel gives no advice, and
     * Tabularr's panel offers Fetch Other Orders, which counts them.
     */
    public const string NOT_COUNTED = 'not-counted';

    /** The place's button is offered once something under way ends, which the reason names. */
    public const string NOT_YET = 'not-yet';

    /**
     * Tabularr cannot tell whether the place needs anything for the card's order, because files of
     * the order wait for a person to check them, which the reason says without a count.
     */
    public const string NOT_KNOWN = 'not-known';

    /**
     * The server shows the series in the card's order but does not show every file right, which the
     * season table's cell counts, or it is still applying the order, which the cell says. The panel's
     * chip says Set, with the icon of an episode order and not Done's check, because the order is set
     * there and only Done says every file is right, and it repeats no count. Its sentence says the
     * server shows the series in the order, and it has no button, because the order is set there, and
     * the cell opens the dialog of the files the server shows wrong.
     */
    public const string IN_USE = 'in-use';

    /**
     * The server shows the series in the card's order, and Tabularr holds no read of which episode
     * it shows for each file, as the season table's cell says Not read yet.
     */
    public const string NOT_READ = 'not-read';

    /**
     * Tabularr cannot move a Jellyfin or Emby server to the card's order, but a person can by
     * changing the series' library in the server, which the reason says how.
     */
    public const string CHANGE = 'change';

    /**
     * Plex has not listed TMDB's orders for the series, and Tabularr knows no connection to ask
     * Plex for a refresh with, so a person refreshes the series in Plex, which the reason says how.
     */
    public const string REFRESH = 'refresh';

    /** The place of Tabularr itself, which draws the brand's mark. */
    public const string TABULARR = 'tabularr';

    /** A media server, which draws its logo. */
    public const string SERVER = 'server';

    /** The series' .plexmatch files. */
    public const string PLEXMATCH = 'plexmatch';

    /** The series' files on disk. */
    public const string FILES = 'files';

    /** The media manager that names the series' files, Sonarr, under the order it numbers them by. */
    public const string MANAGER = 'manager';

    /** The provider the card's order comes from, TMDB or TVDB. */
    public const string PROVIDER = 'provider';

    /**
     * @param string $place {@see TABULARR}, {@see SERVER}, {@see MANAGER}, {@see PLEXMATCH}, {@see FILES}, or {@see PROVIDER}.
     * @param string $name The panel's heading, such as Tabularr, the server's name, or Files on Disk.
     * @param string $state {@see DONE}, {@see ACTION}, {@see WORKING}, {@see NOT_NEEDED}, {@see NOT_POSSIBLE}, {@see IN_USE}, {@see NOT_READ}, {@see CHANGE}, or {@see REFRESH}.
     * @param string $why The sentence under the state, '' for none.
     * @param EpisodeOrderPanelAction|null $action The button of an {@see ACTION} panel.
     * @param string $logo The logo key of a media server's panel.
     * @param string $wish The order Set Episode Order opens with, for {@see EpisodeOrderPanelAction::SetInPlex}.
     * @param string $url The page a link opens, for {@see EpisodeOrderPanelAction::CorrectOnSite}.
     * @param string $linkLabel The link's tooltip, which says what the link opens, because its words
     *                          name only the site.
     * @param string $warn A sentence that stands before the panel's button, which says what pressing
     *                     it would make worse, '' for none.
     * @param string $connection The key of the media server's connection Set Episode Order opens on,
     *                           '' for the first that holds the series.
     * @param string $typeLabel The name of the media server's type, such as Jellyfin, which the
     *                          button's words name.
     * @param bool $predicts Whether `$why` counts what the server would show from TMDB's or TVDB's
     *                       episodes, which the card replaces with the count from the server's own
     *                       list of the order as soon as it has read it.
     * @param string $off Why the button is off, which its tooltip says, '' while it is on.
     * @param string $instruction What a person does elsewhere so the panel's button works, which
     *                            stands under `$why`, '' for none.
     */
    public function __construct(
        public string $place,
        public string $name,
        public string $state,
        public string $why = '',
        public ?EpisodeOrderPanelAction $action = null,
        public string $logo = '',
        public string $wish = '',
        public string $url = '',
        public string $linkLabel = '',
        public string $warn = '',
        public string $connection = '',
        public string $typeLabel = '',
        public bool $predicts = false,
        public string $off = '',
        public string $instruction = '',
    ) {}

    /**
     * The words of a Set button, which name the type of the server it sets, such as "Set in
     * Jellyfin…". Each is written whole, so the manual's check finds the label it names.
     */
    public function setLabel(): string
    {
        return match ($this->typeLabel) {
            'Jellyfin' => 'Set in Jellyfin…',
            'Emby'     => 'Set in Emby…',
            default    => 'Set in Plex…',
        };
    }

    /** The same panel, whose count the card replaces with the one from the server's own list where `$predicts`. */
    public function predicting(bool $predicts): self
    {
        return clone($this, ['predicts' => $predicts]);
    }

    /** The same panel with its button off for this reason, or on for ''. */
    public function withOff(string $off): self
    {
        return clone($this, ['off' => $off]);
    }

    /** The same panel with what a person does elsewhere so its button works, under its sentence. */
    public function withInstruction(string $instruction): self
    {
        return clone($this, ['instruction' => $instruction]);
    }

    /** The same panel with a sentence before its button. */
    public function withWarn(string $warn): self
    {
        return clone($this, ['warn' => $warn]);
    }

    /** The words of the panel's state, which stand where a button would. */
    public function stateWords(): string
    {
        return match ($this->state) {
            self::DONE         => 'Done',
            self::NOT_NEEDED   => 'Not needed',
            self::NOT_POSSIBLE => 'Not possible',
            self::NOT_COUNTED  => 'Not counted',
            self::NOT_YET      => 'Not yet',
            self::NOT_KNOWN    => 'Not known',
            self::IN_USE       => 'Set',
            self::NOT_READ     => 'Not read yet',
            self::CHANGE       => $this->typeLabel === 'Emby' ? 'Change in Emby' : 'Change in Jellyfin',
            self::REFRESH      => 'Refresh in Plex',
            default            => '',
        };
    }
}
