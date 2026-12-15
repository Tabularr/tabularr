<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Library\EpisodeGuard\HeldEpisode;

/** One file's episode before and after an order change. */
final readonly class PlannedEpisode
{
    public ShownAs $shownNow;

    public ShownAs $shownThen;

    public OrderResult $result;

    /**
     * Why Tabularr cannot check the episode the server shows for the file now, where it would agree
     * with what Tabularr knows of the file, {@see HeldEpisode::whyNotKnown()}, or null where it can
     * or the server does not show the file as that episode. Such a file counts as not known rather
     * than right, as an Episode Matching card's cell counts it, because nothing compared the episode
     * ID the server shows with the one a proved match names.
     */
    public ?string $uncheckedNow;

    /** {@see $uncheckedNow} for the episode the order has at the file's number afterward. */
    public ?string $uncheckedThen;

    /**
     * Whether Tabularr cannot tell which episode the server shows for the file afterward, because the
     * server numbers each episode by its file, as Jellyfin and Emby do, and the provider's order lists
     * no episode at the file's number. Such a server may still show the right episode, from another
     * source of its own, so the file is not known rather than unmatched.
     */
    public bool $unlisted;

    /**
     * @param HeldEpisode|null $held What the app knows the file holds.
     * @param ServerEpisode|null $then What the order has at the file's number.
     * @param list<string> $origins The server's ids of the items whose watch marks it has afterward,
     *                              its own alone where the marks stay.
     * @param bool $byFile Whether the server numbers each episode by its file, so `$then` comes from
     *                     the provider's order rather than from the server's own list.
     * @param bool $onDisk Whether a file may be on disk at a path the server lists for the episode,
     *                     which is false where the server still lists the file at a path in a folder on
     *                     disk where no file is, such as its old file name after Rename in Sonarr until
     *                     the server scans its library. An Episode Matching card's cell counts no such
     *                     episode, because the file it held is on disk under another path, which the
     *                     cell counts as missing.
     * @param list<HeldEpisode> $fileHolds The episodes of a file that holds more of them than the server
     *                                     shows it as, where `$held` is null because no one of them is the
     *                                     episode the server shows.
     */
    public function __construct(
        public ServerEpisode $now,
        public ?HeldEpisode $held,
        public ?ServerEpisode $then,
        public array $origins,
        bool $byFile = false,
        public bool $onDisk = true,
        public array $fileHolds = [],
    ) {
        $this->unlisted = $byFile && $then === null;
        $shownNow = ShownAs::of($held, $now);
        $this->uncheckedNow = self::unchecked($shownNow, $held, $now);
        $this->shownNow = $this->uncheckedNow === null ? $shownNow : ShownAs::Unknown;
        $shownThen = $this->unlisted ? ShownAs::Unknown : ShownAs::of($held, $then);
        $this->uncheckedThen = $then === null ? null : self::unchecked($shownThen, $held, $then);
        $this->shownThen = $this->uncheckedThen === null ? $shownThen : ShownAs::Unknown;
        $this->result = OrderResult::of($this->shownNow, $this->shownThen);
    }

    /**
     * Why Tabularr cannot check a file a server shows as `$shown` by `$episode`, or null: a file it
     * shows as the right episode is right only where it shows the ID a proved match of that provider
     * names, {@see HeldEpisode::whyNotKnown()}, so a title or an ID that agrees with what Tabularr
     * knows only by the file's number, or by a match that waits for a person, checks nothing. A file
     * Sonarr manages that the server shows under IDs no match names is right where the server's
     * episode title agrees with Sonarr's, as a server's cell counts it.
     */
    private static function unchecked(ShownAs $shown, ?HeldEpisode $held, ServerEpisode $episode): ?string
    {
        return $shown === ShownAs::Right && $held !== null ? $held->whyNotKnown($episode->ids, $episode->title) : null;
    }

    /**
     * Whether the server shows another episode for it afterward, which is not known for a file
     * {@see $unlisted} names. It is the episode it shows now where {@see ServerEpisode::isSameAs()}
     * says so, as the follow-up read after the change judges it.
     */
    public function changes(): bool
    {
        return !$this->unlisted && !$this->now->isSameAs($this->then);
    }

    /** Whether its watch marks move or another file's join them. */
    public function mixes(): bool
    {
        return $this->origins !== [$this->now->remoteId];
    }
}
