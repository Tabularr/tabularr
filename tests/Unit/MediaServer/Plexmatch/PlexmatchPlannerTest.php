<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Library\Files\ReleaseSampleRule;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchPlan;
use App\MediaServer\Plexmatch\PlexmatchPlanner;
use App\MediaServer\Plexmatch\PlexmatchSourceFile;
use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use PHPUnit\Framework\TestCase;

/** A line only where it is sure, and never onto a number another file keeps. */
final class PlexmatchPlannerTest extends TestCase
{
    public function testAFileAtAnotherNumberGetsALineAndOneThatIsRightGetsNone(): void
    {
        $plan = self::plan([self::file('S01E01.mkv', 1), self::file('S02E01.mkv', 2)], [1 => ['a'], 2 => ['b']], ['a' => [1, 1], 'b' => [1, 2]]);

        self::assertSame(['ep: S01E02: S02E01.mkv'], self::lines($plan));
        self::assertSame([1, 0, 0, 0], [$plan->right, $plan->doubles, $plan->unsure, $plan->taken]);
        self::assertSame(['S01E01.mkv', 'S02E01.mkv'], $plan->files);
        self::assertSame(['S01E01.mkv' => '1:1', 'S02E01.mkv' => '2:1'], $plan->ownPlaces);
    }

    public function testASpecialGetsALineToo(): void
    {
        self::assertSame(['ep: S00E04: Specials/S00E01.mkv'], self::lines(self::plan([self::file('Specials/S00E01.mkv', 1)], [1 => ['a']], ['a' => [0, 4]])));
    }

    public function testAFileThatHoldsSeveralEpisodesGetsNone(): void
    {
        $plan = self::plan([
            new PlexmatchSourceFile('S02E01-E02.mkv', [1, 2], ['2:1', '2:2']),
            // The library knows one episode and the name says two.
            new PlexmatchSourceFile('S02E03-E04.mkv', [3], ['2:3', '2:4']),
            self::file('S02E05.mkv', 5),
        ], [1 => ['a'], 2 => ['b'], 3 => ['c'], 5 => ['e']], ['a' => [1, 1], 'b' => [1, 2], 'c' => [1, 3], 'e' => [1, 5]]);

        self::assertSame(['ep: S01E05: S02E05.mkv'], self::lines($plan));
        self::assertSame(2, $plan->doubles);
    }

    public function testOnlyASureMatchOrAPersonsGetsALine(): void
    {
        $files = [];
        $matches = [];
        $states = [EpisodeMatchState::Sure, EpisodeMatchState::Person, EpisodeMatchState::Review, EpisodeMatchState::None];
        foreach ($states as $index => $state) {
            $files[] = self::file('S02E0' . ($index + 1) . '.mkv', $index);
            $matches[$index] = new EpisodeMatch($state, $state === EpisodeMatchState::None ? [] : ['p' . $index]);
        }
        $order = self::order(['p0' => [1, 11], 'p1' => [1, 12], 'p2' => [1, 13]]);

        $plan = PlexmatchPlanner::plan($files, $matches, $order);

        self::assertSame(['ep: S01E11: S02E01.mkv', 'ep: S01E12: S02E02.mkv'], self::lines($plan));
        self::assertSame(2, $plan->unsure);
    }

    public function testAFileOfTwoOfTheProvidersEpisodesGetsNoneAndSoDoesOneTheOrderLacks(): void
    {
        $plan = self::plan([self::file('S02E01.mkv', 1), self::file('S02E02.mkv', 2)], [1 => ['a', 'b'], 2 => ['gone']], ['a' => [1, 1], 'b' => [1, 2]]);

        self::assertSame([], $plan->lines);
        self::assertSame(2, $plan->unsure);
    }

    public function testALineNeverTakesANumberAnotherFileKeeps(): void
    {
        // No match says what S01E02 is, so it keeps that number, which S02E01's episode has.
        $plan = self::plan([self::file('S01E02.mkv', 1), self::file('S02E01.mkv', 2), self::file('S02E02.mkv', 3)], [2 => ['b'], 3 => ['c']], ['b' => [1, 2], 'c' => [1, 3]]);

        self::assertSame(['ep: S01E03: S02E02.mkv'], self::lines($plan));
        self::assertSame(1, $plan->taken);
    }

