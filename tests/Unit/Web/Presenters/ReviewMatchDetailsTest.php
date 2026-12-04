<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\Web\Presenters\ReviewMatchDetails;
use PHPUnit\Framework\TestCase;

/**
 * Metadata Matches' Details: each signal with this title's side, the candidate's and the value it
 * scored, and after a Confirm the differences between the record and what Tabularr knows.
 */
final class ReviewMatchDetailsTest extends TestCase
{
    public function testEachSignalShowsBothSidesAndItsValue(): void
    {
        $details = self::details(MediaKind::Series, 'thetvdb', ['tmdb_id' => '70523'], new MatchEvidence([0 => 3, 1 => 10, 2 => 8], 3300.0, ['de', 'en']));
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark', 'Dunkel'], true, 3420.0, [1 => 10, 2 => 8], 'dark');

        $rows = $details->rows(self::candidate($facts, ['tmdb' => '70523', 'imdb' => 'tt5753856']));

        self::assertSame([
            ['Title', 'Dark', 'Dark', '100%', 'same'],
            ['Year', '2017', '2017', '100%', 'same'],
            ['Seasons', '2 seasons, 18 episodes', '2 seasons, 18 episodes', '100%', 'same'],
            ['Runtime', '55m', '57m', '98%', 'differs'],
            ['Language', 'DE, EN', 'DEU', 'Unknown', ''],
            ['Rank', '', 'Place 2', '50%', ''],
            ['IDs on Other Sites', 'TMDB 70523', 'TMDB 70523, IMDb tt5753856', '', 'same'],
        ], array_map(static fn(array $row): array => [$row['signal'], $row['title'], $row['candidate'], $row['match'], $row['state']], $rows ?? []));
    }

    /**
     * The row named IDs on Other Sites lists each side's IDs as links to their sites, one ID on
     * each line, because a plain list such as "TMDB 1234, TVDB 5678" reads as text nobody can
     * open. Every other row lists none.
     */
    public function testTheIdsOnOtherSitesAreLinksToEachSite(): void
    {
        $details = self::details(MediaKind::Series, 'thetvdb', ['tmdb_id' => '70523'], new MatchEvidence());
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark'], true);

        $rows = array_column($details->rows(self::candidate($facts, ['tmdb' => '70523', 'imdb' => 'tt5753856'])) ?? [], null, 'signal');

        self::assertSame([['label' => 'TMDB', 'id' => '70523', 'url' => 'https://www.themoviedb.org/tv/70523']], $rows[ReviewMatchDetails::IDS]['titleLinks'] ?? null);
        self::assertSame([
            ['label' => 'TMDB', 'id' => '70523', 'url' => 'https://www.themoviedb.org/tv/70523'],
            ['label' => 'IMDb', 'id' => 'tt5753856', 'url' => 'https://www.imdb.com/title/tt5753856/'],
        ], $rows[ReviewMatchDetails::IDS]['candidateLinks'] ?? null);
        self::assertArrayNotHasKey('titleLinks', $rows['Title'] ?? [], 'Only the IDs row lists links.');
    }

