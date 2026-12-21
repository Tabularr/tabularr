<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The episode map's matcher: what two agreeing proofs match, what stays for a person, and what no
 * evidence joins. A provider's episode has its season and number in its id, as `1x13`.
 */
final class EpisodeMatchRunTest extends TestCase
{
    public function testOneAiredSeasonThatTheFilesSplitMatchesByNameAndDate(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 6) as $n) {
            $season = $n <= 3 ? 1 : 2;
            $files[] = self::file($season, $n <= 3 ? $n : $n - 3, 'The ' . self::WORDS[$n] . ' Lantern', '2024-01-0' . $n);
            $targets[] = self::episode(1, $n, 'The ' . self::WORDS[$n] . ' Lantern', '2024-01-0' . $n);
        }

        $matches = self::match($files, $targets);

        foreach ([201 => '1x4', 202 => '1x5', 203 => '1x6'] as $entryId => $id) {
            self::assertSame([$id], $matches[$entryId]->providerIds);
            self::assertSame(EpisodeMatchState::Sure, $matches[$entryId]->state);
            self::assertFalse(EpisodeProof::Number->in($matches[$entryId]->proofs), 'The provider numbers it otherwise.');
            self::assertTrue($matches[$entryId]->joins());
        }
    }

    /**
     * A Sonarr that serves TMDB's or an anime source's data numbers the files in that source's
     * order and names them in its words, while the series keeps its TheTVDB id. Here Sonarr
     * numbers two of TheTVDB's seasons as one season of 24, and its names are TMDB's, the same as
     * TheTVDB's but for their punctuation. Each file finds TheTVDB's episode by its name and date
     * and not by its number, so S01E13 is TheTVDB's S02E01.
     */
    public function testFilesInAnotherSourcesOrderFindTheTvdbsEpisodesByNameAndDate(): void
    {
        $names = ['Iron', 'Glass', 'Paper', 'Stone', 'River', 'Cloud', 'Ember', 'Frost', 'Thorn', 'Lark', 'Moth', 'Reed'];
        $files = [];
        $targets = [];
        foreach (range(1, 24) as $n) {
            $date = date('Y-m-d', strtotime('2022-04-03 +' . (7 * ($n - 1)) . ' days UTC'));
            $word = $names[($n - 1) % 12] . ($n > 12 ? ' Returns' : ' Rising');
            $files[] = self::file(1, $n, 'The ' . $word . '!', $date);
            $targets[] = self::episode($n > 12 ? 2 : 1, $n > 12 ? $n - 12 : $n, 'The ' . $word, $date);
        }

        $matches = self::match($files, $targets);

        self::assertSame(['1x1'], $matches[101]->providerIds);
        self::assertSame(['2x1'], $matches[113]->providerIds, 'TheTVDB numbers it S02E01.');
        self::assertSame(['2x12'], $matches[124]->providerIds);
        foreach ($matches as $entryId => $match) {
            self::assertSame(EpisodeMatchState::Sure, $match->state, (string) $entryId);
            self::assertTrue($match->joins(), (string) $entryId);
        }
        self::assertFalse(EpisodeProof::Number->in($matches[113]->proofs), 'The number is the other source\'s and proves nothing.');
    }

    /**
     * The same series where the source names the episodes in another language than TheTVDB, as an
     * anime source does in its romaji. The names say nothing, so the dates and the places decide.
     */
    public function testFilesNamedInAnotherLanguageFindTheTvdbsEpisodesByDate(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 24) as $n) {
            $date = date('Y-m-d', strtotime('2022-04-03 +' . (7 * ($n - 1)) . ' days UTC'));
            $files[] = self::file(1, $n, 'Hoshi no Kagami dai ' . $n . ' wa: Tsuki ' . str_repeat('ka', $n % 4 + 1), $date);
            $targets[] = self::episode($n > 12 ? 2 : 1, $n > 12 ? $n - 12 : $n, 'The Mirror of ' . self::WORDS[$n % 6 + 1] . ' Night ' . $n, $date);
        }

        $matches = self::match($files, $targets);

        self::assertSame(['2x1'], $matches[113]->providerIds);
        self::assertSame(['2x12'], $matches[124]->providerIds);
        self::assertTrue($matches[113]->joins());
    }

    public function testANumberThatHoldsAnotherEpisodeNamesNothing(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-03-01'), self::file(1, 2, 'Salt and Copper', '2020-03-08'), self::file(1, 3, 'A Quiet Harbor', '2020-03-15')],
            [self::episode(1, 1, 'The Amber Gate', '2020-03-01'), self::episode(1, 2, 'A Quiet Harbor', '2020-03-15'), self::episode(1, 3, 'The Winter Orchard', '2021-05-01')],
        );

        self::assertSame(['1x2'], $matches[103]->providerIds, 'The name and the date find it at another number.');
        self::assertSame(EpisodeMatchState::Sure, $matches[103]->state);
        self::assertFalse($matches[102]->joins(), 'Its own number is a different episode, held by another file.');
    }

    public function testANameAloneIsAReviewAndDoesNotJoinAtAnotherNumber(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-03-01'), self::file(1, 9, 'Salt and Copper', '2020-05-10')],
            [self::episode(1, 1, 'The Amber Gate', '2020-03-01'), self::episode(1, 5, 'Salt and Copper', '2020-03-29')],
        );

        self::assertSame(EpisodeMatchState::Review, $matches[109]->state);
        self::assertSame(['1x5'], $matches[109]->providerIds, 'The candidate is kept for the person.');
        self::assertSame(EpisodeProof::Name->value, $matches[109]->proofs);
        self::assertFalse($matches[109]->joins());
    }

    public function testANameOfThreeWordsThatOneEpisodeOnEachSideHasIsSureAlone(): void
    {
        $state = static fn(string $file, string $episode, ?string $date = null, string $server = ''): EpisodeMatchState => self::match(
            [self::file(1, 9, $file, $date, serverIds: $server === '' ? [] : [$server])],
            [self::episode(1, 4, $episode, '2020-03-01'), self::episode(1, 7, 'The Winter Orchard', '2021-03-01')],
        )[109]->state;

        self::assertSame(EpisodeMatchState::Sure, $state('Salt and Copper', 'Salt & Copper'));
        self::assertSame(EpisodeMatchState::Review, $state('Salt Copper', 'Salt Copper'), 'Two words may be another episode.');
        self::assertSame(EpisodeMatchState::Review, $state('Meet the Alphabets', 'Meet Alphabet S'), 'The letters are the same and the words are not.');
        self::assertSame(EpisodeMatchState::Review, $state('Salt and Copper', 'Salt and Copper', '2020-04-20'), 'The dates speak against it.');
        self::assertSame(EpisodeMatchState::Review, $state('Salt and Copper', 'Salt and Copper', server: '1x7'), 'A server shows another episode.');
    }

    public function testAGenericNameIsNoNameAndADateWithItsPlaceMatches(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 5) as $n) {
            $date = date('Y-m-d', strtotime('2023-01-01 +' . (7 * $n) . ' days UTC'));
            $files[] = self::file(2, $n, 'Episode ' . $n, $date);
            $targets[] = self::episode(1, $n + 10, 'Episode ' . ($n + 10), $date);
        }

        $matches = self::match($files, $targets);

        foreach (range(1, 5) as $n) {
            self::assertSame(['1x' . ($n + 10)], $matches[200 + $n]->providerIds);
            self::assertSame(EpisodeMatchState::Sure, $matches[200 + $n]->state);
            self::assertSame(EpisodeProof::Date->value | EpisodeProof::Place->value, $matches[200 + $n]->proofs & ~EpisodeProof::Runtime->value);
        }
    }

    public function testDatesADayApartNeverBeatTheNumberOfNamelessEpisodes(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 8) as $n) {
            $files[] = self::file(1, $n, 'Episode ' . $n, date('Y-m-d', strtotime('2024-04-01 +' . ($n >= 4 ? $n + 1 : $n) . ' days UTC')));
            $targets[] = self::episode(1, $n, 'Episode ' . $n, date('Y-m-d', strtotime('2024-04-01 +' . $n . ' days UTC')));
        }

        $matches = self::match($files, $targets);

        foreach ([4, 5, 6, 7] as $n) {
            self::assertSame(['1x' . $n], $matches[100 + $n]->providerIds, 'The date names the next episode, and the number says this one.');
            self::assertSame(EpisodeMatchState::Review, $matches[100 + $n]->state);
            self::assertTrue($matches[100 + $n]->joins(), 'What the number joined before the map stays joined.');
        }
    }

    public function testTwoEpisodesWithOneNameNeedTheDate(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'Homecoming', '2019-01-06'), self::file(2, 1, 'Homecoming', '2020-01-05'), self::file(3, 1, 'Homecoming')],
            [self::episode(4, 1, 'Homecoming', '2019-01-06'), self::episode(5, 1, 'Homecoming', '2020-01-05'), self::episode(6, 1, 'Homecoming', '2021-01-03')],
        );

        self::assertSame(['4x1'], $matches[101]->providerIds);
        self::assertSame(['5x1'], $matches[201]->providerIds);
        self::assertSame(EpisodeMatchState::None, $matches[301]->state, 'The undated one could be either.');
    }

    public function testSimilarWordsCountOnlyClearlyAheadOfTheNext(): void
    {
        $sure = self::match(
            [self::file(1, 1, 'The Strange Man of the Copper Mill', '2022-02-01')],
            [self::episode(1, 7, 'A Strange Man at the Copper Mill', '2022-02-01'), self::episode(1, 8, 'The Long Road', '2022-02-08')],
        );
        $close = self::match(
            [self::file(1, 1, 'The Copper Mill Murder')],
            [self::episode(1, 7, 'The Copper Mill Mystery'), self::episode(1, 8, 'The Copper Mill Mistake')],
        );

        self::assertSame(['1x7'], $sure[101]->providerIds);
        self::assertTrue(EpisodeProof::Similar->in($sure[101]->proofs));
        self::assertSame(EpisodeMatchState::Sure, $sure[101]->state);
        self::assertSame(EpisodeMatchState::None, $close[101]->state);
    }

    public function testNamesThatDifferInANumberAreNotAlike(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Copper Mill, Part 1', '2022-02-01')],
            [self::episode(1, 8, 'The Copper Mill (2)', '2022-03-08')],
        );

        self::assertSame(EpisodeMatchState::None, $matches[101]->state);
    }

    public function testNamesThatDifferOnlyInBracketsAreNotAlike(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-01-01'), self::file(1, 2, 'Auditions (2019)', '2020-01-08'), self::file(1, 3, 'Salt and Copper', '2020-01-15')],
            [self::episode(1, 1, 'The Amber Gate', '2020-01-01'), self::episode(1, 2, 'Auditions (2018)', '2020-01-20'), self::episode(1, 3, 'Salt and Copper', '2020-01-15')],
        );
        self::assertNotSame(EpisodeMatchState::Sure, $matches[102]->state);

        $towns = self::match([self::file(1, 9, 'Auditions (Boston)', '2020-01-08')], [self::episode(1, 4, 'Auditions (Dallas)', '2020-01-20')]);
        self::assertNotSame(['1x4'], $towns[109]->providerIds);

        $added = self::match([self::file(1, 9, 'Vertigo at Dawn', '2020-01-08')], [self::episode(1, 4, 'Vertigo at Dawn (Flight 604)', '2020-01-08')]);
        self::assertSame(EpisodeMatchState::Sure, $added[109]->state, 'One side alone adds the brackets.');
    }

    public function testASplitEpisodeHasSeveralIdsAndAJoinedOneIsSharedByTheFiles(): void
    {
        $split = self::match(
            [self::file(1, 1, 'Boating School / Pizza Delivery', '2010-05-01'), self::file(1, 2, 'The Reef', '2010-05-08')],
            [self::episode(1, 1, 'Boating School', '2010-05-01'), self::episode(1, 2, 'Pizza Delivery', '2010-05-01'), self::episode(1, 3, 'The Reef', '2010-05-08')],
        );
        self::assertSame(['1x1', '1x2'], $split[101]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $split[101]->state);
        self::assertSame(['1x3'], $split[102]->providerIds);

        $joined = self::match(
            [self::file(1, 1, 'Boating School', '2010-05-01'), self::file(1, 2, 'Pizza Delivery', '2010-05-01'), self::file(1, 3, 'The Reef', '2010-05-08')],
            [self::episode(1, 1, 'Boating School / Pizza Delivery', '2010-05-01'), self::episode(1, 2, 'The Reef', '2010-05-08')],
        );
        self::assertSame([['1x1'], ['1x1'], ['1x2']], array_map(static fn(EpisodeMatch $match): array => $match->providerIds, array_values($joined)));
        self::assertSame(EpisodeMatchState::Sure, $joined[102]->state);
    }

    public function testTwoPartsJoinedInOneEpisodeAreSureOnlyWhenTheLengthsSaySo(): void
    {
        $parts = static fn(float $seconds): array => [
            self::file(1, 1, 'The Crossing (1)', '2015-01-01', seconds: $seconds),
            self::file(1, 2, 'The Crossing (2)', '2015-01-01', seconds: $seconds),
        ];
        $whole = [self::episode(1, 1, 'The Crossing', '2015-01-01', 5000.0), self::episode(1, 2, 'Landfall', '2015-01-08', 2500.0)];

        self::assertSame(EpisodeMatchState::Sure, self::match($parts(2500.0), $whole)[102]->state);
        self::assertSame(EpisodeMatchState::Review, self::match($parts(5000.0), $whole)[102]->state, 'Each file is as long as the whole.');
    }

    public function testAPartOnlyOneSideNamesIsTheSameNameWhereNoOtherEpisodeHasIt(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'Riddle by the River', '1998-08-13'), self::file(1, 2, 'Copper Panic', '1998-08-20')],
            [self::episode(1, 1, 'Riddle by the River (1)', '1998-08-13'), self::episode(1, 2, 'Copper Panic (2)', '1998-08-20')],
        );

        self::assertSame(EpisodeMatchState::Sure, $matches[101]->state);
        self::assertSame(['1x2'], $matches[102]->providerIds);

        $two = self::match([self::file(1, 1, 'Riddle by the River')], [self::episode(1, 4, 'Riddle by the River (1)'), self::episode(1, 9, 'Riddle by the River (2)')]);
        self::assertNotSame(EpisodeMatchState::Sure, $two[101]->state);
    }

    public function testNamesInTwoLanguagesMatchByDateAndPlace(): void
    {
        $files = [];
        $targets = [];
        $korean = ['', '첫 만남', '비밀의 정원', '돌아온 사람', '마지막 편지', '새벽의 약속'];
        foreach (range(1, 5) as $n) {
            $date = date('Y-m-d', strtotime('2021-06-01 +' . (7 * $n) . ' days UTC'));
            $files[] = self::file(1, $n, 'The ' . self::WORDS[$n] . ' Promise', $date);
            $targets[] = self::episode(1, $n, $korean[$n], $date);
        }

        foreach (self::match($files, $targets) as $match) {
            self::assertSame(EpisodeMatchState::Sure, $match->state);
            self::assertFalse(EpisodeProof::Conflict->in($match->proofs));
        }
    }

    public function testUnlikeNamesOfOneLanguageOnOneDateStayForAPerson(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-03-01'), self::file(1, 2, 'Salt and Copper', '2020-03-08'), self::file(1, 3, 'Firebreak', '2020-03-15')],
            [self::episode(1, 1, 'The Amber Gate', '2020-03-01'), self::episode(1, 2, 'Salt and Copper', '2020-03-08'), self::episode(1, 3, 'Power Struggle', '2020-03-15')],
        );

        self::assertSame(EpisodeMatchState::Sure, $matches[102]->state);
        self::assertSame(EpisodeMatchState::Review, $matches[103]->state);
    }

    public function testATitleWithNoNamesOrDatesIsDecidedByTheNumberWhereEveryNumberIsHeld(): void
    {
        $files = [self::file(1, 1), self::file(1, 2), self::file(2, 1)];

        $fits = self::match($files, [self::episode(1, 1, 'Episode 1'), self::episode(1, 2, 'Episode 2'), self::episode(2, 1, 'Episode 1')]);
        self::assertSame([EpisodeMatchState::Sure, EpisodeMatchState::Sure, EpisodeMatchState::Sure], array_map(static fn(EpisodeMatch $match): EpisodeMatchState => $match->state, array_values($fits)));

        $lacks = self::match($files, [self::episode(1, 1, 'Episode 1'), self::episode(1, 2, 'Episode 2')]);
        self::assertFalse($lacks[101]->joins(), 'The order lacks S02E01, so S01E01 may be another episode there.');
        self::assertSame(EpisodeMatchState::Review, $lacks[101]->state);
    }

    public function testAnOrderOfSharedDatesPairsByNumberWithinTheDay(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 6) as $n) {
            $files[] = self::file(1, $n, 'Episode ' . $n, $n <= 3 ? '2024-02-01' : '2024-02-08');
            $targets[] = self::episode(1, $n, 'Episode ' . $n, $n <= 3 ? '2024-02-01' : '2024-02-08');
        }

        foreach (self::match($files, $targets) as $entryId => $match) {
            self::assertSame(['1x' . ($entryId - 100)], $match->providerIds);
            self::assertSame(EpisodeMatchState::Sure, $match->state);
        }
    }

    public function testAServersIdCountsOnlyWhereANameOrADateAgrees(): void
    {
        $alone = self::match([self::file(1, 9, serverIds: ['1x4'])], [self::episode(1, 4, 'Salt and Copper', '2020-01-01')]);
        self::assertSame(EpisodeMatchState::Review, $alone[109]->state, 'Nothing else supports the server.');
        self::assertSame(['1x4'], $alone[109]->providerIds);

        $named = self::match(
            [self::file(1, 9, 'Salt and Copper', serverIds: ['1x4'])],
            [self::episode(1, 4, 'Salt and Copper'), self::episode(1, 9, 'The Reef')],
        );
        self::assertSame(EpisodeMatchState::Sure, $named[109]->state);
        self::assertSame(EpisodeProof::Name->value | EpisodeProof::ServerId->value, $named[109]->proofs);

        $against = self::match(
            [self::file(1, 9, 'Salt and Copper', '2020-01-01', serverIds: ['1x9'])],
            [self::episode(1, 4, 'Salt and Copper', '2020-01-01'), self::episode(1, 9, 'The Reef', '2021-01-01')],
        );
        self::assertSame(['1x4'], $against[109]->providerIds, 'The server shows another episode, and the name and the date stand.');
        self::assertSame(EpisodeMatchState::Sure, $against[109]->state);
    }

    public function testAServersWrongIdTakesNoEpisodeFromTheFilesOfItsNumber(): void
    {
        $matches = self::match(
            [self::file(1, 1, serverIds: ['1x1']), self::file(1, 2, serverIds: ['1x3']), self::file(1, 3)],
            [self::episode(1, 1, 'The Amber Gate'), self::episode(1, 2, 'Salt and Copper'), self::episode(1, 3, 'The Reef')],
        );

        self::assertSame([['1x1'], ['1x2'], ['1x3']], array_map(static fn(EpisodeMatch $match): array => $match->providerIds, array_values($matches)));
        self::assertTrue($matches[102]->joins() && $matches[103]->joins(), 'What the numbers joined stays joined.');
        self::assertSame(EpisodeMatchState::Review, $matches[102]->state, 'The server names another, so a person judges it.');
        self::assertSame(EpisodeMatchState::Sure, $matches[103]->state);
    }

    public function testAnEpisodeAnOrderListsTwiceIsOneEpisode(): void
    {
        $listed = static fn(int $season, string $id, string $name): MetadataProviderEpisode => new MetadataProviderEpisode($season, 1, null, $id, $name, '2020-0' . $season . '-01', null);
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-01-01'), self::file(2, 1, 'Salt and Copper', '2020-02-01')],
            [$listed(1, 'a', 'The Amber Gate'), $listed(2, 'a', 'Salt and Copper')],
        );

        self::assertSame(['a'], $matches[101]->providerIds);
        self::assertFalse($matches[201]->joins());
    }

    public function testTheTagsAndTheGroupOfAReleaseAreNoEpisodeName(): void
    {
        $targets = [self::episode(1, 4, 'Uno', seconds: 2100.0), self::episode(1, 5, 'Proper', seconds: 2500.0), self::episode(1, 6, 'Harbor', seconds: 2100.0)];
        foreach (range(7, 20) as $n) {
            $targets[] = self::episode(1, $n, 'Night ' . chr(58 + $n) . 'el', seconds: 2100.0);
        }
        foreach (['My Show - S01E03 - Tres [WEBDL-1080p][Proper]-Harbor.mkv', 'My.Show.S01E03.Tres.PROPER.1080p.WEB-DL.H.264-Harbor.mkv'] as $fileName) {
            self::assertSame([], self::match([self::file(1, 3, seconds: 2500.0, fileName: $fileName)], $targets)[103]->providerIds, $fileName);
        }
        self::assertSame(['1x6'], self::match([self::file(1, 3, fileName: 'My Show - S01E03 - [WEBDL-1080p] - Tres-Harbor.mkv')], $targets)[103]->providerIds, 'A name after the tags keeps its hyphens.');
        self::assertSame(['1x6'], self::match([self::file(1, 3, fileName: 'My.Show.S01E03.Harbor.PROPER.1080p.WEB-DL-Grp.mkv')], $targets)[103]->providerIds);
    }

    public function testTheProvidersAnswerForAnotherIdIsOneProof(): void
    {
        $alone = self::match([self::file(3, 2, 'Firebreak', convertedId: '1x30')], [self::episode(1, 30, 'Power Struggle')]);
        self::assertSame(EpisodeMatchState::Review, $alone[302]->state);
        self::assertSame(['1x30'], $alone[302]->providerIds);

        $dated = self::match([self::file(3, 2, 'Firebreak', '2020-01-01', convertedId: '1x30')], [self::episode(1, 30, 'Power Struggle', '2020-01-01')]);
        self::assertSame(EpisodeMatchState::Sure, $dated[302]->state);
    }

    public function testAPersonsAnswerStandsAndTakesItsEpisode(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2020-03-01'), self::file(1, 2, 'Salt and Copper', '2020-03-08')],
            [self::episode(1, 1, 'The Amber Gate', '2020-03-01'), self::episode(1, 2, 'Salt and Copper', '2020-03-08')],
            answers: [101 => ['1x2'], 102 => []],
        );

        self::assertSame(EpisodeMatchState::Person, $matches[101]->state);
        self::assertSame(['1x2'], $matches[101]->providerIds);
        self::assertTrue($matches[101]->joins());
        self::assertSame(EpisodeMatchState::Person, $matches[102]->state);
        self::assertFalse($matches[102]->joins(), 'A person said it is not on the provider.');
    }

    public function testAFileNamesItsEpisodeWhereNoManagerDoes(): void
    {
        $matches = self::match(
            [
                self::file(1, 1, fileName: 'Show (2020) - S01E01 - 001 - [WEBDL-1080p] - The Amber Gate -GRP.mkv'),
                self::file(1, 2, fileName: 'Show (2020) - S01E02 - 002 - [WEBDL-1080p] - Salt and Copper -GRP.mkv'),
                self::file(1, 3, fileName: 'Show (2020) - S01E03 - 003 - [WEBDL-1080p] - The Reef at Night -GRP.mkv'),
            ],
            [self::episode(2, 1, 'The Amber Gate'), self::episode(2, 2, 'Salt & Copper'), self::episode(2, 3, 'The Reef'), self::episode(2, 4, 'The Reef at Night')],
        );

        self::assertSame(['2x1'], $matches[101]->providerIds);
        self::assertSame(['2x2'], $matches[102]->providerIds);
        self::assertSame(['2x4'], $matches[103]->providerIds, 'The longest name the file holds.');
        self::assertSame(EpisodeMatchState::Sure, $matches[101]->state);
    }

    public function testAnAbsoluteOrderNumbersByTheAbsoluteNumber(): void
    {
        $matches = self::match(
            [self::file(1, 1, absolute: 1), self::file(2, 1, absolute: 2)],
            [self::episode(1, 1, 'Episode 1', absolute: 1), self::episode(1, 2, 'Episode 2', absolute: 2)],
            absolute: true,
        );

        self::assertSame(['1x2'], $matches[201]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[201]->state);
        self::assertTrue(EpisodeProof::Number->in($matches[201]->proofs));
    }

    public function testASeasonWhoseNeighborsStandElsewhereJoinsNothingByItsNumber(): void
    {
        $matches = self::match(
            [self::file(1, 1, 'The Amber Gate', '2022-01-01'), self::file(1, 2, 'Salt and Copper', '2022-01-08'), self::file(1, 3, 'TBA')],
            [
                self::episode(1, 1, 'An Earlier Show', '2018-01-01'), self::episode(1, 2, 'Its Second', '2018-01-08'), self::episode(1, 3, 'Its Third', '2018-01-15'),
                self::episode(2, 1, 'The Amber Gate', '2022-01-01'), self::episode(2, 2, 'Salt and Copper', '2022-01-08'),
            ],
        );

        self::assertSame(['2x1'], $matches[101]->providerIds);
        self::assertFalse($matches[103]->joins());
        self::assertTrue(EpisodeProof::Conflict->in($matches[103]->proofs));
    }

    public function testANameOfOneFormWithAnotherNumberJoinsNoEpisodeByItsNumber(): void
    {
        $files = [self::file(0, 1, 'Chapter of the Lantern', '2011-11-19')];
        $targets = [];
        foreach (range(1, 5) as $n) {
            $files[] = self::file(0, $n + 1, 'Lantern Notes - 0' . $n, '2011-12-0' . $n);
            $targets[] = self::episode(0, $n, 'Lantern Notes - 0' . $n, '2011-10-1' . $n);
        }

        $matches = self::match($files, $targets);

        foreach (range(2, 5) as $n) {
            self::assertFalse($matches[$n]->joins(), 'Its name is the episode of the number before, so the one of its own number is another.');
            self::assertTrue(EpisodeProof::Conflict->in($matches[$n]->proofs));
        }
    }

    /**
     * Sonarr numbers a series' specials as TheTVDB does and TMDB numbers them in its own way, so the
     * special TMDB lists at a file's number is often another one. Here the season's files find their
     * episodes by their names, which shows that both sides name this series alike, and neither side
     * dates the special.
     */
    public function testASpecialNamedUnlikeTheEpisodeOfItsNumberTakesNoneOfItsText(): void
    {
        [$files, $targets] = self::seasonNamedAlike();
        $files[] = self::file(0, 1, 'Gag Reel');
        $targets[] = self::episode(0, 1, 'More Play Acts');

        $matches = self::match($files, $targets);

        self::assertSame(['0x1'], $matches[1]->providerIds, 'The episode of its number is still what a person is shown.');
        self::assertSame(EpisodeMatchState::Review, $matches[1]->state);
        self::assertTrue(EpisodeProof::Conflict->in($matches[1]->proofs), 'The names say it is another special.');
        self::assertFalse($matches[1]->joins());
        self::assertSame(EpisodeMatchState::Sure, $matches[102]->state, 'The season is matched as before.');
    }

    public function testASpecialWhoseNameIsLikeTheEpisodeOfItsNumberKeepsItsText(): void
    {
        [$files, $targets] = self::seasonNamedAlike();
        $files[] = self::file(0, 1, 'The Making of the Lantern');
        $targets[] = self::episode(0, 1, 'Making of the Lantern Show');

        $matches = self::match($files, $targets);

        self::assertFalse(EpisodeProof::Conflict->in($matches[1]->proofs));
        self::assertTrue($matches[1]->joins());
    }

    /** No file of the series found its episode by a name, so the unlike names may be of two languages. */
    public function testASpecialNamedUnlikeKeepsItsTextWhereNoNameOfTheSeriesMatched(): void
    {
        $files = [self::file(0, 1, 'Gag Reel')];
        $targets = [self::episode(0, 1, 'Pannen beim Dreh')];
        foreach (range(1, 4) as $n) {
            $files[] = self::file(1, $n, 'The ' . self::WORDS[$n] . ' Lantern');
            $targets[] = self::episode(1, $n, 'Die Laterne aus ' . self::WORDS[$n + 1] . 'heim');
        }

        $matches = self::match($files, $targets);

        self::assertFalse(EpisodeProof::Conflict->in($matches[1]->proofs));
        self::assertTrue($matches[1]->joins());
    }

    /** A season's numbers are the same on every source far more often than a season's names are. */
    public function testAnEpisodeOfASeasonNamedUnlikeKeepsTheTextOfItsNumber(): void
    {
        [$files, $targets] = self::seasonNamedAlike();
        $files[] = self::file(1, 5, 'A Child Comes Home');
        $targets[] = self::episode(1, 5, 'Maya Starts Her New Work');

        $matches = self::match($files, $targets);

        self::assertFalse(EpisodeProof::Conflict->in($matches[105]->proofs));
        self::assertTrue($matches[105]->joins());
    }

    /**
     * Four episodes of season 1 that both sides name and date alike.
     *
     * @return array{0: list<FileEpisode>, 1: list<MetadataProviderEpisode>}
     */
    private static function seasonNamedAlike(): array
    {
        $files = [];
        $targets = [];
        foreach (range(1, 4) as $n) {
            $files[] = self::file(1, $n, 'The ' . self::WORDS[$n] . ' Lantern', '2024-01-0' . $n);
            $targets[] = self::episode(1, $n, 'The ' . self::WORDS[$n] . ' Lantern', '2024-01-0' . $n);
        }

        return [$files, $targets];
    }

    public function testNamesOfOneFormWithOtherNumbersDecideNoSeasonByTheNumber(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 5) as $n) {
            $files[] = self::file(1, $n, 'Lantern Notes ' . ($n + 1));
            $targets[] = self::episode(1, $n, 'Lantern Notes ' . $n);
        }

        $matches = self::match($files, $targets);

        foreach (range(101, 105) as $entryId) {
            self::assertNotSame(EpisodeMatchState::Sure, $matches[$entryId]->state, 'Each name says another episode than the number.');
            self::assertFalse($matches[$entryId]->joins());
        }
    }

    public function testANameOfOneFormWithAnotherNumberOnTheSameDateStaysForAPerson(): void
    {
        $files = [];
        $targets = [];
        foreach (range(1, 6) as $n) {
            $date = date('Y-m-d', strtotime('2024-04-01 +' . (7 * $n) . ' days UTC'));
            $files[] = self::file(1, $n, 'Night Shift: Day ' . ($n === 4 ? 9 : $n), $date, serverIds: ['1x' . $n]);
            $targets[] = self::episode(1, $n, 'Night Shift: Day ' . $n, $date);
        }

        $matches = self::match($files, $targets);

        self::assertSame(['1x4'], $matches[104]->providerIds);
        self::assertSame(EpisodeMatchState::Review, $matches[104]->state, 'The names say another episode, the id and the date this one.');
        self::assertTrue($matches[104]->joins(), 'The date agrees, so the text stays.');
        self::assertSame(EpisodeMatchState::Sure, $matches[103]->state);
    }

    /**
     * A show whose DVD order differs from its aired order, with the files named in DVD order and Plex
     * set to it. Sonarr puts each file on the aired episode of its number and names it so, while the
     * file's own name and Plex's match both name the DVD episode. The match names the DVD episode and
     * says Sonarr differs, but only a person who watched the file knows which is right, because Sonarr
     * never renames a file after TVDB renames or reorders its episodes, so a file named for another
     * episode is either named out of date or filed under the wrong episode. A server set to the DVD
     * order shows what the numbers give and proves nothing more, so every such match waits for a
     * person, and a file whose name agrees with Sonarr stays sure.
     */
    public function testTheEpisodeTheFileNameAndTheServerAgreeOnWaitsForAPersonWhereSonarrNamesAnother(): void
    {
        [$files, $targets, $dvd, $aired] = self::dvdShow(withServer: true);

        $matches = self::match($files, $targets);

        foreach ($dvd as $n => $name) {
            self::assertSame(['dvd-' . $name], $matches[100 + $n]->providerIds, 'S01E' . $n . ' is named ' . $name . ', not Sonarr\'s ' . $aired[$n] . '.');
            self::assertSame($name !== $aired[$n] ? EpisodeMatchState::Review : EpisodeMatchState::Sure, $matches[100 + $n]->state, 'S01E' . $n);
            self::assertSame($name !== $aired[$n], EpisodeProof::SonarrDiffers->in($matches[100 + $n]->proofs), 'S01E' . $n);
        }
    }

    /** The file's name alone, with no server, never makes a match sure where Sonarr names another episode. */
    public function testTheFileNameAloneNamesTheEpisodeForAPersonToCheckWhereSonarrNamesAnother(): void
    {
        [$files, $targets, $dvd, $aired] = self::dvdShow(withServer: false);

        $matches = self::match($files, $targets);

        foreach ($dvd as $n => $name) {
            self::assertSame(['dvd-' . $name], $matches[100 + $n]->providerIds, 'S01E' . $n);
            self::assertSame($name !== $aired[$n] ? EpisodeMatchState::Review : EpisodeMatchState::Sure, $matches[100 + $n]->state, 'S01E' . $n);
        }
        self::assertTrue(EpisodeProof::SonarrDiffers->in($matches[102]->proofs));
    }

    /** A server that names a third episode, and a server alone with a file name that names none, leave Sonarr's episode. */
    public function testSonarrsEpisodeStandsWhereTheFileNameAndTheServerDoNotAgree(): void
    {
        [$files, $targets] = self::dvdShow(withServer: false);
        $files[1] = self::file(1, 2, 'Karma Chameleon', '2004-03-19', fileName: 'Wonderfalls (2004) - S01E02 - Pink Flamingos.mkv', serverIds: ['dvd-Wound-Up Penguin']);
        $files[2] = self::file(1, 3, 'Wound-Up Penguin', '2004-03-26', fileName: 'Wonderfalls (2004) - S01E03.mkv', serverIds: ['dvd-Karma Chameleon']);

        $matches = self::match(array_values($files), $targets);

        self::assertSame(['dvd-Karma Chameleon'], $matches[102]->providerIds);
        self::assertFalse(EpisodeProof::SonarrDiffers->in($matches[102]->proofs));
        self::assertSame(['dvd-Wound-Up Penguin'], $matches[103]->providerIds, 'Plex may number a file in another order than the one its file follows.');
        self::assertFalse(EpisodeProof::SonarrDiffers->in($matches[103]->proofs));
    }

    /**
     * Shows that Sonarr numbers as their files do, where one file's name holds the title of another
     * episode by chance, with the file of that other episode in the library and without it, and with
     * a media server that shows each file as the episode of its number, as Sonarr does, and without one.
     *
     * @return iterable<string, array{0: list<string>, 1: array<int, string>, 2: list<int>, 3: bool}> The episodes' names, the file names that differ from them by number, the episodes with no file, and whether a server shows each file.
     */
    public static function chanceTitles(): iterable
    {
        $shows = [
            'a respelled name holds the title Pilot' => [['Pilot', 'Wings', 'The Pilot Programs', 'Landing', 'Takeoff'], [3 => 'Show - S01E03 - Pilot Program.mkv'], []],
            'a shortened name holds the title Home' => [['Home', 'Wings', 'Coming Home Again', 'Landing', 'Takeoff'], [3 => 'Show - S01E03 - Coming Home.mkv'], []],
            'a name with a typing error ends in the title Phoenix' => [['Phoenix', 'Wings', 'Aftermath', 'Landing', 'Takeoff'], [4 => 'Show - S01E04 - Landng Phoenix.mkv'], []],
            'a respelled name holds the title of an episode with no file' => [['Pilot', 'Wings', 'The Pilot Programs', 'Landing', 'Takeoff'], [3 => 'Show - S01E03 - Pilot Program.mkv'], [1]],
            'a shortened name holds the title of an episode with no file' => [['Home', 'Wings', 'Coming Home Again', 'Landing', 'Takeoff'], [3 => 'Show - S01E03 - Coming Home.mkv'], [1]],
        ];
        foreach ($shows as $label => [$names, $fileNames, $withoutFile]) {
            yield $label => [$names, $fileNames, $withoutFile, false];
            yield $label . ', with a server' => [$names, $fileNames, $withoutFile, true];
        }
        // A server that shows Sonarr's episode keeps it where the name only holds another title, however unlike Sonarr's name is.
        yield 'a name holds the title Pilot and a word, with a server' => [['Pilot', 'Wings', 'Night Flight', 'Landing', 'Takeoff'], [3 => 'Show - S01E03 - Pilot Program.mkv'], [1], true];
    }

    /**
     * @param list<string> $names
     * @param array<int, string> $fileNames
     * @param list<int> $withoutFile
     */
    #[DataProvider('chanceTitles')]
    public function testSonarrsEpisodeStandsWhereAFileNameHoldsAnotherTitleByChance(array $names, array $fileNames, array $withoutFile, bool $served): void
    {
        $files = [];
        $targets = [];
        foreach ($names as $index => $name) {
            $n = $index + 1;
            $date = gmdate('Y-m-d', 1577836800 + 604800 * $n);
            $targets[] = self::episode(1, $n, $name, $date);
            if (!in_array($n, $withoutFile, true)) {
                $files[] = self::file(1, $n, $name, $date, fileName: $fileNames[$n] ?? sprintf('Show - S01E%02d - %s.mkv', $n, $name), serverIds: $served ? ['1x' . $n] : []);
            }
        }

        $matches = self::match($files, $targets);

        foreach ($files as $file) {
            $n = $file->number;
            self::assertSame(['1x' . $n], $matches[100 + $n]->providerIds, 'S01E' . $n);
            self::assertFalse(EpisodeProof::SonarrDiffers->in($matches[100 + $n]->proofs), 'S01E' . $n . ' is the episode Sonarr names, so its name, date, and plot stay.');
            self::assertSame(EpisodeMatchState::Sure, $matches[100 + $n]->state, 'S01E' . $n);
        }
    }

    /** A name in DVD order that ends in a word no release tag covers, as Sonarr's quality "DVD", still names its episode. */
    public function testAFileNameWithAWordAfterItsTitleStillWinsOverSonarrsEpisode(): void
    {
        [$files, $targets, $dvd, $aired] = self::dvdShow(withServer: false);
        foreach ($files as $index => $file) {
            $files[$index] = self::file(1, $file->number, $file->name, $file->date, fileName: str_replace('.mkv', ' DVD.mkv', $file->fileName));
        }

        $matches = self::match($files, $targets);

        foreach ($dvd as $n => $name) {
            self::assertSame(['dvd-' . $name], $matches[100 + $n]->providerIds, 'S01E' . $n);
            self::assertSame($name !== $aired[$n], EpisodeProof::SonarrDiffers->in($matches[100 + $n]->proofs), 'S01E' . $n);
        }
    }

    /**
     * Food Wars! as TMDB names it: Sonarr names S04E12 "The New Totsuki Elite Ten", as the file is
     * titled, and TMDB names the same episode '"The Totsuki Ten" Reborn' and has a special named
     * "Totsuki Elite Ten". The file's title is Sonarr's name, so it names Sonarr's episode, and the
     * file stays on it with Sonarr's name and date.
     */
    public function testAFileTitledAsSonarrNamesItsEpisodeStaysOnItWhereTheProviderNamesItOtherwise(): void
    {
        $names = [1 => 'Amber Gate', 'Copper Road', '"The Totsuki Ten" Reborn', 'Silver Bell', 'Crimson Tide'];
        $targets = [self::episode(0, 1, 'Totsuki Elite Ten', '2021-01-01')];
        $files = [];
        foreach ($names as $n => $name) {
            $date = gmdate('Y-m-d', 1577836800 + 604800 * $n);
            $targets[] = self::episode(1, $n, $name, $date);
            $sonarr = $n === 3 ? 'The New Totsuki Elite Ten' : $name;
            $files[] = self::file(1, $n, $sonarr, $date, fileName: sprintf('Food Wars! (2015) - S01E%02d - [WEBDL-1080p] - %s -GROUP.mkv', $n, $sonarr), serverIds: ['1x' . $n]);
        }

        $matches = self::match($files, $targets);

        self::assertSame(['1x3'], $matches[103]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[103]->state);
        self::assertFalse(EpisodeProof::SonarrDiffers->in($matches[103]->proofs), 'Sonarr names the episode as the file does.');
    }

    /**
     * Mojo Swoptops as TMDB dates it, one episode short: Sonarr names S01E03 "Cheesy Cheesy Bang
     * Bang", as the file is titled, and dates it a day late, on the day of TMDB's S01E04 "UFO". The
     * title is alike to TMDB's S01E03 "Cheesy Bang Bang", so the file holds that episode and Sonarr's
     * date is set aside.
     */
    public function testAFileTitledAsSonarrNamesItsEpisodeTakesTheEpisodeItsTitleNamesWhereSonarrDatesAnother(): void
    {
        $tmdb = [1 => ['Mojo Rocks', '2024-10-08'], ['Got Your Goat', '2024-10-09'], ['Cheesy Bang Bang', '2024-10-10'], ['UFO', '2024-10-11'], ['Ice Scream', '2024-10-14']];
        $sonarr = [1 => ['Mojo Rocks', '2024-10-08'], ['Got Your Goat', '2024-10-09'], ['Cheesy Cheesy Bang Bang', '2024-10-11'], ['UFO', '2024-10-11'], ['Ice Scream', '2024-10-14']];
        $targets = [];
        $files = [];
        foreach ($tmdb as $n => [$name, $date]) {
            $targets[] = self::episode(1, $n, $name, $date);
            $files[] = self::file(1, $n, $sonarr[$n][0], $sonarr[$n][1], fileName: sprintf('Mojo Swoptops (2024) - S01E%02d - [WEBDL-1080p] - %s -GROUP.mkv', $n, $sonarr[$n][0]));
        }

        $matches = self::match($files, $targets);

        self::assertSame(['1x3'], $matches[103]->providerIds);
        self::assertSame(['1x4'], $matches[104]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[103]->state);
        self::assertTrue(EpisodeProof::SonarrDiffers->in($matches[103]->proofs), "Sonarr's date is of another episode.");
    }

    /**
     * Scare Tactics as TMDB names it: each episode holds several pranks, Sonarr names an episode by
     * all of them, as the files are titled, and TMDB by one. TMDB holds S01E02 and S01E03 in the other
     * order on Sonarr's dates, so each file's title holds the name TMDB gives the other number, and
     * each file goes to the episode its title holds although it is titled as Sonarr names it.
     */
    public function testTwoFilesTitledAsSonarrNamesThemTakeTheEpisodesTheirTitlesHoldWhereTheProviderSwapsThem(): void
    {
        $tmdb = [1 => 'Car Wash', "Freddy's Revenge", 'Alien House Call', 'The Blob'];
        $sonarr = [
            1 => 'Car Wash, Eye of the Beholder, Tastes Like Chicken, Meet My Psycho Girlfriend',
            "Alien House Call, Hackman Attacks, Final Entry, Hannah's Abduction",
            "Freddy's Revenge, Super Meth, Men in Black Coats, Junkyard Monster",
            'The Blob, Road Rage, Strip Club, Man of the Haunted House',
        ];
        $targets = [];
        $files = [];
        foreach ($tmdb as $n => $name) {
            $date = gmdate('Y-m-d', 1577836800 + 604800 * $n);
            $targets[] = self::episode(1, $n, $name, $date);
            $files[] = self::file(1, $n, $sonarr[$n], $date, fileName: sprintf('Scare Tactics (2003) - S01E%02d - [WEBDL-1080p] - %s -GROUP.mkv', $n, str_replace([',', "'"], '', $sonarr[$n])));
        }

        $matches = self::match($files, $targets);

        self::assertSame(['1x3'], $matches[102]->providerIds);
        self::assertSame(['1x2'], $matches[103]->providerIds);
    }

    /**
     * Atomic Puppet as TMDB names it: "AP vs. Disastro II" is the second fight, which TMDB names "AP
     * vs Disastro Round 2". A title that is a name and a Roman numeral names the second of that name,
     * so the file does not take "AP vs Disastro", which another file holds.
     */
    public function testATitleThatIsANameAndARomanNumeralDoesNotNameTheEpisodeOfThatName(): void
    {
        $tmdb = [1 => 'Jealous Monkey', 'AP vs Disastro', 'Hairbrained', 'Uncle Joey', 'AP vs Disastro Round 2'];
        $files = [1 => 'Jealous Monkey', 'AP vs. Disastro', 'Hairbrained', 'AP vs. Disastro II', 'Ice Cold Fury'];
        $targets = [];
        $episodes = [];
        foreach ($tmdb as $n => $name) {
            $targets[] = self::episode(1, $n, $name);
            $episodes[] = self::file(1, $n, fileName: sprintf('Atomic Puppet (2016) - S01E%02d - [WEBDL-1080p] - %s -GROUP.mkv', $n, $files[$n]));
        }

        $matches = self::match($episodes, $targets);

        self::assertSame(['1x2'], $matches[102]->providerIds);
        self::assertNotSame(['1x2'], $matches[104]->providerIds, 'S01E04 holds the second fight.');
    }

    /**
     * Jake and the Never Land Pirates as TMDB lists it: "Peter Pan Returns I" and "Peter Pan Returns
     * II" are the two halves of the special "Peter Pan Returns", which no file holds whole.
     */
    public function testTwoTitlesThatAreANameAndRomanNumeralsAreTheHalvesOfTheEpisodeOfThatName(): void
    {
        $tmdb = [1 => 'Hide and Seek', 'Off Duty', 'Treasure Hunt', 'Cubby Cove'];
        $targets = [self::episode(0, 1, 'Peter Pan Returns')];
        $files = [];
        foreach ($tmdb as $n => $name) {
            $targets[] = self::episode(1, $n, $name);
            $files[] = self::file(1, $n, fileName: sprintf('Jake (2011) - S01E%02d - [WEBDL-1080p] - %s.mkv', $n, $name));
        }
        $files[] = self::file(1, 5, fileName: 'Jake (2011) - S01E05 - [WEBDL-1080p] - Peter Pan Returns I.mkv');
        $files[] = self::file(1, 6, fileName: 'Jake (2011) - S01E06 - [WEBDL-1080p] - Peter Pan Returns II.mkv');

        $matches = self::match($files, $targets);

        self::assertSame(['0x1'], $matches[105]->providerIds);
        self::assertSame(['0x1'], $matches[106]->providerIds);
    }

    public function testAProviderWithNoEpisodesMatchesNothing(): void
    {
        self::assertSame(EpisodeMatchState::None, self::match([self::file(1, 1, 'The Amber Gate')], [])[101]->state);
    }

    private const array WORDS = ['', 'Amber', 'Copper', 'Silver', 'Crimson', 'Golden', 'Hidden'];

    /**
     * Wonderfalls as TheTVDB lists it in DVD order, which the provider here answers in, with its aired
     * dates, and Sonarr's entries, which are the aired episodes of the same numbers. Each file is named
     * after the DVD episode of its number, as a person who keeps that order names it.
     *
     * @return array{0: list<FileEpisode>, 1: list<MetadataProviderEpisode>, 2: array<int, string>, 3: array<int, string>}
     */
    private static function dvdShow(bool $withServer): array
    {
        $dvd = [1 => 'Wax Lion', 'Pink Flamingos', 'Karma Chameleon', 'Wound-Up Penguin', 'Crime Dog', 'Muffin Buffalo', 'Barrel Bear', 'Lovesick Ass', 'Safety Canary', 'Lying Pig', 'Cocktail Bunny', 'Totem Mole', 'Caged Bird'];
        $aired = [1 => 'Wax Lion', 'Karma Chameleon', 'Wound-Up Penguin', 'Pink Flamingos', 'Crime Dog', 'Muffin Buffalo', 'Cocktail Bunny', 'Lying Pig', 'Barrel Bear', 'Lovesick Ass', 'Safety Canary', 'Totem Mole', 'Caged Bird'];
        $airedAt = array_flip($aired);
        $date = static fn(string $name): string => date('Y-m-d', strtotime('2004-03-12 +' . (7 * ($airedAt[$name] - 1)) . ' days UTC'));
        $files = [];
        $targets = [];
        foreach ($dvd as $n => $name) {
            $targets[] = new MetadataProviderEpisode(1, $n, null, 'dvd-' . $name, $name, $date($name), null);
            $files[] = self::file(1, $n, $aired[$n], $date($aired[$n]), fileName: 'Wonderfalls (2004) - S01E' . sprintf('%02d', $n) . ' - ' . $name . '.mkv', serverIds: $withServer ? ['dvd-' . $name] : []);
        }

        return [$files, $targets, $dvd, $aired];
    }

    /** A daily series' file holds its air date where another file holds its number, and its title follows the date. */
    public function testTheTitleOfAFileNamedByItsAirDateNamesItsEpisode(): void
    {
        $matches = self::match(
            [
                self::file(1, 1, fileName: 'Some Show (2020) - 2020-12-04 - [WEBDL-1080p] - Salt and Copper -GRP.mkv'),
                self::file(1, 2, fileName: 'Some.Show.2020.12.11.The.Amber.Gate.1080p.WEB.h264-GRP.mkv'),
            ],
            [self::episode(1, 1, 'The Amber Gate'), self::episode(1, 2, 'Salt and Copper')],
        );

        self::assertSame([['1x2'], ['1x1']], [$matches[101]->providerIds, $matches[102]->providerIds]);
    }

    /**
     * A file no media manager has, named by its air date alone, stands on the episode of that date, so
     * the date and the number it took from the date are its proofs, whatever else the order lists.
     */
    public function testAFileNamedByAnAirDateOneEpisodeHasIsThatEpisodeForSure(): void
    {
        $matches = self::match(
            [self::file(2024, 2, fileName: 'Lab Daily Talk - 2024-03-06 - [WEBDL-1080p].mkv')],
            [self::episode(2024, 1, 'Harbor Lights', '2024-03-05'), self::episode(2024, 2, 'Copper Kettle', '2024-03-06'), self::episode(2024, 3, 'Night Market', '2024-03-07')],
        );

        self::assertSame(['2024x2'], $matches[202402]->providerIds);
        self::assertSame(EpisodeMatchState::Sure, $matches[202402]->state);
        self::assertTrue(EpisodeProof::Date->in($matches[202402]->proofs));
        self::assertTrue($matches[202402]->joins());
    }

    /**
     * Where two episodes share the air date a file is named by, the number the file took from that
     * date tells nothing, so a person chooses its episode, also when two such files stand on the two.
     */
    /** @param list<int> $numbers */
    #[DataProvider('filesOfADayTwoEpisodesShare')]
    public function testAFileNamedByAnAirDateTwoEpisodesShareWaitsForAPerson(array $numbers): void
    {
        $titles = [2 => 'Studio Tour', 3 => 'Viewer Mail'];
        $files = [];
        foreach ($numbers as $number) {
            $files[] = self::file(2024, $number, fileName: 'Lab Daily Talk - 2024-03-06 - ' . $titles[$number] . '.mkv');
        }

        $matches = self::match($files, [self::episode(2024, 1, 'Harbor Lights', '2024-03-05'), self::episode(2024, 2, 'Copper Kettle', '2024-03-06'), self::episode(2024, 3, 'Night Market', '2024-03-06')]);

        foreach ($numbers as $number) {
            self::assertSame(EpisodeMatchState::Review, $matches[202400 + $number]->state, (string) $number);
            self::assertSame(['2024x' . $number], $matches[202400 + $number]->providerIds, 'It is offered the episode it stands on.');
            self::assertFalse($matches[202400 + $number]->joins(), 'The episode\'s text waits for the person too.');
        }
    }

    /** @return array<string, array{list<int>}> */
    public static function filesOfADayTwoEpisodesShare(): array
    {
        return ['one file' => [[2]], 'a file on each' => [[2, 3]]];
    }

    /** The episode title after the date tells which of the day's episodes the file is. */
    public function testTheTitleAfterAnAirDateTwoEpisodesShareNamesItsEpisode(): void
    {
        $matches = self::match(
            [self::file(2024, 2, fileName: 'Lab Daily Talk - 2024-03-06 - Night Market.mkv')],
            [self::episode(2024, 2, 'Copper Kettle', '2024-03-06'), self::episode(2024, 3, 'Night Market', '2024-03-06')],
        );

        self::assertSame([EpisodeMatchState::Sure, ['2024x3']], [$matches[202402]->state, $matches[202402]->providerIds]);
    }

    /**
     * @param list<FileEpisode> $files
     * @param list<MetadataProviderEpisode> $targets
     * @param array<int, list<string>> $answers
     * @return array<int, EpisodeMatch>
     */
    private static function match(array $files, array $targets, bool $absolute = false, array $answers = []): array
    {
        return (new EpisodeMatchRun($files, $targets, ['Some Show'], $absolute, $answers))->run();
    }

    /** @param list<string> $serverIds */
    private static function file(int $season, int $number, string $name = '', ?string $date = null, ?float $seconds = null, ?int $absolute = null, string $fileName = '', array $serverIds = [], string $convertedId = ''): FileEpisode
    {
        $entryId = $season * 100 + $number;

        return new FileEpisode($entryId, $season, $number, $absolute, $name, $date, $seconds, [$entryId], $fileName, $serverIds, $convertedId);
    }

    private static function episode(int $season, int $number, string $name, ?string $date = null, ?float $seconds = null, ?int $absolute = null): MetadataProviderEpisode
    {
        return new MetadataProviderEpisode($season, $number, $absolute, $season . 'x' . $number, $name, $date, $seconds);
    }
}