    public function testANumberAFileFallsBackToIsTakenToo(): void
    {
        // S01E02 stays, so S01E03 keeps its number, so S01E04 keeps its own as well.
        $plan = self::plan([self::file('S01E02.mkv', 1), self::file('S01E03.mkv', 2), self::file('S01E04.mkv', 3), self::file('S02E09.mkv', 4)], [2 => ['b'], 3 => ['c'], 4 => ['d']], ['b' => [1, 2], 'c' => [1, 3], 'd' => [1, 9]]);

        self::assertSame(['ep: S01E09: S02E09.mkv'], self::lines($plan));
        self::assertSame(2, $plan->taken);
    }

    public function testADoubleFileKeepsBothItsNumbers(): void
    {
        $plan = self::plan([new PlexmatchSourceFile('S01E03-E04.mkv', [1, 2], ['1:3', '1:4']), self::file('S02E01.mkv', 3)], [3 => ['x']], ['x' => [1, 4]]);

        self::assertSame([], $plan->lines);
        self::assertSame([1, 1], [$plan->doubles, $plan->taken]);
    }

    public function testTwoEpisodesTheProviderJoinsGetNoLineAndTwoFilesOfOneEpisodeGetOneEach(): void
    {
        $joined = self::plan([self::file('S02E01.mkv', 1), self::file('S02E02.mkv', 2)], [1 => ['a'], 2 => ['a']], ['a' => [1, 1]]);
        self::assertSame([], $joined->lines, 'They would become two versions of one episode.');
        self::assertSame(2, $joined->taken);

        $versions = self::plan([self::file('S02E01 - 1080p.mkv', 1, '2:1'), self::file('S02E01 - 2160p.mkv', 1, '2:1')], [1 => ['a']], ['a' => [1, 1]]);
        self::assertSame(['ep: S01E01: S02E01 - 1080p.mkv', 'ep: S01E01: S02E01 - 2160p.mkv'], self::lines($versions));
    }

    /**
     * 904 1: a release sample that no media manager lists, beside the episode's file that one lists,
     * is left out of the plan, so the episode keeps its line and the sample gets none and is no file
     * of the plan. Where no media manager lists the episode's file either, the sample is a video of
     * the episode as any other, and both get the line, as two versions of one episode do.
     */
    public function testAReleaseSampleBesideAListedFileGetsNoLineAndIsLeftOut(): void
    {
        $episode = new PlexmatchSourceFile('Season 02/Naruto Shippuden - S02E01.mkv', [1], ['2:1'], listed: true);
        $sample = new PlexmatchSourceFile('Season 02/Naruto.Shippuden.S02E01.sample.mkv', [1], ['2:1'], sample: true);
        $next = new PlexmatchSourceFile('Season 02/Naruto Shippuden - S02E02.mkv', [2], ['2:2'], listed: true);

        $plan = self::plan([$episode, $sample, $next], [1 => ['a'], 2 => ['b']], ['a' => [2, 33], 'b' => [2, 34]]);

        self::assertSame(['ep: S02E33: Season 02/Naruto Shippuden - S02E01.mkv', 'ep: S02E34: Season 02/Naruto Shippuden - S02E02.mkv'], self::lines($plan));
        self::assertSame(['Season 02/Naruto Shippuden - S02E01.mkv', 'Season 02/Naruto Shippuden - S02E02.mkv'], $plan->files);
        self::assertSame(0, $plan->unsure);

        $unlisted = new PlexmatchSourceFile('Season 02/Naruto Shippuden - S02E01.mkv', [1], ['2:1']);
        self::assertSame(
            ['ep: S02E33: Season 02/Naruto.Shippuden.S02E01.sample.mkv', 'ep: S02E33: Season 02/Naruto Shippuden - S02E01.mkv'],
            self::lines(self::plan([$unlisted, $sample], [1 => ['a']], ['a' => [2, 33]])),
            'Where no media manager lists the episode, the sample is a video of it as any other.',
        );
    }

