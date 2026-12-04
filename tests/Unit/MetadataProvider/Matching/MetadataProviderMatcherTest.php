<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Matching;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchDetail;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchLookup;
use App\MetadataProvider\Matching\MatchQuery;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\MatchVerdict;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\Matching\TitleSimilarity;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use PHPUnit\Framework\TestCase;

/** The matcher's searches, detail reads and ranking, over a lookup that answers from arrays. */
final class MetadataProviderMatcherTest extends TestCase
{
    public function testAnExactNameAndYearRanksFirstAndIsAcceptedWithAClearMargin(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Heat|1995'] = [
            self::candidate('1', MediaKind::Movie, 'Heat', 1986),
            self::candidate('949', MediaKind::Movie, 'Heat', 1995),
            self::candidate('3', MediaKind::Movie, 'Heated', 1995),
        ];
        $lookup->details['movie:949'] = new MatchDetail('949', 'Heat', 'Heat', 1995, 'en', [], 10200.0, []);

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Heat', 1995, new MatchEvidence([], 10260.0, ['en']))], $lookup)[0];

        self::assertTrue($verdict->answered);
        self::assertFalse($verdict->withoutYear);
        $top = $verdict->top();
        self::assertNotNull($top);
        self::assertSame('949', $top->providerId);
        self::assertTrue($top->detailed);
        self::assertSame(1.0, $top->signal(MatchSignal::Runtime));
        self::assertTrue($verdict->accepts(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN, SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR));
    }

    public function testTwoNamesakesOfOneYearAreTooCloseToAccept(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|The Office|2005'] = [
            self::candidate('2316', MediaKind::Series, 'The Office', 2005),
            self::candidate('9999', MediaKind::Series, 'The Office', 2005),
        ];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'The Office', 2005, new MatchEvidence())], $lookup)[0];

        self::assertCount(2, $verdict->candidates);
        self::assertFalse($verdict->accepts(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN, SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR), 'A close pair goes to review.');
    }

    public function testAYearThatFindsNothingIsSearchedAgainWithoutIt(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Moone Boy|2013'] = [];
        $lookup->searches['series|Moone Boy|'] = [self::candidate('44', MediaKind::Series, 'Moone Boy', 2012)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Moone Boy', 2013, new MatchEvidence())], $lookup)[0];

        self::assertTrue($verdict->withoutYear);
        self::assertSame(['series|Moone Boy|2013', 'series|Moone Boy|'], $lookup->searched);
        $top = $verdict->top();
        self::assertNotNull($top);
        self::assertSame('44', $top->providerId);
        self::assertSame(SettingsRegistry::METADATA_PROVIDER_MATCH_YEAR_NEAR_SCORE, $top->signal(MatchSignal::Year));
    }

    public function testACandidateKeepsTheIdsItsDetailsLinkItTo(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Heat|1995'] = [self::candidate('949', MediaKind::Movie, 'Heat', 1995), self::candidate('1', MediaKind::Movie, 'Heat', 1986)];
        $lookup->details['movie:949'] = new MatchDetail('949', 'Heat', 'Heat', 1995, 'en', [], 10200.0, [], ['tmdb' => '949', 'imdb' => 'tt0113277']);

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Heat', 1995, new MatchEvidence())], $lookup)[0];

        self::assertSame(['tmdb' => '949', 'imdb' => 'tt0113277'], $verdict->candidates[0]->externalIds);
        self::assertSame([], $verdict->candidates[1]->externalIds, 'A candidate whose details were not read links nothing.');
    }

    public function testACandidateKeepsWhatItWasScoredOn(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Dark|2017'] = [
            new MetadataProviderCandidate('334824', MediaKind::Series, 'Dark', 'Dark', 2017, 'deu', slug: 'dark'),
            self::candidate('1', MediaKind::Series, 'Dark Matter', 2015),
        ];
        $lookup->details['series:334824'] = new MatchDetail('334824', 'Dark', 'Dark', 2017, 'deu', ['Dark (2017)', 'Dark'], 3420.0, [1 => 10, 2 => 8], ['tmdb' => '70523']);

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Dark', 2017, new MatchEvidence([1 => 10]))], $lookup)[0];
        $read = $verdict->candidates[0]->facts;
        $searched = $verdict->candidates[1]->facts;

        self::assertNotNull($read);
        self::assertSame(['Dark', 2017, ['Dark', 'Dark (2017)'], true, 3420.0, [1 => 10, 2 => 8], 'dark'], [$read->searchedName, $read->searchedYear, $read->names, $read->detailsRead, $read->runtimeSeconds, $read->seasonEpisodes, $read->slug]);
        self::assertNotNull($searched);
        self::assertSame([false, null, []], [$searched->detailsRead, $searched->runtimeSeconds, $searched->seasonEpisodes], 'A candidate whose details were not read keeps only its search result.');
    }

    public function testOnlyTheBestCandidatesDetailsAreRead(): void
    {
        $lookup = new ArrayMatchLookup();
        $list = [];
        for ($i = 1; $i <= 8; $i++) {
            $list[] = self::candidate((string) $i, MediaKind::Movie, $i === 6 ? 'Arrival' : 'Other ' . $i, 2016);
        }
        $lookup->searches['movie|Arrival|2016'] = $list;

        (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Arrival', 2016, new MatchEvidence())], $lookup);

        self::assertCount(SettingsRegistry::METADATA_PROVIDER_MATCH_DETAIL_READS, $lookup->detailed);
        self::assertContains('movie:6', $lookup->detailed, 'The best name is read even far down the answer.');
    }

    public function testACandidateThatLeadsOnlyBecauseItsDetailsWereNotReadHasThemReadBeforeTheVerdict(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Home|2015'] = array_map(static fn(string $id): MetadataProviderCandidate => self::candidate($id, MediaKind::Series, 'Home', 2015), ['100', '101', '102', '103']);
        foreach (['100', '101', '102', '103'] as $id) {
            $lookup->details['series:' . $id] = new MatchDetail($id, 'Home', 'Home', 2015, 'en', [], 5400.0, [1 => 1]);
        }
        $query = new MatchQuery(MediaKind::Series, 'Home', 2015, new MatchEvidence([1 => 10, 2 => 10], 1300.0, ['en']));

        $verdict = (new MetadataProviderMatcher())->matchMany([$query], $lookup)[0];

        $top = $verdict->top();
        self::assertNotNull($top);
        self::assertTrue($top->detailed, 'The fourth namesake led only because nothing was held against it.');
        self::assertContains('series:103', $lookup->detailed);
        self::assertFalse($verdict->accepts(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN, SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR));
        self::assertSame(count($lookup->detailed), count(array_unique($lookup->detailed)), 'No candidate is read twice.');
    }

    public function testAnUnreadCandidateThatRisesToTheTopAndFitsIsAcceptedOnItsDetails(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Home|2015'] = array_map(static fn(string $id): MetadataProviderCandidate => self::candidate($id, MediaKind::Series, 'Home', 2015), ['100', '101', '102', '103']);
        foreach (['100', '101', '102'] as $id) {
            $lookup->details['series:' . $id] = new MatchDetail($id, 'Home', 'Home', 2015, 'en', [], 5400.0, [1 => 1]);
        }
        $lookup->details['series:103'] = new MatchDetail('103', 'Home', 'Home', 2015, 'en', [], 1300.0, [1 => 10, 2 => 10]);
        $query = new MatchQuery(MediaKind::Series, 'Home', 2015, new MatchEvidence([1 => 10, 2 => 10], 1300.0, ['en']));

        $verdict = (new MetadataProviderMatcher())->matchMany([$query], $lookup)[0];

        $top = $verdict->top();
        self::assertNotNull($top);
        self::assertSame('103', $top->providerId);
        self::assertTrue($top->detailed);
        self::assertSame(1.0, $top->signal(MatchSignal::Seasons));
        self::assertTrue($verdict->accepts(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN, SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR));
    }

    public function testALeadingCandidateWhoseLaterDetailReadGetsNoAnswerLeavesTheQueryUnanswered(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Home|2015'] = array_map(static fn(string $id): MetadataProviderCandidate => self::candidate($id, MediaKind::Series, 'Home', 2015), ['100', '101', '102', '103']);
        foreach (['100', '101', '102'] as $id) {
            $lookup->details['series:' . $id] = new MatchDetail($id, 'Home', 'Home', 2015, 'en', [], 5400.0, [1 => 1]);
        }
        $lookup->unanswered = ['series:103'];
        $query = new MatchQuery(MediaKind::Series, 'Home', 2015, new MatchEvidence([1 => 10, 2 => 10], 1300.0, ['en']));

        $verdict = (new MetadataProviderMatcher())->matchMany([$query], $lookup)[0];

        self::assertFalse($verdict->answered);
        self::assertSame([], $verdict->candidates);
    }

    public function testASearchWithNoAnswerIsUnansweredRatherThanEmpty(): void
    {
        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Lost', 2001, new MatchEvidence())], new ArrayMatchLookup())[0];

        self::assertFalse($verdict->answered);
        self::assertSame([], $verdict->candidates);
    }

    public function testACountryTagIsCutWhenTheNameAsWrittenFindsNothing(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Chosen (CN)|2020'] = [];
        $lookup->searches['series|Chosen (CN)|'] = [];
        $lookup->searches['series|Chosen|2020'] = [self::candidate('7', MediaKind::Series, 'Chosen', 2020)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Chosen (CN)', 2020, new MatchEvidence())], $lookup)[0];

        self::assertSame(['series|Chosen (CN)|2020', 'series|Chosen (CN)|', 'series|Chosen|2020'], $lookup->searched);
        self::assertSame(MatchQueryForm::CountryTag, $verdict->form);
        self::assertFalse($verdict->withoutYear);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title), 'The cut name is the one scored.');
    }

    public function testANameFoundOnlyWithoutItsCountryTagGoesToAPersonUnlessARecordCarriesTheCutNameExactly(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Chosen (CN)|2018'] = [];
        $lookup->searches['series|Chosen (CN)|'] = [];
        $lookup->searches['series|Chosen|2018'] = [self::candidate('7', MediaKind::Series, 'The Chosen', 2018)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Chosen (CN)', 2018, new MatchEvidence())], $lookup)[0];

        self::assertSame(MatchQueryForm::CountryTag, $verdict->form);
        self::assertSame(TitleSimilarity::SAME_WITHOUT_ARTICLE, $verdict->top()?->signal(MatchSignal::Title));
        self::assertFalse($verdict->accepts(0.85, 0.1, 0.9), 'The Chosen is another name than Chosen, so a person decides.');

        $exact = new ArrayMatchLookup();
        $exact->searches['series|Chosen (CN)|2018'] = [];
        $exact->searches['series|Chosen (CN)|'] = [];
        $exact->searches['series|Chosen|2018'] = [self::candidate('8', MediaKind::Series, 'Chosen', 2018)];

        $exactVerdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Chosen (CN)', 2018, new MatchEvidence())], $exact)[0];

        self::assertTrue($exactVerdict->accepts(0.85, 0.1, 0.9), 'A record named exactly as the name without its tag is accepted.');
    }

    public function testATitleScoreAtTheFloorFromAFuzzyComparisonGoesToAPerson(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Tata Titi|2019'] = [self::candidate('5', MediaKind::Series, 'Tita Tati', 2019)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Tata Titi', 2019, new MatchEvidence())], $lookup)[0];

        self::assertSame(TitleSimilarity::FUZZY_CEILING, $verdict->top()?->signal(MatchSignal::Title), 'Both keys hold the same letter pairs.');
        self::assertFalse($verdict->accepts(0.85, 0.1, TitleSimilarity::FUZZY_CEILING));
    }

    public function testTheSameWordsInAnotherOrderGoToAPerson(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Dog Bites Man|2006'] = [self::candidate('3', MediaKind::Movie, 'Man Bites Dog', 2006)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Dog Bites Man', 2006, new MatchEvidence())], $lookup)[0];

        self::assertFalse($verdict->accepts(0.85, 0.1, 0.9));
    }

    public function testATitleAndItsSubtitleWrittenTheOtherWayRoundAreStillAccepted(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Jason Lives Friday the 13th Part VI|1986'] = [self::candidate('10225', MediaKind::Movie, 'Friday the 13th Part VI: Jason Lives', 1986)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Jason Lives Friday the 13th Part VI', 1986, new MatchEvidence())], $lookup)[0];

        self::assertTrue($verdict->accepts(0.85, 0.1, 0.9));
    }

    public function testReleaseTagsAreCutWhenTheNameAsWrittenFindsNothing(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|[YTS MX] Angels Egg|1985'] = [];
        $lookup->searches['movie|[YTS MX] Angels Egg|'] = [];
        $lookup->searches['movie|Angels Egg|1985'] = [self::candidate('21453', MediaKind::Movie, 'Angels Egg', 1985)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, '[YTS MX] Angels Egg', 1985, new MatchEvidence())], $lookup)[0];

        self::assertSame(['movie|[YTS MX] Angels Egg|1985', 'movie|[YTS MX] Angels Egg|', 'movie|Angels Egg|1985'], $lookup->searched);
        self::assertSame(MatchQueryForm::ReleaseTags, $verdict->form);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title), 'The name without its tags is the one scored.');
    }

    public function testANameHoldingAkaIsSearchedAsThePartBeforeItThenThePartAfterIt(): void
    {
        $lookup = new ArrayMatchLookup();
        foreach (['Angels Egg AKA Tenshi no Tamago', 'Angels Egg'] as $name) {
            $lookup->searches['movie|' . $name . '|1985'] = [];
            $lookup->searches['movie|' . $name . '|'] = [];
        }
        $lookup->searches['movie|Tenshi no Tamago|1985'] = [self::candidate('15916', MediaKind::Movie, 'Tenshi no Tamago', 1985)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Angels Egg AKA Tenshi no Tamago', 1985, new MatchEvidence())], $lookup)[0];

        self::assertSame([
            'movie|Angels Egg AKA Tenshi no Tamago|1985',
            'movie|Angels Egg AKA Tenshi no Tamago|',
            'movie|Angels Egg|1985',
            'movie|Angels Egg|',
            'movie|Tenshi no Tamago|1985',
        ], $lookup->searched);
        self::assertSame(MatchQueryForm::AkaAfter, $verdict->form);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title), 'The part searched is the name scored.');
    }

    public function testABracketTheNameAsWrittenFindsIsNeverCut(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|[C] The Money of Soul and Possibility Control|2011'] = [self::candidate('239951', MediaKind::Series, '[C] The Money of Soul and Possibility Control', 2011)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, '[C] The Money of Soul and Possibility Control', 2011, new MatchEvidence())], $lookup)[0];

        self::assertSame(['series|[C] The Money of Soul and Possibility Control|2011'], $lookup->searched);
        self::assertSame(MatchQueryForm::AsWritten, $verdict->form);
    }

    public function testADashSubtitleCutIsScoredByTheNameAsWritten(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Area 88 - OVA|'] = [];
        $lookup->searches['movie|Area 88 OVA|'] = [];
        $lookup->searches['movie|Area 88|'] = [self::candidate('88', MediaKind::Movie, 'Area 88', null)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Area 88 - OVA', null, new MatchEvidence())], $lookup)[0];

        self::assertSame(MatchQueryForm::DashSubtitle, $verdict->form);
        $top = $verdict->top();
        self::assertNotNull($top);
        self::assertSame('88', $top->providerId);
        self::assertLessThan(SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR, $top->signal(MatchSignal::Title) ?? 1.0);
    }

    public function testAnAndIsWrittenAsAnAmpersandWhenEveryOtherFormFindsNothing(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['movie|Shake Rattle and Roll|1984'] = [];
        $lookup->searches['movie|Shake Rattle and Roll|'] = [];
        $lookup->searches['movie|Shake Rattle & Roll|1984'] = [self::candidate('42', MediaKind::Movie, 'Shake, Rattle & Roll', 1984)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, 'Shake Rattle and Roll', 1984, new MatchEvidence())], $lookup)[0];

        self::assertSame(['movie|Shake Rattle and Roll|1984', 'movie|Shake Rattle and Roll|', 'movie|Shake Rattle & Roll|1984'], $lookup->searched);
        self::assertSame(MatchQueryForm::Ampersand, $verdict->form);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title));
    }

    public function testTheFirstWordsAreSearchedOnlyForALookupThatNamesThemAndScoredAsWritten(): void
    {
        $name = 'Rascal Does Not Dream of Bunny Girl Senpai';
        $query = new MatchQuery(MediaKind::Series, $name, 2018, new MatchEvidence());
        $found = [self::candidate('345596', MediaKind::Series, 'Rascal Does Not Dream of Bunny Girl Senpai', 2018)];

        $plain = new ArrayMatchLookup();
        $plain->searches = ['series|' . $name . '|2018' => [], 'series|' . $name . '|' => [], 'series|Rascal Does Not Dream|2018' => $found];
        $missed = (new MetadataProviderMatcher())->matchMany([$query], $plain)[0];

        $tvdb = new ArrayMatchLookup();
        $tvdb->retries = [...MatchQueryForm::retries(), MatchQueryForm::FirstWords];
        $tvdb->searches = $plain->searches;
        $verdict = (new MetadataProviderMatcher())->matchMany([$query], $tvdb)[0];

        self::assertNotContains('series|Rascal Does Not Dream|2018', $plain->searched);
        self::assertNull($missed->top());
        self::assertSame(['series|' . $name . '|2018', 'series|' . $name . '|', 'series|Rascal Does Not Dream|2018'], $tvdb->searched);
        self::assertSame(MatchQueryForm::FirstWords, $verdict->form);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title));
    }

    public function testAFirstWordsCandidateWithAnotherFullNameScoresLow(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->retries = [MatchQueryForm::FirstWords];
        $lookup->searches['series|Level 1 Demon Lord|2023'] = [self::candidate('9', MediaKind::Series, 'Level 1 Demon Lord Goes Fishing', 2023)];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Level 1 Demon Lord and One Room Hero', 2023, new MatchEvidence())], $lookup)[0];

        self::assertLessThan(0.9, $verdict->top()?->signal(MatchSignal::Title) ?? 0.0, 'The candidate is scored against the full name, not the four words searched.');
    }

    public function testACutNameScoresTheTitleItWasCutFromInFull(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Campfire Cooking in Another World with My Absur|2023'] = [
            self::candidate('7', MediaKind::Series, 'Campfire Cooking in Another World with My Absurd Skill', 2023),
        ];
        $query = MatchQuery::named(MediaKind::Series, 'Campfire Cooking in Another World with My Absur...', 2023, new MatchEvidence());

        $verdict = (new MetadataProviderMatcher())->matchMany([$query], $lookup)[0];

        self::assertSame(['series|Campfire Cooking in Another World with My Absur|2023'], $lookup->searched);
        self::assertSame(1.0, $verdict->top()?->signal(MatchSignal::Title));
    }

    public function testATitleNamedWithItsOwnYearIsScoredWithoutIt(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches['series|Anne of Green Gables|1979'] = [
            self::candidate('84569', MediaKind::Series, 'Anne of Green Gables (1979)', 1979),
            self::candidate('77', MediaKind::Series, 'Anne of Green Gables (1985)', 1987),
        ];

        $verdict = (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Series, 'Anne of Green Gables', 1979, new MatchEvidence())], $lookup)[0];

        self::assertSame('84569', $verdict->top()?->providerId);
        self::assertSame(1.0, $verdict->top()->signal(MatchSignal::Title));
        self::assertLessThan(1.0, $verdict->candidates[1]->signal(MatchSignal::Title), 'A year in the name other than the title\'s own stays in it.');
    }

    public function testANameThatFindsSomethingAsWrittenIsNotRetried(): void
    {
        $lookup = new ArrayMatchLookup();
        $lookup->searches["movie|Healin' Good_PreCure|2020"] = [self::candidate('5', MediaKind::Movie, 'Other', 2020)];

        (new MetadataProviderMatcher())->matchMany([new MatchQuery(MediaKind::Movie, "Healin' Good_PreCure", 2020, new MatchEvidence())], $lookup);

        self::assertSame(["movie|Healin' Good_PreCure|2020"], $lookup->searched);
    }

    public function testATitleSignalBelowTheFloorIsNotAcceptedWhateverTheScore(): void
    {
        $signals = [MatchSignal::Title->value => 0.7, MatchSignal::Year->value => 1.0];
        $verdict = new MatchVerdict(
            new MatchQuery(MediaKind::Series, 'Untucked', 2009, new MatchEvidence()),
            [new MatchCandidate('1', 'Drag Race', 2009, 'en', 0, $signals, 0.95, true)],
            true,
            false,
        );

        self::assertFalse($verdict->accepts(0.85, 0.1, 0.9));
        self::assertFalse($verdict->accepts(0.85, 0.1, 0.7), 'A fuzzy title score passes a floor only when it is above it.');
        self::assertTrue($verdict->accepts(0.85, 0.1, 0.69));
    }

    private static function candidate(string $id, MediaKind $kind, string $title, ?int $year): MetadataProviderCandidate
    {
        return new MetadataProviderCandidate($id, $kind, $title, $title, $year, 'en');
    }
}

