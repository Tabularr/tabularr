<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Library\EpisodeGuard\HeldEpisode;

/** What a change of a series' order does on a media server, in every library that holds it. */
final readonly class EpisodeOrderPlan
{
    /** Where a person chooses the episode of a file Tabularr is not sure of. */
    private const string CHOOSE_EPISODES = 'The ' . NameMark::OPEN . 'Choose Episodes' . NameMark::CLOSE . ' button on the series\' card under Episode Matching opens such files.';

    /** How many files of the series on disk no episode of the server holds, {@see $notHeldFiles}. */
    public int $notHeld;

    /**
     * @param non-empty-list<ServerShow> $shows The series in each library, the first one asked about.
     * @param string $orderId The order to set, '' for the library's.
     * @param array<array-key, list<PlannedEpisode>> $episodes By the server's id of the show.
     * @param string $listedBy On a server that numbers each episode by its file, the provider whose
     *                         order says which episode each number names, such as TVDB, '' elsewhere.
     * @param string $notFetched Why Tabularr could not fetch that order from the provider just now,
     *                           so it tells no file's place in it, '' when it could.
     * @param array<string, list<HeldEpisode>> $notHeldFiles The files of the series on disk, specials
     *                                                     left out, that no episode of the server holds,
     *                                                     with the episodes each holds, by local path.
     * @param string $notFetchedFrom The providers whose order did not come, such as TVDB, '' for the
     *                               one `$listedBy` names.
     * @param bool $readsFromKnown Whether Tabularr knows which provider the server reads the series
     *                             from, which is false where no episode of the server names one, so
     *                             the order was asked of each.
     */
    public function __construct(
        public int $titleId,
        public array $shows,
        public string $orderId,
        public array $episodes,
        public string $listedBy = '',
        public string $notFetched = '',
        public array $notHeldFiles = [],
        public string $notFetchedFrom = '',
        public bool $readsFromKnown = true,
    ) {
        $this->notHeld = count($notHeldFiles);
    }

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
     * Each file of every library once, by the worst of what the server shows for it now, which a
     * server's cell counts and the dialog it opens lists. An episode of two versions is two files, and
     * a file of two episodes, or one that two libraries hold, is one.
     *
     * @return array<string, PlannedEpisode> By {@see fileKey()}.
     */
    public function eachFile(): array
    {
        $files = [];
        foreach ($this->all() as $episode) {
            foreach ($episode->asFiles() as $file) {
                $key = self::fileKey($file);
                if (!isset($files[$key]) || $file->isShownWorseThan($files[$key])) {
                    $files[$key] = $file;
                }
            }
        }

        return $files;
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
     * On a server that numbers each episode by its file, how many files of every library are not known
     * afterward although the provider's order lists an episode at their number, because Tabularr
     * cannot match that episode to the one the file holds, each file once. A server that lists its own
     * order, as Plex does, is read again after the change, which says how it shows each file, so 0.
     */
    public function unmatchable(): int
    {
        if ($this->listedBy === '') {
            return 0;
        }

        return $this->files(static fn(PlannedEpisode $episode): bool => !$episode->unlisted && $episode->result === OrderResult::Unknown && $episode->uncheckedThen === null);
    }

    /**
     * How many files the order would show as the episode Tabularr knows they hold, but under no ID
     * a proved match names, for each reason of {@see HeldEpisode::whyNotKnown()}, each file once.
     *
     * @return array<string, int>
     */
    private function unchecked(): array
    {
        $counts = [];
        foreach ([HeldEpisode::TO_CHECK, HeldEpisode::BY_NUMBER, HeldEpisode::UNCOMPARED, ''] as $why) {
            $count = $this->files(static fn(PlannedEpisode $episode): bool => $episode->uncheckedThen === $why);
            if ($count > 0) {
                $counts[$why] = $count;
            }
        }

        return $counts;
    }

    /**
     * The sentences that say how many files Tabularr cannot tell about in the order and why, '' for
     * none, so they count every file the chip of not known files counts. The first names the files
     * the order lists no episode for, such as "Tabularr cannot tell where 30 files go in TVDB's DVD
     * order, because TVDB lists no episode for them in that order.". A Jellyfin or Emby server
     * numbers each file by its name and reads the episode at that number from the provider, so where
     * the provider's order lists none, the server may show no episode or one it reads elsewhere, and
     * Tabularr says neither. The second names the files whose episode at their number Tabularr cannot
     * match to the one the file holds, because neither its title nor an ID agrees or contradicts.
     * Where an order did not come, the first says from which provider, and where Tabularr does not
     * know which provider the server reads the series from, it says that too, so the provider it
     * names is always the one whose error follows.
     */
    public function unlistedText(): string
    {
        $count = $this->unlisted();
        $unmatchable = $this->unmatchable();
        $unchecked = $this->unchecked();
        if ($count === 0 && $unmatchable === 0 && $unchecked === []) {
            return '';
        }
        $provider = $this->listedBy !== '' ? $this->listedBy : 'the provider';
        // A server that names its orders itself, as Plex does with "The Movie Database (Aired)", is quoted by that name alone.
        $name = LogText::name($this->show()->orderName($this->orderId));
        $order = $this->listedBy !== '' ? $this->listedBy . '\'s ' . $name . ' order' : $name;
        $sentences = [];
        if ($count > 0) {
            $failedFrom = $this->notFetchedFrom !== '' ? $this->notFetchedFrom : $provider;
            $why = match (true) {
                $this->notFetched === ''  => $provider . ' lists no episode for ' . ($count === 1 ? 'it' : 'them') . ' in that order.',
                $this->readsFromKnown     => 'Tabularr could not fetch that order from ' . $failedFrom . '. ' . $this->notFetched,
                default                   => 'Tabularr does not know whether the server reads this series from TMDB or TVDB, and could not fetch the orders from ' . $failedFrom . '. ' . $this->notFetched,
            };
            $sentences[] = 'Tabularr cannot tell where ' . CountFormatter::withNoun($count, 'file goes', 'files go') . ' in ' . $order . ', because ' . $why;
        }
        if ($unmatchable > 0) {
            $sentences[] = 'Tabularr cannot tell whether ' . CountFormatter::withNoun($unmatchable, 'file shows', 'files show') . ' the right episode in ' . $order
                . ', because Tabularr cannot match the episode at ' . ($unmatchable === 1 ? 'its number' : 'their numbers') . ' in that order to the episode '
                . ($unmatchable === 1 ? 'the file holds.' : 'each file holds.');
        }
        if ($unchecked !== []) {
            $sentences[] = self::uncheckedText($unchecked, $order);
        }

        return implode(' ', $sentences);
    }

    /**
     * The sentence that says how many files Tabularr cannot check in `$order` and why. One reason
     * makes one sentence with "because", and several make one sentence that counts the files of each
     * after a colon, so the count and the order are said once rather than once for each reason.
     *
     * @param non-empty-array<string, int> $unchecked The files of each reason of {@see HeldEpisode::whyNotKnown()}.
     */
    private static function uncheckedText(array $unchecked, string $order): string
    {
        $lead = 'Tabularr cannot check whether ' . CountFormatter::withNoun(array_sum($unchecked), 'file shows', 'files show') . ' the right episode in ' . $order;
        if (count($unchecked) === 1) {
            $one = array_sum($unchecked) === 1;

            return $lead . ', because ' . match (array_key_first($unchecked)) {
                HeldEpisode::TO_CHECK   => 'Tabularr is not sure which episode ' . ($one ? 'it holds' : 'they hold') . '. ' . self::CHOOSE_EPISODES,
                HeldEpisode::BY_NUMBER  => 'Tabularr knows ' . ($one ? 'it only by the episode number in its file name.' : 'them only by the episode numbers in their file names.'),
                HeldEpisode::UNCOMPARED => 'no match of Tabularr names the episode ' . ($one ? 'ID the order gives it.' : 'IDs the order gives them.'),
                default                 => 'the order gives ' . ($one ? 'it' : 'them') . ' no episode ID.',
            };
        }
        $parts = [];
        foreach ($unchecked as $why => $files) {
            $one = $files === 1;
            $count = CountFormatter::withNoun($files, 'file', 'files');
            $parts[] = match ($why) {
                HeldEpisode::TO_CHECK   => 'Tabularr is not sure which episode ' . $count . ($one ? ' holds' : ' hold'),
                HeldEpisode::BY_NUMBER  => 'Tabularr knows ' . $count . ' only by the episode ' . ($one ? 'number in its file name' : 'numbers in their file names'),
                HeldEpisode::UNCOMPARED => $count . ($one ? ' is shown under an episode ID' : ' are shown under episode IDs') . ' that no match of Tabularr names',
                default                 => 'the order gives ' . $count . ' no episode ID',
            };
        }

        $last = array_pop($parts);

        // Each part is a clause of its own, so a comma comes before the "and" even between two.
        return $lead . ': ' . implode(', ', $parts) . ', and ' . $last . '.'
            . (isset($unchecked[HeldEpisode::TO_CHECK]) ? ' ' . self::CHOOSE_EPISODES : '');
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