    /**
     * Where no media manager lists the episode's file or the sample, a sample no longer than the
     * longest sample Remove Release Leftover Files takes by default, beside a longer file of its
     * episode, is left out, so the episode keeps its line and the sample gets none. A longer sample,
     * and one whose length is not known, are videos of the episode as any other.
     */
    public function testAShortSampleBesideALongerUnlistedFileGetsNoLineAndIsLeftOut(): void
    {
        $episode = new PlexmatchSourceFile('Season 02/Show - S02E01.mkv', [1], ['2:1'], seconds: 1420.0);
        $sample = static fn(?float $seconds): PlexmatchSourceFile => new PlexmatchSourceFile('Season 02/Show.S02E01.sample.mkv', [1], ['2:1'], sample: true, seconds: $seconds);

        $plan = self::plan([$episode, $sample(52.0)], [1 => ['a']], ['a' => [2, 33]]);
        self::assertSame(['ep: S02E33: Season 02/Show - S02E01.mkv'], self::lines($plan));
        self::assertSame(['Season 02/Show - S02E01.mkv'], $plan->files);

        $shownWrong = PlexmatchPlanner::shownWrong([$episode, $sample(52.0)], ['Season 02/Show - S02E01.mkv' => [2, 33], 'Season 02/Show.S02E01.sample.mkv' => [2, 33]]);
        self::assertSame(['ep: S02E33: Season 02/Show - S02E01.mkv'], self::lines($shownWrong));

        $longer = self::plan([$episode, $sample(ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60 + 1.0)], [1 => ['a']], ['a' => [2, 33]]);
        self::assertSame(['Season 02/Show - S02E01.mkv', 'Season 02/Show.S02E01.sample.mkv'], $longer->files, 'A sample longer than the longest sample is a video of the episode.');
        $unknown = self::plan([$episode, $sample(null)], [1 => ['a']], ['a' => [2, 33]]);
        self::assertSame(['Season 02/Show - S02E01.mkv', 'Season 02/Show.S02E01.sample.mkv'], $unknown->files, 'A sample whose length is not known is a video of the episode.');
        $shorterEpisode = new PlexmatchSourceFile('Season 02/Show - S02E01.mkv', [1], ['2:1'], seconds: 40.0);
        self::assertCount(2, self::plan([$shorterEpisode, $sample(52.0)], [1 => ['a']], ['a' => [2, 33]])->files, 'Beside a shorter file, the sample is a video of the episode.');
    }

    /**
     * A sample of exactly the longest length a sample runs is a short one and gets no line, half a
     * second longer it is a video of its episode, and beside an episode's file whose length is not
     * read yet it is a video of its episode too.
     */
    public function testASampleOfTheLongestLengthIsShortAndOneBesideAnEpisodeOfUnknownLengthIsAVideo(): void
    {
        $longest = ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES * 60.0;
        $episode = static fn(?float $seconds): PlexmatchSourceFile => new PlexmatchSourceFile('Season 02/Show - S02E01.mkv', [1], ['2:1'], seconds: $seconds);
        $sample = static fn(float $seconds): PlexmatchSourceFile => new PlexmatchSourceFile('Season 02/Show.S02E01.sample.mkv', [1], ['2:1'], sample: true, seconds: $seconds);

        self::assertSame(['Season 02/Show - S02E01.mkv'], self::plan([$episode(1420.0), $sample($longest)], [1 => ['a']], ['a' => [2, 33]])->files);
        self::assertCount(2, self::plan([$episode(1420.0), $sample($longest + 0.5)], [1 => ['a']], ['a' => [2, 33]])->files);
        self::assertCount(2, self::plan([$episode(null), $sample(52.0)], [1 => ['a']], ['a' => [2, 33]])->files);
    }

