<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * What every library holds together, for All Libraries on Settings, Libraries.
 *
 * Each figure adds the cached statistics of the libraries that have some. A configured path
 * never sits inside another, so a file, a folder and its bytes count once. A title is a folder,
 * so a film in two libraries is two titles here and in Explore Library.
 */
final readonly class LibraryTotals
{
    /**
     * @param list<string> $unmeasured The names of the libraries with no statistics yet.
     */
    private function __construct(
        public int $libraries,
        public int $measured,
        public int $titles,
        public int $files,
        public int $folders,
        public int $bytes,
        public int $recentFiles,
        public int $missingMediaInfo,
        public array $unmeasured,
        private int $stale,
        private string $oldest,
        private string $newest,
    ) {}

    /**
     * @param list<array{name: string, stats: array{title_count: int, file_count: int, folder_count: int, total_size_bytes: int, recently_added_30d: int, missing_mediainfo_count: int, computed_at: string, stale: bool}|null}> $libraries
     */
    public static function of(array $libraries): self
    {
        $sums = ['title_count' => 0, 'file_count' => 0, 'folder_count' => 0, 'total_size_bytes' => 0, 'recently_added_30d' => 0, 'missing_mediainfo_count' => 0];
        $unmeasured = [];
        $stale = 0;
        $oldest = '';
        $newest = '';
        foreach ($libraries as $library) {
            $stats = $library['stats'];
            if ($stats === null) {
                $unmeasured[] = $library['name'];
                continue;
            }
            foreach (array_keys($sums) as $figure) {
                $sums[$figure] += $stats[$figure];
            }
            $stale += $stats['stale'] ? 1 : 0;
            $at = $stats['computed_at'];
            if ($oldest === '' || (int) strtotime($at) < (int) strtotime($oldest)) {
                $oldest = $at;
            }
            if ($newest === '' || (int) strtotime($at) > (int) strtotime($newest)) {
                $newest = $at;
            }
        }

        return new self(
            libraries: count($libraries),
            measured: count($libraries) - count($unmeasured),
            titles: $sums['title_count'],
            files: $sums['file_count'],
            folders: $sums['folder_count'],
            bytes: $sums['total_size_bytes'],
            recentFiles: $sums['recently_added_30d'],
            missingMediaInfo: $sums['missing_mediainfo_count'],
            unmeasured: $unmeasured,
            stale: $stale,
            oldest: $oldest,
            newest: $newest,
        );
    }

    /**
     * How old the figures are and which libraries they leave out, as the caption says it. The
     * time is the oldest, because the figures are no newer than that.
     *
     * @param callable(string): string $when How a stored time is written.
     */
    public function age(callable $when): string
    {
        if ($this->measured === 0) {
            return 'no statistics yet';
        }

        $time = $when($this->oldest);
        $sameAge = $time === $when($this->newest);
        $age = match (true) {
            $this->unmeasured === [] => ($sameAge ? '' : 'oldest ') . 'statistics ' . $time,
            default => 'statistics of ' . CountFormatter::format($this->measured) . ' of '
                . CountFormatter::withNoun($this->libraries, 'library', 'libraries') . ', ' . ($sameAge ? '' : 'oldest ') . $time,
        };

        return $age . match (true) {
            $this->stale === 0 => '',
            $this->stale === $this->measured => ' (stale)',
            default => ' (' . CountFormatter::format($this->stale) . ' stale)',
        };
    }

    /** Which libraries the figures leave out, or '' when they leave out none. */
    public function unmeasuredNote(): string
    {
        return $this->unmeasured === [] || $this->measured === 0
            ? ''
            : 'No statistics yet: ' . ListWords::joined($this->unmeasured);
    }
}
