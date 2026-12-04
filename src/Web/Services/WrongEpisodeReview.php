<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Core\Database\Changes\UntilChangedMemo;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeRow;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\MediaServer\MediaServerService;

/**
 * The Media Server Episode Matching area of Metadata Matches and the notice on a series' Order tab. Both show
 * the kinds a person has on.
 */
class WrongEpisodeReview
{
    public function __construct(
        private readonly ShownEpisodeRepository $shown,
        private readonly MediaRowEnricher $links,
        private readonly Config $config,
        private readonly UntilChangedMemo $kept,
    ) {}

    /** @return list<ShownEpisodeKind> */
    public function kinds(): array
    {
        return ShownEpisodeKind::enabled($this->config);
    }

    /**
     * What each media server shows of each of these series, counting the kinds that are on, for
     * the line under each series on Metadata Matches' Episode Matching area.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int}>>> By series.
     */
    public function seriesOnServers(array $titleIds): Result
    {
        return $this->shown->seriesOnServers($titleIds, $this->kinds());
    }

    /**
     * How many files stand under each kind that is on, of the library or of one series. A search
     * counts only the files of the series whose name, year, or folder holds its text, and a set of
     * series keeps or leaves out the files of those series.
     *
     * @return Result<array<string, int>> Keyed by kind.
     */
    public function counts(?int $titleId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null): Result
    {
        $read = $titleId === null && $search === null ? $this->keptCounts($series) : $this->shown->counts($titleId, $search, $series);
        if ($read->isFailure()) {
            return $read;
        }
        $counts = [];
        foreach ($this->kinds() as $kind) {
            $counts[$kind->value] = $read->getValue()[$kind->value] ?? 0;
        }

        return Result::successWithArray($counts, 'Wrong episodes counted.', LogLevel::Debug);
    }

    /**
     * The files under each kind of every series, of a set of series, or of every series but a
     * set, kept until the database changes, because the Matches list counts each view of Episodes
     * on Servers on every page of Metadata Matches and one count takes about 70 ms on a large
     * library. It reads only tables of the main database, which is what the memo watches.
     *
     * The memo keeps one count for each of the three shapes, so its entries stay three however
     * the set of series changes. Each kept count carries the series it was counted for, and a call
     * with another set is counted afresh and replaces nothing.
     *
     * @return Result<array<string, int>> Keyed by kind.
     */
    private function keptCounts(?ShownEpisodeSeries $series): Result
    {
        $shape = match (true) {
            $series === null => 'all',
            $series->except => 'except',
            default => 'only',
        };
        $set = $series === null ? '' : implode(',', $series->titleIds);
        $kept = $this->kept->remember('wrong-episode-counts:' . $shape, function () use ($series, $set): Result {
            $read = $this->shown->counts(null, null, $series);

            return $read->isFailure() ? $read : Result::successWithArray(['set' => $set, 'counts' => $read->getValue()], 'Wrong episodes counted.', LogLevel::Debug);
        });
        if ($kept->isFailure()) {
            return $kept;
        }
        $value = $kept->getValue();
        if (($value['set'] ?? null) !== $set || !is_array($value['counts'] ?? null)) {
            return $this->shown->counts(null, null, $series);
        }

        return Result::successWithArray($value['counts'], 'Wrong episodes counted.', LogLevel::Debug);
    }

