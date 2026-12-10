<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One panel under an Episode Matching card's season table: one place the card's order has to
 * reach, such as Tabularr, a Plex server, or the files on disk, and what that place needs. A panel
 * says Done, a button, Not needed, Not possible, Not counted, Not yet, or Check in the server with
 * its reason, and names no order but the card's, which its sentences call "this order", except a
 * server's panel and the .plexmatch panel, which point to another order Plex lists because it shows
 * files wrong in the card's.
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
     * The server shows the series in the card's order but shows some of its files as the wrong
     * episode, lists no other order that has every file at its number, and a person checks the
     * series in the server, which the reason says how.
     */
    public const string CHECK = 'check';

    /** The place of Tabularr itself, which draws the brand's mark. */
    public const string TABULARR = 'tabularr';

    /** A media server, which draws its logo. */
    public const string SERVER = 'server';

    /** The series' .plexmatch files. */
    public const string PLEXMATCH = 'plexmatch';

    /** The series' files on disk. */
    public const string FILES = 'files';

    /** The provider the card's order comes from, TMDB or TVDB. */
    public const string PROVIDER = 'provider';

    /**
     * @param string $place {@see TABULARR}, {@see SERVER}, {@see PLEXMATCH}, {@see FILES}, or {@see PROVIDER}.
     * @param string $name The panel's heading, such as Tabularr, the server's name, or Files on Disk.
     * @param string $state {@see DONE}, {@see ACTION}, {@see WORKING}, {@see NOT_NEEDED}, {@see NOT_POSSIBLE}, or {@see CHECK}.
     * @param string $why The sentence under the state, '' for none.
     * @param EpisodeOrderWayAction|null $action The button of an {@see ACTION} panel.
     * @param string $logo The logo key of a media server's panel.
     * @param string $wish The order Set Episode Order opens with, for {@see EpisodeOrderWayAction::SetInPlex}.
     * @param string $url The page a link opens, for {@see EpisodeOrderWayAction::CorrectOnSite}.
     * @param string $linkLabel The link's tooltip, which says what the link opens, because its words
     *                          name only the site.
     * @param string $fact What a media server shows of the series now, such as "Plex shows all 100
     *                     files as the right episode.", under the panel's state, '' for any other place.
     * @param bool $factWrong Whether the server shows some files wrong, which makes the fact a
     *                        button that opens the server's Set Episode Order on the order it
     *                        shows the series in now, with those files marked.
     * @param string $warn A sentence that stands before the panel's button, which says what pressing
     *                     it would make worse, '' for none.
     * @param string $connection The key of the media server's connection Set Episode Order opens on,
     *                           '' for the first that holds the series.
     * @param string $typeLabel The name of the media server's type, such as Jellyfin, which the
     *                          button's words name.
     * @param bool $predicts Whether `$why` counts what the server would show from TMDB's or TVDB's
     *                       episodes, which the card replaces with the count from the server's own
     *                       list of the order as soon as it has read it.
     * @param string $after A sentence after `$why` that the count from the server's list leaves standing.
     */
    public function __construct(
        public string $place,
        public string $name,
        public string $state,
        public string $why = '',
        public ?EpisodeOrderWayAction $action = null,
        public string $logo = '',
        public string $wish = '',
        public string $url = '',
        public string $linkLabel = '',
        public string $fact = '',
        public bool $factWrong = false,
        public string $warn = '',
        public string $connection = '',
        public string $typeLabel = '',
        public bool $predicts = false,
        public string $after = '',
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

    /** The same panel with what its media server shows of the series now. */
    public function withFact(string $fact, bool $wrong): self
    {
        return clone($this, ['fact' => $fact, 'factWrong' => $wrong]);
    }

    /** The same panel, whose count the card replaces with the one from the server's own list where `$predicts`. */
    public function predicting(bool $predicts): self
    {
        return clone($this, ['predicts' => $predicts]);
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
            self::CHECK        => match ($this->typeLabel) {
                'Jellyfin' => 'Check in Jellyfin',
                'Emby'     => 'Check in Emby',
                default    => 'Check in Plex',
            },
            default            => '',
        };
    }
}
