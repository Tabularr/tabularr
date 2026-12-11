<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;

/** What a change of a series' order does on a media server, in every library that holds it. */
final readonly class EpisodeOrderPlan
{
    /**
     * @param non-empty-list<ServerShow> $shows The series in each library, the first one asked about.
     * @param string $orderId The order to set, '' for the library's.
     * @param array<array-key, list<PlannedEpisode>> $episodes By the server's id of the show.
     * @param string $listedBy On a server that numbers each episode by its file, the provider whose
     *                         order says which episode each number names, such as TVDB, '' elsewhere.
     * @param string $notFetched Why Tabularr could not fetch that order from the provider just now,
     *                           so it tells no file's place in it, '' when it could.
     */
    public function __construct(
        public int $titleId,
        public array $shows,
        public string $orderId,
        public array $episodes,
        public string $listedBy = '',
        public string $notFetched = '',
    ) {}

    public function show(): ServerShow
    {
        return $this->shows[0];
    }

    /** Whether the series follows the order already. */
    public function isSame(): bool
    {
        return $this->orderId === $this->show()->orderId;
    }

    /**
     * The episodes of one library, the first one by default.
     *
     * @return list<PlannedEpisode>
     */
    public function of(?ServerShow $show = null): array
    {
        return $this->episodes[($show ?? $this->show())->remoteId] ?? [];
    }

    /** @return list<PlannedEpisode> every library's */
    public function all(): array
    {
        return array_merge(...array_values($this->episodes));
    }

    /**
     * How many files have each result, by the result's value, each file once. Two libraries over one
     * folder, such as Series KIDS and TV Shows over the same series, list the same files, and when
     * every library holds the same files with the same results the counts are keyed '' and count
     * each file once. Otherwise each library is counted apart, keyed by its name, so a count says
     * which library it covers.
     *
     * @return array<string, array<string, int>>
     */
    public function countsByLibrary(): array
    {
        $byShow = array_map(fn(ServerShow $show): array => [$show->libraryName, $this->episodes[$show->remoteId] ?? []], $this->shows);
        $first = self::resultsOf($byShow[0][1]);
        $same = array_all($byShow, static fn(array $show): bool => self::resultsOf($show[1]) === $first);
        $counts = [];
        foreach ($same ? [['', $byShow[0][1]]] : $byShow as [$library, $episodes]) {
            if ($episodes !== []) {
                $counts[$library] = self::byResult($episodes);
            }
        }

        return $counts;
    }

    /**
     * How many files of every library there are, or pass the test, each file once.
     *
     * @param (callable(PlannedEpisode): bool)|null $test
     */
    public function files(?callable $test = null): int
    {
        $files = [];
        foreach ($this->all() as $episode) {
            if ($test === null || $test($episode)) {
                $files[self::fileKey($episode)] = true;
            }
        }

        return count($files);
    }

    /**
     * The key a file is counted once by: its path, which two libraries over one folder share, else
     * the server's item, for an episode the server names no file of.
     */
    public static function fileKey(PlannedEpisode $episode): string
    {
        $paths = $episode->now->paths;

        return $paths === [] ? 'item:' . $episode->now->remoteId : 'path:' . min($paths);
    }

    /**
     * Whether an episode that a file shows now is shown afterward by a file of another season, in
     * any library. Plex changes a show season by season, so only such a change can put one file's
     * watch marks on another, and an order that keeps every episode in its season leaves them alone.
     */
    public function movesSeason(): bool
    {
        foreach ($this->episodes as $episodes) {
            $seasonOf = [];
            foreach ($episodes as $episode) {
                if ($episode->now->matched()) {
                    $seasonOf[$episode->now->guid] = $episode->now->season;
                }
            }
            foreach ($episodes as $episode) {
                $season = $episode->then !== null && $episode->then->matched() ? $seasonOf[$episode->then->guid] ?? null : null;
                if ($season !== null && $season !== $episode->now->season) {
                    return true;
                }
            }
        }

        return false;
    }

    /** How many files of every library Tabularr cannot tell the place of in the order, each file once, see {@see PlannedEpisode::$unlisted}. */
    public function unlisted(): int
    {
        return $this->files(static fn(PlannedEpisode $episode): bool => $episode->unlisted);
    }

    /**
     * The sentence that says how many files Tabularr cannot tell the place of in the order and why,
     * such as "Tabularr cannot tell where 30 files go in TVDB's DVD order, because TVDB lists no
     * episode for them in that order.", '' for none. A Jellyfin or Emby server numbers each file by
     * its name and reads the episode at that number from the provider, so where the provider's order
     * lists none, the server may show no episode or one it reads elsewhere, and Tabularr says neither.
     */
    public function unlistedText(): string
    {
        $count = $this->unlisted();
        if ($count === 0) {
            return '';
        }
        $provider = $this->listedBy !== '' ? $this->listedBy : 'the provider';
        $order = ($this->listedBy !== '' ? $this->listedBy . '\'s ' : 'the ') . LogText::name($this->show()->orderName($this->orderId)) . ' order';
        $why = $this->notFetched !== ''
            ? 'Tabularr could not fetch that order from ' . $provider . '. ' . $this->notFetched
            : $provider . ' lists no episode for ' . ($count === 1 ? 'it' : 'them') . ' in that order.';

        return 'Tabularr cannot tell where ' . CountFormatter::withNoun($count, 'file goes', 'files go') . ' in ' . $order . ', because ' . $why;
    }

    /** How many files are shown wrong, or as no episode, afterward, in any library, each file once. */
    public function notRight(): int
    {
        return $this->files(static fn(PlannedEpisode $episode): bool => $episode->result->notRight());
    }

    /**
     * Each file of one library with its result, sorted, so two libraries that hold the same files
     * with the same results give the same list.
     *
     * @param list<PlannedEpisode> $episodes
     * @return list<string>
     */
    private static function resultsOf(array $episodes): array
    {
        $keys = array_map(static fn(PlannedEpisode $episode): string => self::fileKey($episode) . "\n" . $episode->result->value, $episodes);
        sort($keys);

        return $keys;
    }

    /**
     * How many of the episodes have each result, by the result's value, in the order of the results.
     *
     * @param list<PlannedEpisode> $episodes
     * @return array<string, int>
     */
    private static function byResult(array $episodes): array
    {
        $counts = [];
        foreach (OrderResult::cases() as $result) {
            $count = count(array_filter($episodes, static fn(PlannedEpisode $episode): bool => $episode->result === $result));
            if ($count > 0) {
                $counts[$result->value] = $count;
            }
        }

        return $counts;
    }
}
