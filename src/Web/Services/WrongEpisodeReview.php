<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Core\Database\Changes\SharedCounts;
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
 * The files a media server shows wrong, for Media Server Matching of Metadata Matches, Hidden's list
 * of the files a person hid, and the notice on a series' Order tab. Each shows the kinds a person
 * has on.
 */
class WrongEpisodeReview
{
    public function __construct(
        private readonly ShownEpisodeRepository $shown,
        private readonly MediaRowEnricher $links,
        private readonly Config $config,
        private readonly SharedCounts $kept,
    ) {}

    /** @return list<ShownEpisodeKind> */
    public function kinds(): array
    {
        return ShownEpisodeKind::enabled($this->config);
    }

    /**
     * What each media server shows of each of these series, for the season table's cells of an
     * Episode Matching card and the panels under it. Every kind counts, whatever Settings turns on,
     * and so does a file a person hid, because those choose what the lists and the notifications
     * name, while a cell says what the server shows.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int, specials: int, unknown: int}>>> By series.
     */
    public function seriesOnServers(array $titleIds): Result
    {
        return $this->shown->seriesOnServers($titleIds);
    }

    /**
     * How many files stand under each kind that is on, of the library or of one series. A search
     * counts only the files of the series the search finds by name, year, folder, or ID, and a set of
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
     * set, stored until a table it read changes, because the Matches list counts each view of Episodes
     * on Servers on every page of Metadata Matches and one count takes about 70 ms on a large
     * library. Each count is stored once for every worker in {@see SharedCounts}.
     *
     * The store keeps one count for each of the three shapes, so its rows stay three however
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
     * search keeps the files of the series the search finds by name, year, folder, or ID, and a set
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
     * on Media Server Matching, hidden ones left out, or only the hidden ones for Hidden.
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
     * titles. Without a search the count is stored until a table it read changes, because the Matches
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
     * for Hidden. A search keeps the files of the series the search finds by name, year, folder, or ID.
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
     * Lists one hidden file under Media Server: No Match again.
     *
     * @return Result<string> The notice the page shows.
     */
    public function unhide(int $rowId): Result
    {
        $done = $this->shown->unhide($rowId);

        return $done->isFailure() ? $done : Result::successWithString(
            $done->getValue() > 0 ? 'Unhidden. The file is listed under Media Server Matching again.' : 'The file was not hidden.',
            'Wrong episode unhidden.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each media server that is judged now and holds a series, with the episodes of series it
     * shows and the files it shows wrong, of every kind and hidden ones too, whatever Settings turns
     * on, because the overview's sentence says what the servers show, as a card's cell does, and
     * Settings and Hide choose only what the lists and the notifications name.
     *
     * The overview reads it on every page of Metadata Matches, and the episodes each server shows
     * take about 165 ms to add up on a large library, so the answer is kept until a table it read
     * changes, stored once for every worker in {@see SharedCounts}.
     *
     * @return Result<list<array{connectionId: int, name: string, shown: int, wrong: int}>>
     */
    public function servers(): Result
    {
        return $this->kept->remember('wrong-episode-servers:all', fn(): Result => $this->shown->servers(ShownEpisodeKind::cases()));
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
     * @param list<int> $except The connections to say nothing of, whose newest read is older than a change.
     * @return Result<string>
     */
    public function noticeFor(int $titleId, array $except = []): Result
    {
        $read = $this->shown->page($this->kinds(), -1, 0, $titleId);
        if ($read->isFailure()) {
            return $read;
        }
        $lines = [];
        $byServer = [];
        foreach ($read->getValue() as $row) {
            if (in_array($row->connectionId, $except, true)) {
                continue;
            }
            $byServer[$row->connectionName][$row->kind->value] = ($byServer[$row->connectionName][$row->kind->value] ?? 0) + 1;
        }
        foreach ($byServer as $server => $counts) {
            $lines[] = self::sentence($server, $counts[ShownEpisodeKind::Another->value] ?? 0, $counts[ShownEpisodeKind::Unmatched->value] ?? 0);
        }

        return Result::successWithString(implode(' ', $lines), 'Notice read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hides every file of a series a media server shows wrong, of every kind that is on, while the
     * server shows it wrong in the same way, which Hide on the series' card under Media Server: No
     * Match does. Hidden lists the files then, each with Unhide.
     *
     * @return Result<string> The notice the page shows.
     */
    public function hide(int $titleId): Result
    {
        $hidden = $this->shown->hide($this->kinds(), null, $titleId);

        return $hidden->isFailure() ? $hidden : Result::successWithString(
            'Hidden while the media server shows it wrong in the same way.',
            'Wrong episodes hidden.',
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