    /** A plan of the files Plex shows wrong leaves such a sample out too, so it gets no line at the place Plex shows its episode at. */
    public function testAPlanOfTheFilesPlexShowsWrongLeavesASampleOut(): void
    {
        $episode = new PlexmatchSourceFile('Season 02/Show - S02E01.mkv', [1], ['2:1'], listed: true);
        $sample = new PlexmatchSourceFile('Season 02/Show.S02E01.sample.mkv', [1], ['2:1'], sample: true);

        $plan = PlexmatchPlanner::shownWrong([$episode, $sample], ['Season 02/Show - S02E01.mkv' => [2, 33], 'Season 02/Show.S02E01.sample.mkv' => [2, 33]]);

        self::assertSame(['ep: S02E33: Season 02/Show - S02E01.mkv'], self::lines($plan));
        self::assertSame(['Season 02/Show - S02E01.mkv'], $plan->files);
    }

    public function testAnOrderThatRepeatsANumberOrAnEpisodeGivesNoLine(): void
    {
        $order = new EpisodeOrderMembers(false, [self::member('a', 0, 1), self::member('b', 0, 1), self::member('c', 1, 1), self::member('c', 2, 1), self::member('d', 1, 2)]);
        $plan = PlexmatchPlanner::plan(
            [self::file('S09E01.mkv', 1), self::file('S09E02.mkv', 2), self::file('S09E03.mkv', 3)],
            [1 => new EpisodeMatch(EpisodeMatchState::Sure, ['a']), 2 => new EpisodeMatch(EpisodeMatchState::Sure, ['c']), 3 => new EpisodeMatch(EpisodeMatchState::Sure, ['d'])],
            $order,
        );

        self::assertSame(['ep: S01E02: S09E03.mkv'], self::lines($plan));
        self::assertSame(2, $plan->unsure);
    }

    public function testAFileWhoseNameStatesNoNumberIsToldItsOwn(): void
    {
        $plan = self::plan([new PlexmatchSourceFile('Show - 003.mkv', [1], ['1:3'], named: false)], [1 => ['a']], ['a' => [1, 3]]);

        self::assertSame(['ep: S01E03: Show - 003.mkv'], self::lines($plan));
        self::assertSame([], $plan->ownPlaces);
    }

    public function testANameThatBreaksTheLineGetsNone(): void
    {
        self::assertSame([], self::plan([self::file("S02E01\n.mkv", 1, '2:1')], [1 => ['a']], ['a' => [1, 1]])->lines);
    }

    /**
     * A plan that gives no file a line says why, from the files it left without one, so the run
     * that writes nothing names the cause. Where most files lost their line to a number another file
     * keeps, that is the cause, and a plan of the files Plex shows wrong says such a file is one Plex
     * shows right or one that gets no line itself, as the lab's 2 Broke Girls had all 20 such files.
     */
    public function testAPlanWithoutALineSaysWhy(): void
    {
        $taken = self::plan([self::file('S01E02.mkv', 1), self::file('S02E01.mkv', 2)], [2 => ['b']], ['b' => [1, 2]]);
        self::assertSame(PlexmatchNoLine::Taken, $taken->noLine());

        $unsure = self::plan([self::file('S02E01.mkv', 1), self::file('S02E02.mkv', 2)], [1 => ['a', 'b'], 2 => ['gone']], ['a' => [1, 1], 'b' => [1, 2]]);
        self::assertSame(PlexmatchNoLine::Unsure, $unsure->noLine());

        $doubles = self::plan([new PlexmatchSourceFile('S02E01-E02.mkv', [1, 2], ['2:1', '2:2'])], [1 => ['a'], 2 => ['b']], ['a' => [1, 1], 'b' => [1, 2]]);
        self::assertSame(PlexmatchNoLine::Doubles, $doubles->noLine());

        $right = self::plan([self::file('S01E01.mkv', 1)], [1 => ['a']], ['a' => [1, 1]]);
        self::assertSame(PlexmatchNoLine::AllRight, $right->noLine());

        $written = self::plan([self::file('S01E01.mkv', 1), self::file('S02E01.mkv', 2)], [1 => ['a'], 2 => ['b']], ['a' => [1, 1], 'b' => [1, 2]]);
        self::assertNull($written->noLine(), 'A plan with a line has no cause to tell.');

        // Plex shows S01E03 wrong and lists its episode at 1:2, which S01E02 keeps because Plex shows it right.
        $shownRight = PlexmatchPlanner::shownWrong([self::file('S01E02.mkv', 1), self::file('S01E03.mkv', 2)], ['S01E03.mkv' => [1, 2]]);
        self::assertSame(PlexmatchNoLine::TakenShownRight, $shownRight->noLine());
        self::assertSame(PlexmatchNoLine::NotListed, PlexmatchPlanner::shownWrong([self::file('S01E03.mkv', 2)], [])->noLine());
        self::assertSame(PlexmatchNoLine::Doubles, PlexmatchPlanner::shownWrong([new PlexmatchSourceFile('S01E03-E04.mkv', [1, 2], ['1:3', '1:4'])], ['S01E03-E04.mkv' => [1, 9]])->noLine());
    }