    /**
     * One page of the files, of the library or of one series. A negative limit reads them all. A
     * search keeps the files of the series whose name, year, or folder holds its text, and a set
     * of series keeps or leaves out the files of those series.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @return Result<list<array{row: ShownEpisodeRow, link: string}>>
     */
    public function page(array $kinds, int $limit, int $offset, ?int $titleId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null): Result
    {
        $read = $this->shown->page($kinds, $limit, $offset, $titleId, search: $search, series: $series);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(fn(ShownEpisodeRow $row): array => ['row' => $row, 'link' => $this->link($row)], $read->getValue()), 'Wrong episodes read.', LogLevel::Debug);
    }

    /**
     * How many files of these kinds each series of a page has in its view, for the series' heading
     * on Media Server Episodes, hidden ones left out, or only the hidden ones for Hidden.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @param list<array{row: ShownEpisodeRow, link: string}> $page
     * @return Result<array<int, int>> Keyed by series.
     */
    public function seriesFiles(array $kinds, array $page, bool $hidden = false): Result
    {
        return $this->shown->filesOfSeries($kinds, array_map(static fn(array $item): int => $item['row']->titleId, $page), $hidden);
    }

    /**
     * How many files of the kinds that are on a person hid, which Hidden lists beside the hidden
     * titles. Without a search the count is kept until the database changes, because the Matches
     * list counts Hidden on every page of Metadata Matches.
     *
     * @return Result<int>
     */
    public function hiddenCount(?TitleSearch $search = null): Result
    {
        $on = array_map(static fn(ShownEpisodeKind $kind): string => $kind->value, $this->kinds());

        return $search === null
            ? $this->kept->remember('wrong-episode-hidden:' . implode(',', $on), fn(): Result => $this->countHidden($on, null))
            : $this->countHidden($on, $search);
    }

    /**
     * @param list<string> $on The kinds that are on.
     * @return Result<int>
     */
    private function countHidden(array $on, ?TitleSearch $search): Result
    {
        $read = $this->shown->counts(null, $search, null, hidden: true);

        return $read->isFailure()
            ? $read
            : Result::successWithInt(array_sum(array_intersect_key($read->getValue(), array_flip($on))), 'Hidden files counted.', LogLevel::Debug);
    }

    /**
     * One page of the files of the kinds that are on that a person hid, the latest hidden first,
     * for Hidden. A search keeps the files of the series whose name, year, or folder holds its text.
     *
     * @return Result<list<array{row: ShownEpisodeRow, link: string}>>
     */
    public function hiddenPage(int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $read = $this->shown->page($this->kinds(), $limit, $offset, search: $search, hidden: true);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(fn(ShownEpisodeRow $row): array => ['row' => $row, 'link' => $this->link($row)], $read->getValue()), 'Hidden files read.', LogLevel::Debug);
    }

    /**
     * Lists one hidden file under Wrong Episodes or Waiting for Episode Matching again.
     *
     * @return Result<string> The notice the page shows.
     */
    public function unhide(int $rowId): Result
    {
        $done = $this->shown->unhide($rowId);

        return $done->isFailure() ? $done : Result::successWithString(
            $done->getValue() > 0 ? 'Unhidden. The file is listed under Media Server Episodes again.' : 'The file was not hidden.',
            'Wrong episode unhidden.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each media server that is judged now and holds a series, with the episodes of series it
     * shows and the files of the kinds that are on that it shows wrong.
     *
     * The overview and the Matches list read it on every page of Metadata Matches, and the episodes
     * each server shows take about 165 ms to add up on a large library, so the answer is kept
     * until the database changes. It reads only tables of the main database, which is what the
     * memo watches, and the kinds that are on are part of its key.
     *
     * @return Result<list<array{connectionId: int, name: string, shown: int, wrong: int}>>
     */
    public function servers(): Result
    {
        $kinds = $this->kinds();

        return $this->kept->remember(
            'wrong-episode-servers:' . implode(',', array_map(static fn(ShownEpisodeKind $kind): string => $kind->value, $kinds)),
            fn(): Result => $this->shown->servers($kinds),
        );
    }

    /**
     * The name of the one series the view is narrowed to.
     *
     * @return Result<string>
     */
    public function seriesName(int $titleId): Result
    {
        return $this->shown->seriesName($titleId);
    }

    /**
     * What the Order tab's notice says of a series, or '' when no server shows it wrong.
     *
     * @return Result<string>
     */
    public function noticeFor(int $titleId): Result
    {
        $read = $this->shown->page($this->kinds(), -1, 0, $titleId);
        if ($read->isFailure()) {
            return $read;
        }
        $lines = [];
        $byServer = [];
        foreach ($read->getValue() as $row) {
            $byServer[$row->connectionName][$row->kind->value] = ($byServer[$row->connectionName][$row->kind->value] ?? 0) + 1;
        }
        foreach ($byServer as $server => $counts) {
            $lines[] = self::sentence($server, $counts[ShownEpisodeKind::Another->value] ?? 0, $counts[ShownEpisodeKind::Unmatched->value] ?? 0);
        }

        return Result::successWithString(implode(' ', $lines), 'Notice read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hides one file while the server shows it wrong in the same way, or every file of a series,
     * of every kind that is on, or of `$only` when it names one, as a view of one kind lists them.
     *
     * @return Result<string> The notice the page shows.
     */
    public function hide(?int $rowId, ?int $titleId, ?ShownEpisodeKind $only = null): Result
    {
        $kinds = $only === null ? $this->kinds() : array_values(array_filter($this->kinds(), static fn(ShownEpisodeKind $kind): bool => $kind === $only));
        $hidden = $this->shown->hide($kinds, $rowId, $titleId);

        return $hidden->isFailure() ? $hidden : Result::successWithString(
            'Hidden while the media server shows it wrong in the same way.',
            'Wrong episode hidden.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** What one media server shows wrong, as one sentence. */
    public static function sentence(string $server, int $another, int $unmatched): string
    {
        $parts = [];
        if ($another > 0) {
            $parts[] = 'the wrong episode for ' . CountFormatter::withNoun($another, 'file', 'files');
        }
        if ($unmatched > 0) {
            $parts[] = 'no episode for ' . CountFormatter::withNoun($unmatched, 'file', 'files');
        }

        return $parts === [] ? '' : $server . ' shows ' . implode(' and ', $parts) . '.';
    }

    private function link(ShownEpisodeRow $row): string
    {
        $service = MediaServerService::tryFrom($row->service);
        $link = $service === null ? ['available' => false, 'in_use' => false, 'url' => ''] : $this->links->buildMediaServerLink($service, $row->connectionId, $row->remoteId);

        // A server that is turned off gives the review no link.
        return $link['available'] && $link['in_use'] ? $link['url'] : '';
    }
}