    /**
     * A Matched view's comparison lays what Tabularr knows beside TheTVDB's and TMDB's records,
     * in that order: a value that is not Tabularr's differs, a provider that has not matched the
     * title says so, and the last row lists each side's IDs as links.
     */
    public function testTheComparisonLaysTabularrBesideEachProvidersRecord(): void
    {
        $details = self::details(MediaKind::Series, 'themoviedb', ['tvdb_id' => '334824', 'tmdb_id' => '70523'], new MatchEvidence([1 => 10, 2 => 8], 3300.0, ['de']));
        $tvdb = new ProviderRecordFacts('334824', 'Dark', 2017, 3300.0, 'deu', ['tvdb_id' => '334824', 'tmdb_id' => '70523', 'imdb_id' => 'tt5753856'], [0 => 2, 1 => 10, 2 => 8]);
        $tmdb = new ProviderRecordFacts('70523', 'Dunkel', 2016, 3420.0, 'en', ['tmdb_id' => '70523', 'tvdb_id' => '334824'], [1 => 10, 2 => 8, 3 => 8]);

        $table = $details->comparison(['thetvdb' => $tvdb, 'themoviedb' => $tmdb], 'Dark', 2017);
        $cells = array_map(static fn(array $line): array => [$line['what'], ...array_map(static fn(array $cell): string => $cell['text'] . ($cell['state'] === '' ? '' : ' ' . $cell['state']), $line['cells'])], $table);

        self::assertSame([
            ['Title', 'Dark', 'Dark same', 'Dunkel differs'],
            ['Year', '2017', '2017 same', '2016 differs'],
            ['Seasons', '2 seasons, 18 episodes', '2 seasons, 18 episodes same', '3 seasons, 26 episodes differs'],
            ['Runtime', '55m', '55m same', '57m differs'],
            ['Language', 'DE', 'DE same', 'EN differs'],
            ['IDs on Other Sites', 'TMDB 70523, TheTVDB 334824', 'TMDB 70523, TheTVDB 334824, IMDb tt5753856 same', 'TMDB 70523, TheTVDB 334824 same'],
        ], $cells);
        self::assertSame('https://www.imdb.com/title/tt5753856/', $table[5]['cells'][1]['links'][2]['url'] ?? null);

        $alone = $details->comparison(['thetvdb' => null, 'themoviedb' => $tmdb], 'Dark', 2017);
        self::assertSame('Not matched', $alone[0]['cells'][1]['text']);
        self::assertSame([], $alone[5]['cells'][1]['links'], 'A provider that has not matched the title links nothing.');
    }

    /**
     * A TMDB series whose record holds no runtime is compared by the median runtime of its
     * episodes, and the cell says the runtime is its episodes', so nobody takes it for the
     * record's own.
     */
    public function testARuntimeFromTheEpisodesSaysSo(): void
    {
        $details = self::details(MediaKind::Series, 'themoviedb', [], new MatchEvidence([1 => 10], 3300.0, ['de']));
        $tmdb = new ProviderRecordFacts('70523', 'Dark', 2017, 3300.0, 'de', [], [1 => 10], runtimeOfEpisodes: true);

        $runtime = $details->comparison(['themoviedb' => $tmdb], 'Dark', 2017)[3];

        self::assertSame(['Runtime', '55m', '55m, the median of its episodes'], [$runtime['what'], $runtime['cells'][0]['text'], $runtime['cells'][1]['text']]);
        self::assertSame('same', $runtime['cells'][1]['state'], 'The runtime is compared without the words after it.');
    }

    public function testTheNameWrittenAsSearchedWinsATie(): void
    {
        $details = self::details(MediaKind::Series, 'themoviedb', [], new MatchEvidence());

        $rows = $details->rows(self::candidate(new MatchCandidateFacts('Shogun', 2024, ['Shōgun', 'Shogun'], false)));

        self::assertSame('Shogun', $rows[0]['candidate'] ?? null);
    }

    /**
     * Each side of the Title row holds one name, so neither is quoted. A row whose values the
     * candidate does not share is marked as differing, and one with a side not read is neither.
     */
    public function testOneNameHasNoQuotesAndARowSaysWhetherItsSidesAgree(): void
    {
        $details = self::details(MediaKind::Movie, 'themoviedb', ['tvdb_id' => '1', 'tmdb_id' => '9'], new MatchEvidence([1 => 1], 6000.0));
        $facts = new MatchCandidateFacts('Heat', 1995, ['Heat (1995)'], false);
        $candidate = new MatchCandidate('9', 'Heat', 1994, 'en', 0, [MatchSignal::Title->value => 0.8, MatchSignal::Year->value => 0.5, MatchSignal::Runtime->value => null], 0.7, true, externalIds: ['tvdb' => '2'], facts: $facts);

        $rows = array_column($details->rows($candidate) ?? [], null, 'signal');

        self::assertSame('Heat', $rows['Title']['title'] ?? null);
        self::assertSame('Heat (1995)', $rows['Title']['candidate'] ?? null);
        self::assertStringNotContainsString('“', implode('', array_column($rows, 'title')) . implode('', array_column($rows, 'candidate')));
        self::assertSame('differs', $rows['Title']['state'] ?? null);
        self::assertSame('differs', $rows['Year']['state'] ?? null);
        self::assertSame('', $rows['Runtime']['state'] ?? null, 'Not read on the candidate.');
        self::assertSame('', $rows[ReviewMatchDetails::IDS]['state'] ?? null, 'Not read on the candidate.');
    }

