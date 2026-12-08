<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * What one media server shows of one series on Metadata Matches' Episode Matching area: how many of the
 * series' files it holds, and how many of them it shows as another episode or as none.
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
        public string $connectionKey = '',
    ) {}

    /**
     * @param array{connectionId: int, key: string, name: string, service: string, files: int, another: int, unmatched: int} $row
     * @param bool $readsHints Whether the server reads the .plexmatch files Tabularr writes.
     * @param string $typeLabel The name of the server's type, such as Jellyfin.
     */
    public static function of(array $row, bool $readsHints, string $typeLabel): self
    {
        return new self($row['connectionId'], $row['name'], $row['service'], $row['files'], $row['another'], $row['unmatched'], $readsHints, $typeLabel, $row['key']);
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
            $this->wrong() === 0 => $this->files === 1 ? 'shows its file as the right episode' : 'shows all ' . CountFormatter::format($this->files) . ' files as the right episode',
            $this->unmatched === 0 => 'shows ' . $another,
            $this->another === 0 => 'shows ' . $unmatched,
            default => 'shows ' . $another . ' and ' . $unmatched,
        };
    }
}
