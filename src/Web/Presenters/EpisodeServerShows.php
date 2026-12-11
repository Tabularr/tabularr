<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;

/**
 * What one media server shows of one series on Metadata Matches' Episode Matching area: how many of the
 * series' files it holds, and how many of them it shows as another episode or as none. The specials
 * are counted apart, because Tabularr counts no special in an episode order, so no order fixes one.
 */
final readonly class EpisodeServerShows
{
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
    ) {}

    /**
     * @param array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int, specials?: int} $row
     * @param bool $readsHints Whether the server reads the .plexmatch files Tabularr writes.
     * @param string $typeLabel The name of the server's type, such as Jellyfin.
     */
    public static function of(array $row, bool $readsHints, string $typeLabel): self
    {
        return new self($row['connectionId'], $row['name'], $row['service'], $row['files'], $row['another'], $row['unmatched'], $readsHints, $typeLabel, $row['specials'] ?? 0);
    }

    /**
     * What the server shows of the series by the read Set Episode Order in Media Servers kept, each
     * file once by its path: how many files it shows as another episode or as none, with a file it
     * shows in season 0 counted apart as a special, as a sync's count leaves the specials out.
     *
     * @param EpisodeOrderPlan $shownNow The server's episodes, each with what it shows of its file now.
     */
    public static function ofKeptRead(EpisodeOrderPlan $shownNow, string $name, string $typeLabel): self
    {
        $special = static fn(PlannedEpisode $episode): bool => $episode->now->season === 0;
        $counted = static fn(ShownAs $shown, bool $ofSpecials): int => $shownNow->files(static fn(PlannedEpisode $episode): bool => $episode->shownNow === $shown && $special($episode) === $ofSpecials);

        return new self(
            0,
            $name,
            '',
            $shownNow->files(static fn(PlannedEpisode $episode): bool => !$special($episode)),
            $counted(ShownAs::Another, false),
            $counted(ShownAs::Unmatched, false),
            typeLabel: $typeLabel,
            specials: $counted(ShownAs::Another, true),
        );
    }

    /** Whether every file the server shows as the wrong episode is a special. */
    public function wrongSpecialsAlone(): bool
    {
        return $this->wrong() === 0 && $this->specials > 0;
    }

    /**
     * What the server shows where every file it shows wrong is a special, after its name: how many,
     * that no order fixes them, because Tabularr counts no special in an episode order, and the
     * server's own control that matches the series again, which its type's descriptor names, such as
     * Fix Match in Plex and Identify in Jellyfin and Emby.
     */
    public function specialsSentence(): string
    {
        $type = $this->typeLabel !== '' ? $this->typeLabel : $this->name;
        $them = $this->specials === 1 ? 'it' : 'them';
        $control = ConnectionTypes::find($this->service)->rematchControl ?? 'Identify';

        return 'shows ' . CountFormatter::withNoun($this->specials, 'special', 'specials') . ' as the wrong episode. Tabularr counts no special in an episode order, so no order fixes ' . $them . ', and ' . $control . ' on the series in ' . $type . ' matches ' . $them . ' again';
    }

    /** The files the server shows as another episode or as none. */
    public function wrong(): int
    {
        return $this->another + $this->unmatched;
    }

    /** What the server shows, after its name. */
    public function sentence(): string
    {
        $another = CountFormatter::withNoun($this->another, 'file', 'files') . ' as the wrong episode';
        $unmatched = CountFormatter::withNoun($this->unmatched, 'file', 'files') . ' as no episode';

        return match (true) {
            $this->wrong() === 0 && $this->files === 0 => 'holds only specials of this series',
            $this->wrong() === 0 => $this->files === 1 ? 'shows its file as the right episode' : 'shows all ' . CountFormatter::format($this->files) . ' files as the right episode',
            $this->unmatched === 0 => 'shows ' . $another,
            $this->another === 0 => 'shows ' . $unmatched,
            default => 'shows ' . $another . ' and ' . $unmatched,
        };
    }
}