    /**
     * Whether a side holds a value comes from the data, not from the words a missing side is
     * shown as, so the films named Unknown and None agree with a candidate of the same name.
     */
    public function testATitleNamedLikeAMissingSideStillAgrees(): void
    {
        $details = self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence());

        foreach (['Unknown', 'None', 'Not read'] as $name) {
            $rows = array_column($details->rows(self::candidate(new MatchCandidateFacts($name, 2011, [$name], false))) ?? [], null, 'signal');

            self::assertSame($name, $rows['Title']['candidate'] ?? null);
            self::assertSame('same', $rows['Title']['state'] ?? null, $name);
        }
    }

    /** A Title row with no searched name or no candidate name to compare is neither same nor differs. */
    public function testATitleRowWithAnEmptySideIsNeitherSameNorDiffers(): void
    {
        $details = self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence());

        $noNames = array_column($details->rows(self::candidate(new MatchCandidateFacts('Heat', 1995, [], false))) ?? [], 'state', 'signal');
        $noSearch = array_column($details->rows(self::candidate(new MatchCandidateFacts('', 1995, ['Heat'], false))) ?? [], 'state', 'signal');

        self::assertSame('', $noNames['Title'] ?? null);
        self::assertSame('', $noSearch['Title'] ?? null);
    }

    public function testLinksDifferWhenAProviderBothHoldNamesAnotherId(): void
    {
        $details = self::details(MediaKind::Series, 'themoviedb', ['tvdb_id' => '1'], new MatchEvidence());
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark'], true);

        $rows = array_column($details->rows(self::candidate($facts, ['tvdb' => '2'])) ?? [], 'state', 'signal');
        $none = array_column($details->rows(self::candidate($facts, ['imdb' => 'tt1'])) ?? [], 'state', 'signal');

        self::assertSame('differs', $rows[ReviewMatchDetails::IDS] ?? null);
        self::assertSame('', $none[ReviewMatchDetails::IDS] ?? null, 'No provider is held by both.');
    }

    public function testDetailsNotReadSayNotReadAndAMovieHasNoSeasons(): void
    {
        $details = self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence());
        $facts = new MatchCandidateFacts('Heat', null, [], false);

        $rows = array_column($details->rows(self::candidate($facts)) ?? [], 'candidate', 'signal');

        self::assertSame(['Title' => 'None', 'Year' => '1995', 'Runtime' => 'Not read', 'Language' => 'DEU', 'Rank' => 'Place 2', ReviewMatchDetails::IDS => 'Not read'], $rows);
    }

    public function testACandidateStoredWithoutFactsHasNoRows(): void
    {
        self::assertNull(self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence())->rows(self::candidate(null)));
    }

    /**
     * The differences after a Confirm list only what disagrees: each name Tabularr knows that the
     * record lacks, each signal whose sides differ, the episodes and the seasons, and each ID on
     * a row of its own, so an ID the record does not hold stands out. Every row names the part
     * of the provider's edit page that holds its kind of data.
     */
    public function testTheDifferencesListOnlyWhatDisagreesWithTheEditPageOfEach(): void
    {
        $details = self::details(MediaKind::Series, 'themoviedb', ['tvdb_id' => '334824', 'imdb_id' => 'tt5753856', 'tmdb_id' => '70523'], new MatchEvidence([1 => 10, 2 => 8, 3 => 8], 3300.0, ['de']));
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark', 'Dunkel'], true, 3420.0, [1 => 10, 2 => 8]);
        $candidate = new MatchCandidate('70523', 'Dark', 2017, 'de', 0, [MatchSignal::Title->value => 1.0, MatchSignal::Year->value => 1.0, MatchSignal::Seasons->value => 0.6, MatchSignal::Runtime->value => 0.96, MatchSignal::Language->value => 1.0, MatchSignal::Rank->value => 1.0], 0.9, true, externalIds: ['imdb' => 'tt5753856'], facts: $facts);

        $rows = $details->differences($candidate, 'Dark', 2017, ['Dark', 'Dunkel', 'Тьма']);

        self::assertSame([
            ['Other Name', 'Тьма', 'Not listed', '', 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=alternative_titles'],
            ['Episodes', '26 episodes', '18 episodes', '', 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=seasons'],
            ['Seasons', '3 seasons', '2 seasons', '60%', 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=episode_groups'],
            ['Runtime', '55m', '57m', '96%', 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=primary_facts'],
            ['TVDB ID', '334824', 'None', '', 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=external_ids'],
        ], array_map(static fn(array $row): array => array_values($row), $rows ?? []));
    }

    /**
     * A title whose name the record lacks gets a Title row, and a year that differs gets a Year
     * row. A record whose details were not read compares no name, season, or ID it would only
     * seem to lack.
     */
    public function testARecordNotReadInFullComparesOnlyWhatItHolds(): void
    {
        $details = self::details(MediaKind::Movie, 'thetvdb', ['tmdb_id' => '949'], new MatchEvidence());
        $facts = new MatchCandidateFacts('Heat', 1995, ['Heat'], false, slug: 'heat');
        $candidate = new MatchCandidate('2187', 'Heat', 1994, 'en', 0, [MatchSignal::Title->value => 0.9, MatchSignal::Year->value => 0.5], 0.8, true, facts: $facts);

        $rows = $details->differences($candidate, 'Heat 1995 Cut', 1995, ['Heat, the Film']);

        self::assertSame([
            ['Title', 'Heat 1995 Cut', 'Heat', '90%', 'https://thetvdb.com/movies/heat/translations'],
            ['Year', '1995', '1994', '50%', 'https://thetvdb.com/movies/heat/edit'],
        ], array_map(static fn(array $row): array => array_values($row), $rows ?? []));
    }

    /**
     * A title whose stored name ends with its year, as the scanner keeps "Mommy Dearest (2025)"
     * from its folder, agrees with a record named without it, so the table lists no Title row.
     * Another name that ends with the year is compared the same way.
     */
    public function testATitleNamedWithItsYearAgreesWithTheRecordNamedWithoutIt(): void
    {
        $details = self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence());
        $facts = new MatchCandidateFacts('Mommy Dearest', 2025, ['Mommy Dearest'], true);
        $candidate = new MatchCandidate('285323', 'Mommy Dearest', 2025, 'en', 0, [MatchSignal::Title->value => 1.0, MatchSignal::Year->value => 1.0], 0.8, true, facts: $facts);

        self::assertSame([], $details->differences($candidate, 'Mommy Dearest (2025)', 2025, ['Mommy Dearest [2025]']));
    }

    public function testACandidateStoredWithoutFactsHasNoDifferences(): void
    {
        self::assertNull(self::details(MediaKind::Movie, 'themoviedb', [], new MatchEvidence())->differences(self::candidate(null), 'Dark', 2017, []));
    }

    /** @param array<string, string> $ids */
    private static function details(MediaKind $kind, string $service, array $ids, MatchEvidence $evidence): ReviewMatchDetails
    {
        $own = $service === 'thetvdb' ? 'tvdb_id' : 'tmdb_id';

        return new ReviewMatchDetails($service, $service === 'thetvdb' ? 'TheTVDB' : 'TMDB', $kind, $evidence, $ids, ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TheTVDB'], $own);
    }

    /** @param array<string, string> $externalIds */
    private static function candidate(?MatchCandidateFacts $facts, array $externalIds = []): MatchCandidate
    {
        $signals = [
            MatchSignal::Title->value    => 1.0,
            MatchSignal::Year->value     => 1.0,
            MatchSignal::Seasons->value  => 1.0,
            MatchSignal::Runtime->value  => 0.98,
            MatchSignal::Language->value => null,
            MatchSignal::Rank->value     => 0.5,
        ];

        return new MatchCandidate('334824', 'Dark', $facts === null ? 1995 : ($facts->searchedYear ?? 1995), 'deu', 1, $signals, 0.9, true, externalIds: $externalIds, facts: $facts);
    }
}
