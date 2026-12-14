<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;

/**
 * The Metadata Matches overview drawn from its figures: a card for each area, the Suggested step,
 * and the top bar's count and name.
 *
 * The Suggested rule: the overview suggests the first area, in the order Title Matching, Episode Matching, and
 * Media Server Matching, that has something waiting, because work on an earlier area often clears
 * work on a later one. Every area stays open whatever is suggested. The top bar counts what waits
 * in the Suggested area alone and says which area that is, and it counts nothing while nothing
 * waits anywhere.
 */
final readonly class MatchesOverviewModel
{
    /**
     * @param list<MatchesStep> $steps
     * @param bool $plexGuide Whether the overview ends with the line to the guide that moves Plex
     *                        libraries from TVDB's order to TMDB's, which only a person with a Plex
     *                        connection turned on needs.
     */
    private function __construct(public array $steps, public bool $plexGuide = false) {}

    public static function of(MatchesFigures $figures): self
    {
        return new self([self::titles($figures), self::episodes($figures), self::servers($figures)], $figures->plexConnected);
    }

    /** The Suggested step, or null while nothing waits. */
    public function suggested(): ?MatchesStep
    {
        foreach ($this->steps as $step) {
            if ($step->waiting() > 0) {
                return $step;
            }
        }

        return null;
    }

    /** One area's card. */
    public function step(MatchesArea $area): MatchesStep
    {
        foreach ($this->steps as $step) {
            if ($step->area === $area) {
                return $step;
            }
        }

        return $this->steps[0];
    }

    /** The top bar's count: what waits in the Suggested area. */
    public function topbarCount(): int
    {
        return $this->suggested()?->waiting() ?? 0;
    }

    /** The top bar's name and tooltip, such as "Metadata Matches, 28 titles wait under Title Matching". */
    public function topbarName(): string
    {
        $suggested = $this->suggested();

        return AppDestination::ReviewMatches->label() . ', ' . ($suggested === null ? 'nothing waits' : $suggested->waitingText());
    }

    private static function titles(MatchesFigures $figures): MatchesStep
    {
        // No Match counts its two halves apart, the titles with candidates and those not found on each
        // provider, and its Suggested sentence counts the whole page, which its button opens.
        $counts = [new MatchesCount($figures->toDecide, 'title has more than one candidate.', 'titles have more than one candidate.', MatchesTone::Wait)];
        foreach ($figures->notFound as $label => $count) {
            $counts[] = new MatchesCount($count, 'title was not found on ' . $label . '.', 'titles were not found on ' . $label . '.', MatchesTone::Wait);
        }
        $noMatch = $figures->noMatch();
        $ordered = [[$noMatch, ['Choose a match for the title that Tabularr could not match by itself.', 'Choose a match for the ' . CountFormatter::format($noMatch) . ' titles that Tabularr could not match by itself.'], [ReviewMatchesQuery::NOT_FOUND, '']]];
        $counts[] = new MatchesCount($figures->moved, 'title was found at a new folder.', 'titles were found at a new folder.', MatchesTone::Wait);
        $ordered[] = [$figures->moved, ['Decide the title that was found at a new folder.', 'Decide the ' . CountFormatter::format($figures->moved) . ' titles that were found at a new folder.'], [ReviewMatchesQuery::MOVED, '']];
        $quiet = [];
        $answers = [];
        foreach ($figures->missing as $missing) {
            if (!$figures->matchingOn) {
                // No search fills No Match while matching is off, so a title that lacks a match it needs waits on Missing.
                $counts[] = new MatchesCount($missing['needed'], 'title has no ' . $missing['label'] . ' match.', 'titles have no ' . $missing['label'] . ' match.', MatchesTone::Wait);
                $ordered[] = [$missing['needed'], ['Choose a match for the title that has no ' . $missing['label'] . ' match.', 'Choose a match for the ' . CountFormatter::format($missing['needed']) . ' titles that have no ' . $missing['label'] . ' match.'], [ReviewMatchesQuery::MISSING_PREFIX . $missing['service'], '']];
            }
            foreach ($missing['unneeded'] as $kind => $count) {
                $quiet[] = MediaKind::tryFrom($kind) === MediaKind::Movie
                    ? new MatchesCount($count, 'movie has no ' . $missing['label'] . ' match.', 'movies have no ' . $missing['label'] . ' match.')
                    : new MatchesCount($count, 'series has no ' . $missing['label'] . ' match.', 'series have no ' . $missing['label'] . ' match.');
            }
            $answers[] = new MatchesCount($missing['fetchFailed'], 'title waits for an answer from ' . $missing['label'] . '.', 'titles wait for an answer from ' . $missing['label'] . '.');
        }
        // The titles that need nothing come before those that wait on a provider, as the mockup orders them.
        $quiet = [...$quiet, ...$answers];
        $notes = $figures->matchingOn ? [] : [MatchesNote::MatchingOff];
        if (!$figures->tmdbOn) {
            $notes[] = MatchesNote::TmdbOff;
        }
        $done = max(0, $figures->titles - $figures->lacking);
        [$suggestion, $opens] = self::firstSuggestion($ordered);

        return new MatchesStep(
            MatchesArea::Titles,
            [...$counts, ...$quiet],
            $notes,
            $figures->titles > 0 ? [[$done, 'accent']] : [],
            $figures->titles,
            CountFormatter::format($done) . ' of ' . CountFormatter::withNoun($figures->titles, 'title', 'titles') . ($figures->titles === 1 ? ' has' : ' have') . ' every match ' . ($figures->titles === 1 ? 'it needs.' : 'they need.'),
            suggestion: $suggestion,
            opens: $opens,
        );
    }

    private static function episodes(MatchesFigures $figures): MatchesStep
    {
        // A server that is connected but not read yet has its own note on the third card, so this
        // card says it works without a media server only when none is connected.
        $notes = $figures->serversOn || $figures->serversConnected > 0 ? [] : [MatchesNote::EpisodesWithoutServer];
        if (!$figures->episodesOn) {
            return new MatchesStep(MatchesArea::Episodes, [], [MatchesNote::EpisodesNeedTmdb], progressText: 'Episode Matching shows which order of TMDB or TVDB has the files of your series at the same episode number once one of them is on.', noun: ['series', 'series']);
        }
        $switch = $figures->group(EpisodeOrderGroup::Switch);
        $needs = $figures->group(EpisodeOrderGroup::Needs);
        $unnumbered = $figures->group(EpisodeOrderGroup::NoEpisodeNumber);
        $right = $figures->group(EpisodeOrderGroup::Fits);
        [$suggestion, $opens] = self::firstSuggestion([
            [$switch, ['Set the order that has every file at the same episode number in Tabularr for the series that has one.', 'Set the order that has every file at the same episode number in Tabularr for the ' . CountFormatter::format($switch) . ' series that have one.'], [ReviewMatchesQuery::ORDERS, EpisodeOrderGroup::Switch->value]],
            [$needs, ['Choose an order for the series that has some files at another episode number in every order.', 'Choose an order for the ' . CountFormatter::format($needs) . ' series that have some files at another episode number in every order.'], [ReviewMatchesQuery::ORDERS, EpisodeOrderGroup::Needs->value]],
            [$unnumbered, ['Rename the files of the series that have no episode number in their names.', 'Rename the files of the ' . CountFormatter::format($unnumbered) . ' series that have no episode number in their names.'], [ReviewMatchesQuery::ORDERS, EpisodeOrderGroup::NoEpisodeNumber->value]],
        ]);
        $counted = 0;
        foreach (EpisodeOrderGroup::cases() as $group) {
            if ($group !== EpisodeOrderGroup::Hidden && $group->isStored()) {
                $counted += $figures->group($group);
            }
        }

        return new MatchesStep(
            MatchesArea::Episodes,
            [
                new MatchesCount($switch, 'series has an order with every file at the same episode number that Tabularr does not number it by yet.', 'series have an order with every file at the same episode number that Tabularr does not number them by yet.', MatchesTone::Wait),
                new MatchesCount($needs, 'series has some files at another episode number in every order of TMDB and TVDB.', 'series have some files at another episode number in every order of TMDB and TVDB.', MatchesTone::Wait),
                new MatchesCount($unnumbered, 'series has a file with no episode number in its name, which no episode is matched to.', 'series have a file with no episode number in its name, which no episode is matched to.', MatchesTone::Wait),
                new MatchesCount($figures->group(EpisodeOrderGroup::Fits), 'series has every file at the same episode number in the order Tabularr numbers it by.', 'series have every file at the same episode number in the order Tabularr numbers them by.'),
                new MatchesCount($figures->group(EpisodeOrderGroup::NotMatched), 'series waits for its match under Title Matching.', 'series wait for their match under Title Matching.'),
                new MatchesCount($figures->group(EpisodeOrderGroup::NotFetched), 'series waits for its episodes from TMDB or TVDB.', 'series wait for their episodes from TMDB or TVDB.'),
                new MatchesCount($figures->group(EpisodeOrderGroup::NotOnTmdb), 'series has no episodes yet on the provider it is matched on.', 'series have no episodes yet on the provider they are matched on.'),
            ],
            $notes,
            $counted > 0 ? [[$right, 'accent'], [$switch, 'accent-soft']] : [],
            $counted,
            CountFormatter::format($right) . ' of ' . CountFormatter::format($counted) . ' series ' . ($counted === 1 ? 'has' : 'have') . ' every file at the same episode number in Tabularr.',
            suggestion: $suggestion,
            noun: ['series', 'series'],
            opens: $opens,
        );
    }

    private static function servers(MatchesFigures $figures): MatchesStep
    {
        if ($figures->serversNeeded !== '') {
            return new MatchesStep(MatchesArea::Servers, [], progressText: 'Tabularr checks every episode a media server shows after each sync.', noun: ['series', 'series'], needs: $figures->serversNeeded);
        }
        if (!$figures->serversOn) {
            return new MatchesStep(MatchesArea::Servers, [], [MatchesNote::ServerNotRead], progressText: 'Tabularr checks every episode a media server shows after each sync.', noun: ['series', 'series']);
        }
        $switch = $figures->serverGroup(EpisodeOrderGroup::Switch);
        $needs = $figures->serverGroup(EpisodeOrderGroup::Needs);
        $counts = [
            new MatchesCount($switch, 'series is shown by a media server in an order that does not match every file, while the server offers one that does.', 'series are shown by a media server in an order that does not match every file, while the server offers one that does.', MatchesTone::Wait),
            new MatchesCount($needs, 'series has files a media server shows as the wrong episode, and no other order the server offers matches every file.', 'series have files a media server shows as the wrong episode, and no other order the server offers matches every file.', MatchesTone::Wait),
        ];
        // Tabularr checks which episodes a server shows wrong, and knows a file is shown right only where
        // the server shows the ID a proved match names, which only a series' card counts, so the step
        // claims no episode right and fills no bar for them.
        $shown = array_sum(array_column($figures->servers, 'shown'));
        [$suggestion, $opens] = self::firstSuggestion([
            [$switch, ['Set the order that matches every file on the media server that shows the series in another order.', 'Set the order that matches every file on the media servers that show the ' . CountFormatter::format($switch) . ' series in another order.'], [ReviewMatchesQuery::WRONG, EpisodeOrderGroup::Switch->value]],
            [$needs, ['Look at the series whose files a media server shows as the wrong episode.', 'Look at the ' . CountFormatter::format($needs) . ' series whose files a media server shows as the wrong episode.'], [ReviewMatchesQuery::WRONG, EpisodeOrderGroup::Needs->value]],
        ]);

        return new MatchesStep(
            MatchesArea::Servers,
            $counts,
            [],
            [],
            $shown,
            'Your media servers show ' . CountFormatter::format(min($figures->wrongFiles, $shown)) . ' of their ' . CountFormatter::withNoun($shown, 'episode', 'episodes') . ' as the wrong episode or as no episode.',
            self::serversSentence($figures->servers),
            $suggestion,
            ['series', 'series'],
            $opens,
        );
    }

    /**
     * The sentence that splits the wrong files by media server, such as "Plex Main shows 2,872 files
     * wrong, Jellyfin shows 4,703, and Emby shows 656.", or '' when no server shows one.
     *
     * @param list<array{name: string, shown: int, wrong: int}> $servers
     */
    private static function serversSentence(array $servers): string
    {
        $parts = [];
        foreach ($servers as $server) {
            if ($server['wrong'] > 0) {
                $parts[] = $parts === []
                    ? $server['name'] . ' shows ' . CountFormatter::withNoun($server['wrong'], 'file', 'files') . ' wrong'
                    : $server['name'] . ' shows ' . CountFormatter::format($server['wrong']);
            }
        }
        if ($parts === []) {
            return '';
        }
        $last = array_pop($parts);

        return ($parts === [] ? $last : implode(', ', $parts) . (count($parts) > 1 ? ',' : '') . ' and ' . $last) . '.';
    }

    /**
     * The sentence of the first count that holds something, in the form for one or for more, with
     * the view and group that list what it counts, or no sentence and no view while nothing waits.
     *
     * @param list<array{0: int, 1: array{0: string, 1: string}, 2: array{0: string, 1: string}}> $ordered
     * @return array{0: string, 1: array{0: string, 1: string}|array{}}
     */
    private static function firstSuggestion(array $ordered): array
    {
        foreach ($ordered as [$count, [$one, $many], $opens]) {
            if ($count > 0) {
                return [CountFormatter::noun($count, $one, $many), $opens];
            }
        }

        return ['', []];
    }
}