/** A match lookup answering from arrays, recording what it was asked. */
final class ArrayMatchLookup implements MatchLookup
{
    /** @var list<MatchQueryForm> */
    public array $retries;

    public function __construct()
    {
        $this->retries = MatchQueryForm::retries();
    }

    public function retries(): array
    {
        return $this->retries;
    }

    /** @var array<string, list<MetadataProviderCandidate>> keyed `kind|name|year` */
    public array $searches = [];

    /** @var array<string, ?MatchDetail> keyed `kind:id` */
    public array $details = [];

    /** @var list<string> */
    public array $searched = [];

    /** @var list<string> */
    public array $detailed = [];

    /** @var list<string> the `kind:id` reads that get no answer */
    public array $unanswered = [];

    public function search(array $requests): array
    {
        $out = [];
        foreach ($requests as $key => $request) {
            $name = $request['kind']->value . '|' . $request['name'] . '|' . ($request['year'] ?? '');
            $this->searched[] = $name;
            if (array_key_exists($name, $this->searches)) {
                $out[$key] = $this->searches[$name];
            }
        }

        return $out;
    }

    public function details(array $requests): array
    {
        $out = [];
        foreach ($requests as $key => $request) {
            $name = $request['kind']->value . ':' . $request['id'];
            $this->detailed[] = $name;
            if (in_array($name, $this->unanswered, true)) {
                continue;
            }
            $out[$key] = $this->details[$name] ?? null;
        }

        return $out;
    }
}