    /**
     * A plan counts the files each cause left, so the run's row names them all, and the cause it
     * gives for the whole series stays the one it gave before the files Plex lists nowhere were
     * counted, because the series' card gives that cause too.
     */
    public function testAPlanCountsTheFilesOfEachCauseAndKeepsTheCauseOfTheSeries(): void
    {
        $plan = PlexmatchPlanner::shownWrong(
            [self::file('S01E01.mkv', 1), self::file('S01E02.mkv', 2), self::file('S01E03.mkv', 3), self::file('S01E04.mkv', 4), new PlexmatchSourceFile('S01E05-E06.mkv', [5, 6], ['1:5', '1:6'])],
            ['S01E02.mkv' => [1, 1], 'S01E03.mkv' => null, 'S01E04.mkv' => null, 'S01E05-E06.mkv' => null],
        );

        self::assertSame([[], 1, 0, 0, 3, 1], [$plan->lines, $plan->taken, $plan->unsure, $plan->doubles, $plan->notListed, $plan->right]);
        self::assertSame(PlexmatchNoLine::TakenShownRight, $plan->noLine());
        self::assertSame(PlexmatchNoLine::NotListed, PlexmatchPlanner::shownWrong([self::file('S01E03.mkv', 3)], ['S01E03.mkv' => null])->noLine());
    }

    public function testTheLinesAreInTheOrderOfTheirPaths(): void
    {
        $plan = self::plan([self::file('S02E10.mkv', 1), self::file('S02E9.mkv', 2)], [1 => ['a'], 2 => ['b']], ['a' => [1, 1], 'b' => [1, 2]]);

        self::assertSame(['S02E9.mkv', 'S02E10.mkv'], array_map(static fn(PlexmatchLine $line): string => $line->path, $plan->lines));
    }

    private static function file(string $path, int $entryId, ?string $place = null): PlexmatchSourceFile
    {
        preg_match('/S(\d+)E(\d+)/', $path, $found);

        return new PlexmatchSourceFile($path, [$entryId], [$place ?? (int) ($found[1] ?? 0) . ':' . (int) ($found[2] ?? 0)]);
    }

    /**
     * @param list<PlexmatchSourceFile> $files
     * @param array<int, list<string>> $ids
     * @param array<string, array{int, int}> $places
     */
    private static function plan(array $files, array $ids, array $places): PlexmatchPlan
    {
        return PlexmatchPlanner::plan($files, array_map(static fn(array $of): EpisodeMatch => new EpisodeMatch(EpisodeMatchState::Sure, $of), $ids), self::order($places));
    }

    /** @param array<string, array{int, int}> $places */
    private static function order(array $places): EpisodeOrderMembers
    {
        return new EpisodeOrderMembers(false, array_map(static fn(string $id, array $at): array => self::member($id, $at[0], $at[1]), array_keys($places), $places));
    }

    /** @return array{season: int, number: int, absolute: null, id: string, name: string, date: null} */
    private static function member(string $id, int $season, int $number): array
    {
        return ['season' => $season, 'number' => $number, 'absolute' => null, 'id' => $id, 'name' => '', 'date' => null];
    }

    /** @return list<string> */
    private static function lines(PlexmatchPlan $plan): array
    {
        return array_map(static fn(PlexmatchLine $line): string => $line->text(), $plan->lines);
    }
}
