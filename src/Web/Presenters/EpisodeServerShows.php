<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;

/**
 * What one media server shows of one series on Metadata Matches' Episode Matching area: how many of the
 * series' files it holds, how many of them it shows as another episode or as none, how many of them
 * Tabularr cannot tell the episode of, and how many files on disk it holds no episode of. The
 * specials are counted apart, because Tabularr counts no special in an episode order, so no order
 * puts one right. A card's season table cell and the server's panel under it both read this one count,
 * so the two never disagree.
 */
final readonly class EpisodeServerShows
{
    /**
     * @param int $unknown The files it holds whose episode Tabularr cannot tell, which Set Episode
     *                     Order in Media Servers says Not known of.
     * @param int $notHeld The files on disk, specials left out, that the server holds no episode of.
     * @param string $applyingAt When Tabularr reads the series again while the server does not show
     *                           the order Set Episode Order set yet, such as "at 10:42 AM", '' when it does.
     *                           Its counts then say nothing, so none is shown, see {@see applying()}.
     */
    public function __construct(
        public int $connectionId,
        public string $name,
        public string $service,
        public int $files,
        public int $another,
        public int $unmatched,
        public bool $readsHints = false,
        public string $typeLabel = '',
        public int $specials = 0,
        public int $unknown = 0,
        public int $notHeld = 0,
        public string $applyingAt = '',
    ) {}

    /**
     * The same count while the server is still applying the order Set Episode Order set, with when
     * Tabularr reads the series again, from {@see readAgainAt()}.
     */
    public function withApplying(string $at): self
    {
        return clone($this, ['applyingAt' => $at]);
    }

    /**
     * Whether the server is still applying the order Set Episode Order set to the series, which a
     * media server needs from under a minute to a few minutes for. Its files are then moving, so a
     * read counts files as wrong, missing, or not known that are only on their way, and the card's
     * cell, the server's line in the card's warning, and the dialog of the files the server shows
     * wrong say so and show no count until a later read finds the server done.
     */
    public function applying(): bool
    {
        return $this->applyingAt !== '';
    }

    /** What the server shows while it is still applying a new order, after its name. */
    public function applyingSentence(): string
    {
        return self::applyingText($this->applyingAt);
    }

    /**
     * What a server still applying a new order shows, after its name, with when Tabularr reads the
     * series again, such as "is still applying the new order. Tabularr reads this series again at
     * 10:58 AM", which the cell's tooltip, the server's line on the card, and the dialog of the files
     * it shows wrong all say.
     */
    public static function applyingText(string $at): string
    {
        return 'is still applying the new order. Tabularr reads this series again ' . $at;
    }

    /**
     * The event the dialog of the files a server shows wrong sends when it read the server, which the
     * card's cell of that series and server listens for, such as `server-shows-read-8-lab-plex`. It
     * names the series and the connection itself, because the app allows no script in an attribute,
     * so a trigger cannot pick one event out by its detail.
     */
    public static function readEvent(int $titleId, string $connectionKey): string
    {
        return 'server-shows-read-' . $titleId . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $connectionKey);
    }

    /**
     * The id of a card's server cell that opens the dialog of what the server shows wrong, the same
     * however often the cell is drawn again, so closing that dialog gives the focus back to the cell
     * that opened it after the dialog's read of the server drew it again with another count.
     */
    public static function cellId(int $titleId, string $connectionKey): string
    {
        return 'server-shows-cell-' . $titleId . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $connectionKey);
    }

    /**
     * When Tabularr reads a series again, after "again": the time of day, such as "at 10:42 AM", in the
     * zone of the app's dates, or, once that time is over a minute past, that it reads the series when
     * Finish Media Server Reads runs, because the task waits behind other work or its queue is paused,
     * and a time that has passed would say a read that did not happen.
     */
    public static function readAgainAt(int $at, \DateTimeZone $zone, int $now): string
    {
        return $at + 60 < $now ? 'when Finish Media Server Reads runs' : 'at ' . new \DateTimeImmutable('@' . $at)->setTimezone($zone)->format('g:i A');
    }

    /**
     * What a sync stored of the server's episodes of the series, where the season table counts
     * `$onDisk` files on disk outside the specials, so each file the server holds no episode of is missing.
     * A file the server shows with no episode ID, where it holds none for any file of the series, is
     * one Tabularr cannot tell the episode of. An episode the server holds only as a part of a file it
     * shows as another one, `shared`, is not missing.
     *
     * @param array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int, specials?: int, unknown?: int, shared?: int} $row
     * @param bool $readsHints Whether the server reads the .plexmatch files Tabularr writes.
     * @param string $typeLabel The name of the server's type, such as Jellyfin.
     * @param string $applyingAt See the constructor.
     */
    public static function of(array $row, bool $readsHints, string $typeLabel, int $onDisk = 0, string $applyingAt = ''): self
    {
        return new self($row['connectionId'], $row['name'], $row['service'], $row['files'], $row['another'], $row['unmatched'], $readsHints, $typeLabel, $row['specials'] ?? 0, $row['unknown'] ?? 0, max(0, $onDisk - $row['files'] - ($row['shared'] ?? 0)), $applyingAt);
    }

    /**
     * What the server shows of the series by the read Set Episode Order in Media Servers kept, each
     * file once by its path: how many files it shows as another episode or as none, with a file it
     * shows in season 0 counted apart as a special, as a sync's count leaves the specials out, and
     * each file on disk the read lists no episode of counted as missing. An episode the read lists
     * at a path that is no longer on disk counts as no file, because the file it held is on disk
     * under another path, which counts as missing, so no file is counted twice.
     *
     * @param EpisodeOrderPlan $shownNow The server's episodes, each with what it shows of its file now.
     */
    public static function ofKeptRead(EpisodeOrderPlan $shownNow, string $name, string $typeLabel, int $connectionId = 0, string $service = '', bool $readsHints = false): self
    {
        $special = static fn(PlannedEpisode $episode): bool => $episode->now->season === 0;
        $counted = static fn(ShownAs $shown, bool $ofSpecials): int => $shownNow->files(static fn(PlannedEpisode $episode): bool => $episode->onDisk && $episode->shownNow === $shown && $special($episode) === $ofSpecials);

        return new self(
            $connectionId,
            $name,
            $service,
            $shownNow->files(static fn(PlannedEpisode $episode): bool => $episode->onDisk && !$special($episode)),
            $counted(ShownAs::Another, false),
            $counted(ShownAs::Unmatched, false),
            $readsHints,
            $typeLabel,
            $counted(ShownAs::Another, true),
            $shownNow->files(static fn(PlannedEpisode $episode): bool => $episode->onDisk && !$special($episode) && self::notKnown($episode)),
            $shownNow->notHeld,
        );
    }

    /**
     * Whether a file the server does not show wrong is not known, as {@see ShownEpisodeRepository::seriesOnServers()}
     * counts it: the server tells too little, or it does not show the file by the ID a proved match
     * of that provider names, which {@see PlannedEpisode::$uncheckedNow} says, so a file shown at the
     * number its file name gives is not counted right on that alone.
     */
    private static function notKnown(PlannedEpisode $episode): bool
    {
        return $episode->shownNow === ShownAs::Unknown;
    }

    /** Whether every file the server shows wrong is a special, and it shows every other file right. */
    public function wrongSpecialsAlone(): bool
    {
        return $this->allCorrect() && $this->specials > 0;
    }

    /**
     * What the server shows where every file it shows wrong is a special, after its name: how many,
     * that no order puts them right, because Tabularr counts no special in an episode order, and the
     * server's own control that matches the series again, which its type's descriptor names, such as
     * Fix Match in Plex and Identify in Jellyfin and Emby.
     */
    public function specialsSentence(): string
    {
        $type = $this->typeLabel !== '' ? $this->typeLabel : $this->name;
        $them = $this->specials === 1 ? 'it' : 'them';
        $control = ConnectionTypes::find($this->service)->rematchControl ?? 'Identify';

        return 'shows ' . CountFormatter::withNoun($this->specials, 'special', 'specials') . ' as the wrong episode. Tabularr counts no special in an episode order, so no order puts ' . $them . ' right, and ' . $control . ' on the series in ' . $type . ' matches ' . $them . ' again';
    }

    /** The files the server shows as another episode or as none. */
    public function wrong(): int
    {
        return $this->another + $this->unmatched;
    }

    /** The files the server shows as no episode, with the files on disk it holds no episode of. */
    public function missing(): int
    {
        return $this->unmatched + $this->notHeld;
    }

    /** The files the server holds and shows as the right episode. */
    public function right(): int
    {
        return max(0, $this->files - $this->wrong() - $this->unknown);
    }

    /** Whether the server shows every file on disk as the right episode, specials left out. */
    public function allCorrect(): bool
    {
        return $this->another === 0 && $this->missing() === 0 && $this->unknown === 0;
    }

    /**
     * What a card's cell and the chip of the server's panel say of the files it does not show
     * right, each value apart, with a non-breaking space so a number never wraps apart from its
     * word: "N wrong", "N missing", and "N not known". Empty where it shows every file right.
     *
     * @return list<string>
     */
    public function problemValues(): array
    {
        $nbsp = "\u{a0}";

        return array_values(array_filter([
            $this->another > 0 ? CountFormatter::format($this->another) . $nbsp . 'wrong' : '',
            $this->missing() > 0 ? CountFormatter::format($this->missing()) . $nbsp . 'missing' : '',
            $this->unknown > 0 ? CountFormatter::format($this->unknown) . $nbsp . 'not' . $nbsp . 'known' : '',
        ], static fn(string $value): bool => $value !== ''));
    }

    /** What the server shows, after its name. */
    public function sentence(): string
    {
        $shown = array_values(array_filter([
            $this->another > 0 ? CountFormatter::withNoun($this->another, 'file', 'files') . ' as the wrong episode' : '',
            $this->unmatched > 0 ? CountFormatter::withNoun($this->unmatched, 'file', 'files') . ' as no episode' : '',
        ], static fn(string $part): bool => $part !== ''));
        $wrong = implode(' and ', array_filter([
            $shown === [] ? '' : 'shows ' . implode(' and ', $shown),
            $this->notHeld > 0 ? 'holds no episode of ' . CountFormatter::withNoun($this->notHeld, 'file', 'files') : '',
        ], static fn(string $part): bool => $part !== ''));
        $right = $this->right();
        if ($this->unknown > 0) {
            return match (true) {
                $wrong !== '' => $wrong . ', and Tabularr cannot tell which episode it shows for ' . CountFormatter::withNoun($this->unknown, 'other file', 'other files'),
                $right > 0 => 'shows ' . CountFormatter::withNoun($right, 'file', 'files') . ' as the right episode, and Tabularr cannot tell which episode it shows for the other ' . CountFormatter::format($this->unknown),
                default => 'holds ' . CountFormatter::withNoun($this->unknown, 'file', 'files') . ' of this series, and Tabularr cannot tell which episode it shows for ' . ($this->unknown === 1 ? 'it' : 'any of them'),
            };
        }

        return match (true) {
            $wrong !== '' => $wrong,
            $this->files === 0 => 'holds only specials of this series',
            default => $this->files === 1 ? 'shows its file as the right episode' : 'shows all ' . CountFormatter::format($this->files) . ' files as the right episode',
        };
    }
}
