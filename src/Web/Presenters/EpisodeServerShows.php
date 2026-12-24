<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;

/**
 * What one media server shows of one series on Metadata Matches' Episode Matching area: how many of the
 * series' files it holds, how many of them it shows as another episode, how many of them it lists and
 * has matched to no episode, how many of them Tabularr cannot tell the episode of, and how many files
 * on disk it holds no episode of. The
 * specials are counted apart, because Tabularr counts no special in an episode order, so no order
 * puts one right. A card's season table cell and the server's panel under it both read this one count,
 * so the two never disagree.
 */
final readonly class EpisodeServerShows
{
    /**
     * @param int $unmatched The files it lists and has matched to no episode, which the cell calls not matched.
     * @param int $unknown The files it holds whose episode Tabularr cannot tell, which Set Episode
     *                     Order in Media Servers says Not known of.
     * @param int $notHeld The files on disk, specials left out, that the server holds no episode of, which the cell calls missing.
     * @param string $applyingAt When Tabularr reads the series again while the server does not show
     *                           the order Set Episode Order set yet, such as "at 10:42 AM", '' when it does.
     *                           Its counts then say nothing, so none is shown, see {@see applying()}.
     * @param string $renamedAt When Tabularr reads the series again after files of it were renamed, such
     *                          as "at 10:42 AM", '' once the server lists them, see {@see renamed()}.
     * @param string|null $unreadAt When Tabularr tries again to read a server that gave no answer after files
     *                              of the series were renamed, such as "at 10:42 AM", '' once Tabularr stopped
     *                              asking, and null once the server answers, see {@see unread()}.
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
        public string $renamedAt = '',
        public ?string $unreadAt = null,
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
     * read counts files as wrong, not matched, missing, or not known that are only on their way, and the card's
     * cell, the server's line in the card's warning, and the dialog of the files the server shows
     * wrong say so and show no count until a later read finds the server done.
     */
    public function applying(): bool
    {
        return $this->applyingAt !== '';
    }

    /** The same count while Tabularr has not found the renamed files of the series on the server yet, with when it reads the series again. */
    public function withRenamed(string $at): self
    {
        return clone($this, ['renamedAt' => $at]);
    }

    /**
     * Whether files of the series were renamed and the server has not listed them under their new
     * names yet, while Tabularr is about to read it again. Its counts are of the last read, which
     * knew the old names, so the card's cell and the server's line in the card's warning show none.
     */
    public function renamed(): bool
    {
        return $this->renamedAt !== '';
    }

    /** The same count while the server has given no answer since files of the series were renamed, with when Tabularr tries again, '' for never by itself. */
    public function withUnread(string $at): self
    {
        return clone($this, ['unreadAt' => $at]);
    }

    /**
     * Whether files of the series were renamed and the server gave no answer when Tabularr read it for
     * them, as one that is turned off. Its counts are of the read before the rename, so the card's cell
     * says Not read yet, until the first read the server answers, also after Tabularr stopped asking. While a read of another renamed file
     * is about to run, or the server applies a new order, the cell says Updating instead.
     */
    public function unread(): bool
    {
        return $this->unreadAt !== null && !$this->applying() && !$this->renamed();
    }

    /** Whether the server's counts say nothing until Tabularr reads it again, {@see applying()}, {@see renamed()}, or {@see unread()}. */
    public function countsNothing(): bool
    {
        return $this->applying() || $this->renamed() || $this->unread();
    }

    /**
     * Why the server's cell says Updating or Not read yet in place of a count and when Tabularr reads
     * the series again, with the server's name, which the cell's tooltip and the server's line on the
     * card say. No time is given once Tabularr stopped asking the server.
     */
    public function noCountSentence(): string
    {
        return match (true) {
            $this->applying() => $this->name . ' ' . $this->applyingSentence(),
            $this->renamed()  => 'Files of this series were renamed, and Tabularr has not found them in ' . $this->name . ' yet. Tabularr reads this series again ' . $this->renamedAt,
            default           => 'Files of this series were renamed, and Tabularr could not read ' . $this->name . ' after that' . ($this->unreadAt === '' ? '' : '. Tabularr tries again ' . $this->unreadAt),
        };
    }

    /**
     * What the dialog of the files the server shows wrong says in place of a scan of the library while
     * {@see renamed()}, '' otherwise: that Tabularr reads the series again and when. The dialog's own
     * read is the one that found the files missing, and Tabularr asked for the scan, or
     * the server watches the folder itself.
     */
    public function renamedReadSentence(): string
    {
        return $this->renamed() ? 'Files of this series were renamed, and Tabularr reads this series again ' . $this->renamedAt . '.' : '';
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
        return $at + 60 < $now ? NameMark::fromStars('when *Finish Media Server Reads* runs') : 'at ' . new \DateTimeImmutable('@' . $at)->setTimezone($zone)->format('g:i A');
    }

    /**
     * What a sync stored of the server's episodes of the series, as {@see ShownEpisodeRepository::seriesOnServers()}
     * counts its files. A file the server shows with no episode ID, where it holds none for any file of the
     * series, is one Tabularr cannot tell the episode of.
     *
     * @param array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int, specials?: int, unknown?: int, notHeld?: int} $row
     * @param bool $readsHints Whether the server reads the .plexmatch files Tabularr writes.
     * @param string $typeLabel The name of the server's type, such as Jellyfin.
     * @param string $applyingAt See the constructor.
     * @param string $renamedAt See the constructor.
     * @param string|null $unreadAt See the constructor.
     */
    public static function of(array $row, bool $readsHints, string $typeLabel, string $applyingAt = '', string $renamedAt = '', ?string $unreadAt = null): self
    {
        return new self($row['connectionId'], $row['name'], $row['service'], $row['files'], $row['another'], $row['unmatched'], $readsHints, $typeLabel, $row['specials'] ?? 0, $row['unknown'] ?? 0, $row['notHeld'] ?? 0, $applyingAt, $renamedAt, $unreadAt);
    }

    /**
     * What the server shows of the series by the read Set Episode Order in Media Servers kept, each
     * file once by its path and by the worst of what the server shows for it, {@see EpisodeOrderPlan::eachFile()}:
     * how many files it shows as another episode or as none, with a file it
     * shows in season 0 counted apart as a special, as a sync's count leaves the specials out, and
     * each file on disk the read lists no episode of counted as missing. An episode the read lists
     * at a path that is no longer on disk counts as no file, because the file it held is on disk
     * under another path, which counts as missing, so no file is counted twice.
     *
     * @param EpisodeOrderPlan $shownNow The server's episodes, each with what it shows of its file now.
     */
    public static function ofKeptRead(EpisodeOrderPlan $shownNow, string $name, string $typeLabel, int $connectionId = 0, string $service = '', bool $readsHints = false): self
    {
        $files = array_filter($shownNow->eachFile(), static fn(PlannedEpisode $file): bool => $file->onDisk);
        $counted = static fn(?ShownAs $shown, bool $ofSpecials): int => count(array_filter($files, static fn(PlannedEpisode $file): bool => ($shown === null || $file->shownNow === $shown) && $file->isSpecial() === $ofSpecials));

        return new self(
            $connectionId,
            $name,
            $service,
            $counted(null, false),
            $counted(ShownAs::Another, false),
            $counted(ShownAs::Unmatched, false),
            $readsHints,
            $typeLabel,
            $counted(ShownAs::Another, true),
            $counted(ShownAs::Unknown, false),
            $shownNow->notHeld,
        );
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

    /** The files the server holds and shows as the right episode. */
    public function right(): int
    {
        return max(0, $this->files - $this->wrong() - $this->unknown);
    }

    /** Whether the server shows every file on disk as the right episode, specials left out. */
    public function allCorrect(): bool
    {
        return $this->wrong() === 0 && $this->notHeld === 0 && $this->unknown === 0;
    }

    /**
     * What a card's cell and the chip of the server's panel say of the files it does not show
     * right, each value apart, with a non-breaking space so a number never wraps apart from its
     * word: "N wrong", "N not matched", "N missing", and "N not known". A file the server lists is
     * not matched where the server has matched it to no episode, and a file is missing only where
     * the server holds no episode of it. Empty where it shows every file right.
     *
     * @return list<string>
     */
    public function problemValues(): array
    {
        $nbsp = "\u{a0}";

        return array_values(array_filter([
            $this->another > 0 ? CountFormatter::format($this->another) . $nbsp . 'wrong' : '',
            $this->unmatched > 0 ? CountFormatter::format($this->unmatched) . $nbsp . 'not' . $nbsp . 'matched' : '',
            $this->notHeld > 0 ? CountFormatter::format($this->notHeld) . $nbsp . 'missing' : '',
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
