<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The speech aligner on three open films played one after another, with their own subtitles
 * broken in the ways a subtitle meets a video, each scored against where its lines belong.
 *
 * The program is Tears of Steel, Cosmos Laundromat, and Sprite Fright, whose speech profile and
 * subtitles are in tests/Fixtures/SpeechSync with their licenses. Each subtitle, placed where its
 * film starts in the program, is the truth. A case is a broken copy of it, sometimes with a broken
 * profile, and its score is the share of the lines that have a truth whose start the aligner puts
 * within half a second of it, where a line the alignment takes out counts as wrong. Each threshold
 * is the score the aligner reached when the test was written, less a margin, so a change that
 * makes the aligner worse on a kind of break fails here.
 */
final class SpeechAlignerTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../../../Fixtures/SpeechSync/';

    /** Each film's subtitle and where the film starts in the program, in milliseconds. */
    private const array FILMS = [
        ['Tears of Steel (2012).es.srt', 0],
        ['Cosmos Laundromat (2015).en.srt', 734_167],
        ['Sprite Fright (2021).pt.srt', 1_464_783],
    ];

    /** How far from its truth a line may start and count as right. */
    private const int TOLERANCE_MS = 500;

    private static ?string $profile = null;

    /** @var list<array{int, int, string}>|null */
    private static ?array $program = null;

    private static ?string $filmProfile = null;

    /** @var list<array{int, int, string}>|null */
    private static ?array $film = null;

    /**
     * Each kind of break, with the lowest share of lines the aligner must put right.
     *
     * @return iterable<string, array{string, float}>
     */
    public static function breaks(): iterable
    {
        yield 'in sync' => ['in_sync', 0.95];
        yield 'moved 7.3 seconds later' => ['later_7s', 0.95];
        yield 'moved 45 seconds earlier' => ['earlier_45s', 0.95];
        yield 'moved 183 seconds later' => ['later_183s', 0.95];
        yield 'timed for the PAL release' => ['pal', 0.95];
        yield 'a drift of 0.15%' => ['drift', 0.95];
        yield 'a 90-second scene the video lacks' => ['cut', 0.9];
        yield 'a 60-second scene the subtitle lacks' => ['recut', 0.9];
        yield 'ad breaks in the subtitle' => ['subtitle_ads', 0.9];
        yield 'ad breaks in the video' => ['video_ads', 0.85];
        yield 'two discs in one subtitle' => ['two_discs', 0.9];
        yield "the whole film's subtitle for its second half" => ['second_half', 0.9];
        yield 'signs listed after the dialogue, moved 7.3 seconds later' => ['signs_last', 0.95];
    }

    #[DataProvider('breaks')]
    public function testLinesTheBrokenSubtitleUpWithTheSpeech(string $kind, float $least): void
    {
        [$lines, $truth, $profile] = self::broken($kind);

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . ', ratio ' . $alignment->ratio . ', sure ' . $alignment->sureShare . '.');
        self::assertGreaterThanOrEqual($least, self::share($alignment, $lines, $truth));
    }

    public function testLeavesAnInSyncSubtitleAsItIs(): void
    {
        $lines = self::program();

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines));

        self::assertCount(1, $alignment->parts);
        self::assertTrue($alignment->parts[0]->movesNothing());
        self::assertTrue($alignment->parts[0]->coversEveryLine());
        self::assertSame([], $alignment->removedLines());
    }

    public function testLeavesAsItIsASubtitleWhoseBestShiftIsNoChangeThoughNoWindowIsSure(): void
    {
        // Every line up to 2.5 seconds early or late, as a subtitle timed by hand, so no window
        // is sure of its shift, but the whole file's best shift is no change.
        mt_srand(4);
        $loose = [];
        foreach (self::program() as [$start, $end, $text]) {
            $off = mt_rand(-2_500, 2_500);
            $loose[] = [$start + $off, $end + $off, $text];
        }
        usort($loose, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($loose));

        self::assertFalse($alignment->isRefused());
        self::assertCount(1, $alignment->parts);
        self::assertTrue($alignment->parts[0]->movesNothing());
    }

    public function testLinesUpAShiftedSubtitleThoughNoWindowIsSureOfItsShift(): void
    {
        // Every line up to 2.5 seconds early or late around a shift of 4 seconds, so no window is
        // sure of its shift, but the whole file's shift stands far above chance.
        mt_srand(4);
        $loose = [];
        foreach (self::program() as [$start, $end, $text]) {
            $off = mt_rand(-2_500, 2_500) + 4_000;
            $loose[] = [$start + $off, $end + $off, $text];
        }
        usort($loose, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($loose));

        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . ', ratio ' . $alignment->ratio . '.');
        self::assertCount(1, $alignment->parts);
        self::assertEqualsWithDelta(-4_000, $alignment->parts[0]->offsetMs, 300);
    }

    public function testLeavesAnInSyncFilmAsItIsWhenItsOpeningSongIsListedAfterTheDialogue(): void
    {
        // The film's 22 lines of an opening song over its credits, where no one speaks, listed
        // after the last line of dialogue as some subtitles list a song, so the song starts again
        // at the start of the film as a second disc would.
        $song = [];
        for ($k = 0; $k < 22; $k++) {
            $song[] = [10_000 + $k * 3_900, 13_600 + $k * 3_900, 'Line ' . ($k + 1) . ' of the opening song.'];
        }

        $alignment = (new SpeechAligner())->align(self::filmProfile(), self::cues([...self::film(), ...$song]));

        self::assertCount(1, $alignment->parts);
        self::assertTrue($alignment->parts[0]->movesNothing());
        self::assertSame([], $alignment->removedLines());
    }

    public function testKeepsAnOpeningInPlaceWhereItsRhythmFitsTheNextRunOfLinesBetter(): void
    {
        // An in-sync episode whose opening narration of 27 lines scores a chance peak on the speech
        // 8.5 minutes in, inside the run of lines the rest of the episode lines up with, which
        // placed the opening there and took out the 49 lines between before the opening was held
        // to the ratio of a blip.
        $lines = self::read('Greys Anatomy S10E09.en.srt', 0);
        $profile = (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'Greys Anatomy S10E09.profile.zlib'));

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . '.');
        self::assertCount(1, $alignment->parts);
        self::assertTrue($alignment->parts[0]->coversEveryLine());
        self::assertLessThan(self::TOLERANCE_MS, abs($alignment->parts[0]->offsetMs));
        self::assertSame([], $alignment->removedLines());
    }

    public function testKeepsALineThatRunsOverAJoinOfPiecesASecondApart(): void
    {
        // An in-sync episode whose lines follow one another 80 ms apart, split into two pieces
        // whose shifts lie a second apart. Line 135, 3.84 s long and right where it was, ran 0.9 s
        // past the start of the next piece's first line and was taken out as a line of a scene the
        // video lacks, though no scene of 3.84 s fits in the second the video lacks there.
        $lines = self::read('Coming From America (2024) S01E05.en.srt', 0);
        $profile = (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'Coming From America (2024) S01E05.profile.zlib'));

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . '.');
        self::assertGreaterThan(1, count($alignment->parts));
        self::assertSame([], $alignment->removedLines());
        $at = static fn(int $line): float => ($alignment->partOf($line) ?? self::fail('Line ' . $line . ' was taken out.'))->timeOf($lines[$line - 1][0]);
        self::assertGreaterThan($at(134), $at(135));
        self::assertLessThan($at(136), $at(135));
    }

    public function testGivesEachPieceTheSpeedItsOwnDriftShows(): void
    {
        // A television recording's subtitle timed for 23.976 frames a second against the film at
        // 24, with an ad break of 150 seconds before its 251st and its 601st line, so no speed of
        // the whole file fits the pieces and each piece shows a drift of its own.
        $film = self::film();
        $breaks = [250, 600];
        $lines = [];
        foreach ($film as $i => [$start, $end, $text]) {
            $piece = count(array_filter($breaks, static fn(int $break): bool => $i >= $break));
            $base = $piece === 0 ? 0 : $film[$breaks[$piece - 1]][0];
            $shift = $piece * 150_000 + 3_000;
            $lines[] = [(int) round($base + ($start - $base) * 1.001) + $shift, (int) round($base + ($end - $base) * 1.001) + $shift, $text];
        }

        $alignment = (new SpeechAligner())->align(self::filmProfile(), self::cues($lines));

        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . '.');
        self::assertGreaterThanOrEqual(0.95, self::share($alignment, $lines, array_column($film, 0)));
        foreach ($alignment->parts as $part) {
            self::assertEqualsWithDelta(1 / 1.001, $part->factor, 0.0002);
        }
    }

    public function testFitsADriftAsOneSpeedRatherThanAsPieces(): void
    {
        [$lines, , $profile] = self::broken('drift');

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertCount(1, $alignment->parts);
        self::assertEqualsWithDelta(1 / 1.0015, $alignment->parts[0]->factor, 0.0005);
    }

    public function testTakesOutTheLinesBeforeTheStartOfAVideoOfPartOfTheFilm(): void
    {
        [$lines, $truth, $profile] = self::broken('second_half');
        $before = array_map(static fn(int $i): int => $i + 1, array_keys(array_filter($truth, static fn(?int $start): bool => $start === null)));

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertNotSame([], $before);
        self::assertSame([], array_diff($before, $alignment->removedLines()));
    }

    public function testRefusesASubtitleWhoseWindowsDoNotAgreeOnAShift(): void
    {
        // Every line a minute late and up to 20 seconds either way besides, as a subtitle timed
        // by hand without care, so the whole file has a best shift but no window is sure of one.
        mt_srand(13);
        $scattered = [];
        foreach (self::program() as [$start, $end, $text]) {
            $late = 60_000 + mt_rand(-20_000, 20_000);
            $scattered[] = [$start + $late, $end + $late, $text];
        }
        usort($scattered, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($scattered));

        self::assertSame(SpeechRefusal::NoPiecesAgree, $alignment->refusal);
        self::assertLessThan(SpeechAligner::MIN_SURE_SHARE, $alignment->sureShare);
    }

    public function testRefusesOneShiftThatStandsOutWhereAStretchOfLinesHasAPlaceOfItsOwn(): void
    {
        // An episode's subtitle with an ad break of a minute before each quarter that the video
        // lacks. In its dense dialogue no piece is sure, and the whole file's best shift, right for
        // the last quarter only, stands far above chance, which once lined every line up by it,
        // though the first quarters each have a place of their own a minute or more away.
        $episode = self::read('Greys Anatomy S10E09.en.srt', 0);
        $profile = (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'Greys Anatomy S10E09.profile.zlib'));
        $count = count($episode);
        [$lines] = self::subtitleAds($episode, [intdiv($count, 4), intdiv($count, 2), intdiv($count * 3, 4)], 60_000);

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertTrue($alignment->isRefused(), 'Lined up by ' . ($alignment->parts[0]->offsetMs ?? 0) . ' ms with a ratio of ' . $alignment->ratio . '.');
    }

    public function testRefusesOneShiftThatStandsOutWhereThePiecesPutMostLinesSomewhereElse(): void
    {
        // An episode's subtitle with three ad breaks the video lacks, of 234, 74, and 86 seconds,
        // from the subtitle sync corpus. The whole file's best shift, right for the second stretch
        // only, stands far above chance, which once lined every line up by it, though the one piece
        // the search found puts the lines five minutes from it.
        $alignment = self::fixture('Looney Tunes Cartoons S02 with ad breaks');

        self::assertTrue($alignment->isRefused(), 'Lined up by ' . ($alignment->parts[0]->offsetMs ?? 0) . ' ms.');
    }

    public function testRefusesOneShiftThatStandsOutWhereASureStretchHasAPlaceOfItsOwn(): void
    {
        // Another release's subtitle of an episode, whose lines run up to seven seconds off the
        // speech in steps, from the subtitle sync corpus. The first six minutes are sure of a place
        // 1.7 seconds from the whole file's best shift, which still scores them well above chance
        // on the slope of their own peak, so the shift once lined every line up by it.
        $alignment = self::fixture('Bobs Burgers S08E09');

        self::assertTrue($alignment->isRefused(), 'Lined up by ' . ($alignment->parts[0]->offsetMs ?? 0) . ' ms.');
    }

    public function testFindsThePalSpeedAmongTheSpeedsOfTheFrameRate(): void
    {
        [$lines, , $profile] = self::broken('pal');

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        self::assertContains(SubtitleSpeed::PalToCinema, $alignment->speedsTried);
        self::assertEqualsWithDelta(25 / 24, $alignment->parts[0]->factor, 0.0005);
    }

    /**
     * A person who chose the speeds the check tries gets those and no others, with no change
     * always among them, and a caller that names none gets the aligner's own.
     */
    public function testTriesOnlyTheSpeedsAPersonChose(): void
    {
        [$lines, , $profile] = self::broken('pal');

        $without = (new SpeechAligner())->align($profile, self::cues($lines), [SubtitleSpeed::FilmToCinema]);

        self::assertSame([SubtitleSpeed::None, SubtitleSpeed::FilmToCinema], $without->speedsTried);
        self::assertTrue($without->isRefused() || abs($without->parts[0]->factor - 25 / 24) > 0.0005, 'The PAL speed was not tried, so it was not found.');
        self::assertSame(SpeechAligner::speedsFor(), (new SpeechAligner())->align($profile, self::cues(array_slice($lines, 0, 10)))->speedsTried);
    }

    public function testTakesOutTheLinesOfTheSceneTheVideoLacks(): void
    {
        [$lines, $truth, $profile] = self::broken('cut');
        $scene = array_map(static fn(int $i): int => $i + 1, array_keys(array_filter($truth, static fn(?int $start): bool => $start === null)));

        $alignment = (new SpeechAligner())->align($profile, self::cues($lines));

        $removed = array_intersect($scene, $alignment->removedLines());
        self::assertGreaterThanOrEqual(0.8 * count($scene), count($removed), 'Removed ' . count($removed) . ' of the ' . count($scene) . ' lines of the scene.');
        self::assertGreaterThan(1, count($alignment->parts));
    }

    public function testSplitsTwoDiscsAtTheSecondDiscsFirstLine(): void
    {
        [$lines] = self::broken('two_discs');
        $second = intdiv(count(self::program()), 2);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines));

        self::assertCount(2, $alignment->parts);
        self::assertSame($second + 1, $alignment->parts[1]->firstLine());
    }

    /**
     * The cues that share some time with another cue, which a check whose verdict New Subtitles
     * shows leaves out, as a sign shown over the dialogue. Cues that only touch end to start share
     * no time, and a cue held inside a longer one overlaps it.
     */
    public function testFindsTheCuesThatShareTimeWithAnother(): void
    {
        $cues = self::cues([
            [0, 1_000, 'Hello'],
            [500, 1_500, 'SIGN'],
            [2_000, 3_000, 'There'],
            [3_000, 4_000, 'Now'],
            [5_000, 9_000, 'A long line'],
            [6_000, 7_000, 'Inside it'],
            [10_000, 11_000, 'Alone'],
        ]);

        self::assertSame([0 => true, 1 => true, 4 => true, 5 => true], self::sorted(SpeechAligner::overlapping($cues)));
    }

    /**
     * The lines left out when every spoken line shares time with another: the second of two lines
     * with the same times, a credit over more than two lines, and both of two lines where one is
     * shown over most of the other, but not a line held a moment into the next, not the lines
     * under the credit, and not a line beside a Comment event, which no player shows.
     */
    public function testReadsASubtitleWhoseEveryLineSharesTimeByTheLinesThatStandOut(): void
    {
        $lines = self::cues([
            [0, 60_000, 'A credit over the rest'],
            [1_000, 2_000, 'Hello'],
            [1_000, 2_000, 'Hola'],
            [2_000, 3_200, 'Held a moment into the next'],
            [3_000, 4_000, 'Next'],
            [5_000, 7_000, 'A line'],
            [5_200, 6_900, 'SIGN over most of it'],
            [8_000, 9_000, 'Beside a comment'],
            [8_000, 9_000, 'The comment'],
        ])->cues;
        $lines = [...array_slice($lines, 0, 8), $lines[8]->asComment()];

        self::assertSame([0 => true, 2 => true, 5 => true, 6 => true], self::sorted(SpeechAligner::sharingTimeWithAll(new CueList($lines))));
    }

    /**
     * @param array<int, true> $positions
     * @return array<int, true>
     */
    private static function sorted(array $positions): array
    {
        ksort($positions);

        return $positions;
    }

    public function testLeavesOutTheCuesOfAnAssDrawing(): void
    {
        $lines = self::program();
        $drawn = $lines;
        foreach ($lines as [$start, $end]) {
            $drawn[] = [$start, $end, 'm -6 0 b -6 -3 -3 -6 0 -6 b 3 -6 6 -3 6 0'];
        }
        usort($drawn, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($drawn));

        self::assertSame(count($lines), $alignment->spokenLines);
        self::assertCount(1, $alignment->parts);
    }

    public function testLeavesOutTheSignsAndKaraokeOfAnAssFile(): void
    {
        $lines = self::program();
        $effects = $lines;
        foreach ($lines as $i => [$start, $end]) {
            $effects[] = [$start + 30_000, $end + 30_000, $i % 2 === 0 ? '{\pos(320,40)}A sign ' . $i : '{\k40}Sing {\k40}along ' . $i];
        }
        usort($effects, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($effects));

        self::assertSame(count($lines), $alignment->spokenLines);
        self::assertCount(1, $alignment->parts);
    }

    /**
     * An ASS subtitle lists its typeset signs after its dialogue, and its last line in the file
     * can start after the video ends, as a chapter note does. The search takes that line out, and
     * every sign listed after it went with it, so Keep Every Line placed each sign after the line
     * before it in the file, minutes from where it was shown (guest 1214, 2026-12-12: a sign of
     * S03E14 at 2:21 written at 22:43). A sign now takes the part of the spoken line nearest it in
     * time, so an in-sync subtitle's signs are all covered and stay where they are.
     */
    public function testASignListedAfterTheDialogueTakesThePartOfTheSpokenLineNearestItInTime(): void
    {
        $lines = self::program();
        $end = intdiv(strlen(self::profile()), 100) * 1_000;
        $lines[] = [$end + 5_000, $end + 7_000, 'A chapter note past the end'];
        $last = $lines[count($lines) - 2][1];
        for ($at = 15_000, $sign = 1; $at < $last; $at += 30_000, $sign++) {
            $lines[] = [$at, $at + 4_000, '{\pos(320,40)}Sign ' . $sign];
        }

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines), null, true, SpeechAligner::VERDICT_UNCHANGED_MS);

        self::assertCount(1, $alignment->parts);
        self::assertTrue($alignment->parts[0]->movesNothing());
        self::assertSame([count(self::program()) + 1], $alignment->removedLines(), 'only the line past the end is taken out');
    }

    /**
     * An ASS Comment event is shown by no player, so it is no spoken line: one past the end of the
     * video, such as the OP, ED, and TS chapter markers of the lab's anime, moves with the spoken line
     * nearest it rather than being taken out and placed after another line.
     */
    public function testAnAssCommentEventIsNoSpokenLine(): void
    {
        $lines = self::program();
        $end = intdiv(strlen(self::profile()), 100) * 1_000;
        $cues = self::cues($lines)->cues;
        $cues[] = (new CueFactory(new CueAnalyzer()))->create(count($cues), $end + 1_000, $end + 3_000, 'ED')->asComment();

        $alignment = (new SpeechAligner())->align(self::profile(), new CueList($cues), null, true, SpeechAligner::VERDICT_UNCHANGED_MS);

        self::assertSame(count($lines), $alignment->spokenLines);
        self::assertSame([], $alignment->removedLines());
    }

    /**
     * Subtitles in which every spoken line shares time with another line, each as the program's
     * lines and the truth of each line's start, or null for a line that has none.
     *
     * @return iterable<string, array{list<array{int, int, string}>, list<int|null>, bool}>
     */
    public static function linesThatAllShareTime(): iterable
    {
        $program = self::program();
        $starts = array_map(static fn(array $line): int => $line[0], $program);

        $twins = [];
        foreach ($program as $line) {
            array_push($twins, $line, [$line[0], $line[1], 'EN ' . $line[2]]);
        }
        yield 'two languages, each line twice with the same times' => [$twins, array_merge(...array_map(static fn(int $s): array => [$s, $s], $starts)), false];

        $commented = [];
        foreach ($program as $line) {
            array_push($commented, $line, [$line[0], $line[1], 'Original ' . $line[2]]);
        }
        yield 'each line beside a Comment event with the same times' => [$commented, array_merge(...array_map(static fn(int $s): array => [$s, $s], $starts)), true];

        $end = intdiv(strlen(self::profile()), 100) * 1_000;
        yield 'a credit shown over the whole video' => [[[0, $end, 'Subtitles by the fan group'], ...$program], [null, ...$starts], false];

        foreach ([40 => 'a frame', 300 => 'a third of a second'] as $overlap => $name) {
            $rolling = [];
            foreach ($program as $i => [$start, $end, $text]) {
                $next = $program[$i + 1][0] ?? null;
                $rolling[] = [$start, $next !== null && $next - $end < 1_000 ? max($end, $next + $overlap) : $end, $text];
            }
            yield "each line held {$name} into the next" => [$rolling, $starts, false];
        }
    }

    /**
     * A subtitle whose every spoken line shares time with another is no subtitle of signs beside
     * the dialogue: a subtitle in two languages shows each line twice, a fansub keeps the original
     * line as a Comment event with the same times, a credit stays on screen over the whole video,
     * and a broadcast or a rolling caption holds each line a little into the next. Lining up only
     * the lines that overlap no other left none of them, so Sync to Audio refused every such
     * subtitle as one of "0 spoken lines", at every shift. Such a subtitle is lined up by the
     * lines that stand out from the rest in time: each line once, without the line over them all,
     * and without the overlap a line holds into the next.
     *
     * @param list<array{int, int, string}> $lines
     * @param list<int|null> $truth
     */
    #[DataProvider('linesThatAllShareTime')]
    public function testLinesUpASubtitleWhoseEverySpokenLineSharesTimeWithAnother(array $lines, array $truth, bool $twinsAreComments): void
    {
        foreach ([0, 2_000, -1_000] as $shift) {
            $moved = array_map(static fn(array $line): array => [$line[0] + $shift, $line[1] + $shift, $line[2]], $lines);
            $cues = self::cues($moved)->cues;
            if ($twinsAreComments) {
                foreach ($cues as $position => $cue) {
                    $cues[$position] = $position % 2 === 1 ? $cue->asComment() : $cue;
                }
            }

            $alignment = (new SpeechAligner())->align(self::profile(), new CueList($cues), null, true, SpeechAligner::VERDICT_UNCHANGED_MS);

            self::assertFalse($alignment->isRefused(), "Shift {$shift}: refused as " . $alignment->refusal?->value . ' with ' . $alignment->spokenLines . ' spoken lines.');
            self::assertSame([], $alignment->removedLines(), "Shift {$shift}: no line is taken out.");
            if ($shift === 0) {
                self::assertCount(1, $alignment->parts);
                self::assertTrue($alignment->parts[0]->movesNothing(), 'An in-sync subtitle is left as it is.');
            }
            self::assertGreaterThanOrEqual(0.95, self::share($alignment, $moved, $truth), "Shift {$shift}");
        }
    }

    /**
     * The three films listed second, first, third, with the second 30 seconds late: the answer
     * moves the second film's lines back, so every line of the first film, listed after them,
     * starts before them, which is far more than 1% of the lines. Such an answer is refused,
     * though here it would be right, because over the subtitles a sync meets an answer whose
     * parts cross that much is more often wrong than right, and a wrong one can leave a subtitle
     * that was nearly in sync far worse than it was.
     */
    public function testRefusesAnAnswerWhosePartsCrossOverMoreThanOnePercentOfTheLines(): void
    {
        [$first, $second, $third] = self::films();
        $lines = [...array_map(static fn(array $line): array => [$line[0] + 30_000, $line[1] + 30_000, $line[2]], $second), ...$first, ...$third];

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines));

        self::assertSame(SpeechRefusal::PartsCross, $alignment->refusal);
        self::assertSame([], $alignment->parts);
        self::assertSame(count($first), $alignment->crossingLines, 'Every line of the first film starts before the lines of the second film listed above it.');
        self::assertGreaterThan(SpeechAligner::MAX_CROSSING_SHARE * count($lines), $alignment->crossingLines);
        self::assertNull($alignment->change());
    }

    public function testRefusesASubtitleWithTooFewSpokenLines(): void
    {
        $lines = self::read('Sintel (2010).en.srt', 0);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines));

        self::assertSame(SpeechRefusal::TooFewLines, $alignment->refusal);
        self::assertLessThan(SpeechAligner::MIN_SPOKEN_LINES, $alignment->spokenLines);
        self::assertSame([], $alignment->parts);
    }

    public function testLinesUpTheFirstOfTwoDiscsWhenItsShiftIsClearlyBest(): void
    {
        $duration = strlen(self::profile()) * 10;
        $truth = array_values(array_filter(self::program(), static fn(array $line): bool => $line[0] < 0.45 * $duration));
        $lines = array_map(static fn(array $line): array => [$line[0] + 7_300, $line[1] + 7_300, $line[2]], $truth);

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($lines));

        self::assertLessThan(SpeechAligner::MIN_COVERAGE, $alignment->coverage);
        self::assertFalse($alignment->isRefused(), 'Refused: ' . $alignment->refusal?->value . ', ratio ' . $alignment->ratio . '.');
        self::assertGreaterThanOrEqual(0.95, self::share($alignment, $lines, array_column($truth, 0)));
    }

    public function testRefusesAPartOfTheVideoWhoseShiftIsNotClearlyBest(): void
    {
        $duration = strlen(self::profile()) * 10;
        $other = [];
        foreach (array_reverse(self::program()) as [$start, $end, $text]) {
            if ($duration - $end - 40_000 < 0.45 * $duration) {
                $other[] = [$duration - $end - 40_000, $duration - $start - 40_000, $text];
            }
        }

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($other));

        self::assertSame(SpeechRefusal::CoversTooLittle, $alignment->refusal);
        self::assertLessThan(SpeechAligner::PART_RATIO, $alignment->ratio);
        self::assertSame(SpeechAligner::PART_RATIO, $alignment->requiredRatio);
    }

    public function testRefusesASubtitleThatSpansTooLittleOfTheVideoBeforeAnySearch(): void
    {
        // The program followed by five times its length of silence, so its subtitle spans a sixth.
        $profile = self::profile() . str_repeat(chr(200), 5 * strlen(self::profile()));

        $alignment = (new SpeechAligner())->align($profile, self::cues(self::program()));

        self::assertSame(SpeechRefusal::CoversTooLittle, $alignment->refusal);
        self::assertLessThan(SpeechAligner::MIN_PART_COVERAGE, $alignment->coverage);
        self::assertSame(0.0, $alignment->ratio);
    }

    public function testRefusesAnotherFilmsSubtitleAsNotClearlyBest(): void
    {
        $duration = strlen(self::profile()) * 10;
        $other = [];
        foreach (array_reverse(self::program()) as [$start, $end, $text]) {
            $other[] = [$duration - $end - 40_000, $duration - $start - 40_000, $text];
        }

        $alignment = (new SpeechAligner())->align(self::profile(), self::cues($other));

        self::assertContains($alignment->refusal, [SpeechRefusal::NotClearlyBest, SpeechRefusal::NoPiecesAgree]);
        self::assertLessThan($alignment->requiredRatio, $alignment->ratio);
    }

    public function testTheCallerRefusesAVideoWithOnlyADub(): void
    {
        $alignment = SpeechAlignment::dubOnly(12);

        self::assertSame(SpeechRefusal::DubOnly, $alignment->refusal);
        self::assertSame([], $alignment->removedLines());
        self::assertNull($alignment->partOf(4));
    }

    public function testATwoHourFilmStaysUnderFortyMegabytes(): void
    {
        $once = self::profile();
        $length = strlen($once) * 10;
        $profile = str_repeat($once, 4);
        $lines = [];
        for ($copy = 0; $copy < 4; $copy++) {
            foreach (self::program() as [$start, $end, $text]) {
                $lines[] = [$start + $copy * $length + 7_300, $end + $copy * $length + 7_300, $text];
            }
        }
        $cues = self::cues($lines);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $alignment = (new SpeechAligner())->align($profile, $cues);

        self::assertFalse($alignment->isRefused());
        self::assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * One broken case: its lines, each line's truth or null for a line the video does not hold,
     * the profile it is aligned against, and the frame rate.
     *
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function broken(string $kind): array
    {
        $program = self::program();
        $profile = self::profile();
        $count = count($program);
        $starts = array_column($program, 0);
        $moved = static fn(callable $at): array => [array_map(static fn(array $line): array => [(int) round(Cast::toFloat($at($line[0]))), (int) round(Cast::toFloat($at($line[1]))), $line[2]], $program), $starts, $profile];

        return match ($kind) {
            'in_sync' => [$program, $starts, $profile],
            'later_7s' => $moved(static fn(int $ms): int => $ms + 7_300),
            'earlier_45s' => self::withoutNegative($moved(static fn(int $ms): int => $ms - 45_000)),
            'later_183s' => $moved(static fn(int $ms): int => $ms + 183_000),
            'pal' => $moved(static fn(int $ms): float => $ms * 24 / 25 + 2_000),
            'drift' => $moved(static fn(int $ms): float => $ms * 1.0015 + 1_500),
            'cut' => self::cut($program),
            'recut' => self::recut($program),
            'subtitle_ads' => self::subtitleAds($program, [intdiv($count, 3), intdiv(2 * $count, 3)], 90_000),
            'video_ads' => self::videoAds($program, $profile, [intdiv($count, 3), intdiv(2 * $count, 3)], 90_000),
            'two_discs' => self::twoDiscs($program),
            'second_half' => self::secondHalf($program, $profile),
            'signs_last' => self::signsLast($program),
            default => self::fail('No break is named ' . $kind . '.'),
        };
    }

    /**
     * The subtitle of a release with a 90-second scene the video lacks, at 40% of its lines: the
     * scene's lines, timed as the lines of the 90 seconds that start ten minutes later, have no
     * truth, and every later line starts 90 seconds late.
     *
     * @param list<array{int, int, string}> $program
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function cut(array $program): array
    {
        $at = $program[intdiv(count($program) * 2, 5)][0];
        $lines = [];
        $truth = [];
        foreach ($program as $line) {
            if ($line[0] < $at) {
                $lines[] = $line;
                $truth[] = $line[0];
            }
        }
        foreach ($program as [$start, $end, $text]) {
            if ($start >= $at + 600_000 && $start < $at + 600_000 + 90_000) {
                $lines[] = [$start - 600_000, $end - 600_000, $text];
                $truth[] = null;
            }
        }
        foreach ($program as [$start, $end, $text]) {
            if ($start >= $at) {
                $lines[] = [$start + 90_000, $end + 90_000, $text];
                $truth[] = $start;
            }
        }

        return [$lines, $truth, self::profile()];
    }

    /**
     * The subtitle of a release without a 60-second scene the video holds, at 60% of its lines:
     * the scene's lines are gone, and every later line starts 60 seconds early.
     *
     * @param list<array{int, int, string}> $program
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function recut(array $program): array
    {
        $at = $program[intdiv(count($program) * 3, 5)][0];
        $lines = [];
        $truth = [];
        foreach ($program as [$start, $end, $text]) {
            if ($start >= $at && $start < $at + 60_000) {
                continue;
            }
            $back = $start >= $at + 60_000 ? 60_000 : 0;
            $lines[] = [$start - $back, $end - $back, $text];
            $truth[] = $start;
        }

        return [$lines, $truth, self::profile()];
    }

    /**
     * The subtitle of a television recording, with an ad break of `$length` milliseconds before
     * each line of `$at` that the video lacks.
     *
     * @param list<array{int, int, string}> $program
     * @param list<int> $at
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function subtitleAds(array $program, array $at, int $length): array
    {
        $lines = [];
        foreach ($program as $i => [$start, $end, $text]) {
            $added = $length * count(array_filter($at, static fn(int $break): bool => $i >= $break));
            $lines[] = [$start + $added, $end + $added, $text];
        }

        return [$lines, array_column($program, 0), self::profile()];
    }

    /**
     * A video with an ad break of `$length` milliseconds before each line of `$at` that the
     * subtitle lacks: the profile gets that much of the program's own speech from far away
     * inserted there, which sounds like speech to the aligner, and the truth of every later line
     * moves on by it.
     *
     * @param list<array{int, int, string}> $program
     * @param list<int> $at
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function videoAds(array $program, string $profile, array $at, int $length): array
    {
        $frames = intdiv($length, 10);
        $spliced = '';
        $from = 0;
        foreach ($at as $k => $line) {
            $cut = intdiv(($program[$line][0] + $program[$line - 1][1]) >> 1, 10);
            $spliced .= substr($profile, $from, $cut - $from);
            $donor = ($cut + intdiv(strlen($profile), 2) + $k * 37_000) % (strlen($profile) - $frames);
            $spliced .= substr($profile, $donor, $frames);
            $from = $cut;
        }
        $spliced .= substr($profile, $from);
        $truth = [];
        foreach ($program as $i => [$start]) {
            $truth[] = $start + $length * count(array_filter($at, static fn(int $break): bool => $i >= $break));
        }

        return [$program, $truth, $spliced];
    }

    /**
     * The whole subtitle against the second half of the program, from a cut 45% of the way in,
     * as when a film comes in two files and each has the whole film's subtitle. The lines before
     * the cut have no truth, because the video lacks them.
     *
     * @param list<array{int, int, string}> $program
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function secondHalf(array $program, string $profile): array
    {
        $cutFrames = (int) (0.45 * strlen($profile));
        $cutMs = $cutFrames * 10;
        $truth = array_map(static fn(array $line): ?int => $line[0] >= $cutMs ? $line[0] - $cutMs : null, $program);

        return [$program, $truth, substr($profile, $cutFrames)];
    }

    /**
     * The program moved 7.3 seconds later, with a sign every half minute listed after the last
     * line of dialogue, as a subtitle with a second layer for its signs lists them. The signs
     * have no truth, because no one speaks them.
     *
     * @param list<array{int, int, string}> $program
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function signsLast(array $program): array
    {
        $lines = array_map(static fn(array $line): array => [$line[0] + 7_300, $line[1] + 7_300, $line[2]], $program);
        $truth = array_column($program, 0);
        $last = $program[count($program) - 1][1];
        for ($at = 15_000, $sign = 1; $at < $last; $at += 30_000, $sign++) {
            $lines[] = [$at, $at + 4_000, 'Sign ' . $sign];
            $truth[] = null;
        }

        return [$lines, $truth, self::profile()];
    }

    /**
     * Two discs' subtitles in one file: the second half of the lines starts again five seconds
     * into the second disc.
     *
     * @param list<array{int, int, string}> $program
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function twoDiscs(array $program): array
    {
        $half = intdiv(count($program), 2);
        $back = $program[$half][0] - 5_000;
        $lines = [];
        foreach ($program as $i => [$start, $end, $text]) {
            $lines[] = $i < $half ? [$start, $end, $text] : [$start - $back, $end - $back, $text];
        }

        return [$lines, array_column($program, 0), self::profile()];
    }

    /**
     * A case without the lines a shift moved before zero, which no subtitle holds.
     *
     * @param array{list<array{int, int, string}>, list<int|null>, string} $case
     * @return array{list<array{int, int, string}>, list<int|null>, string}
     */
    private static function withoutNegative(array $case): array
    {
        [$lines, $truth, $profile] = $case;
        $keptLines = [];
        $keptTruth = [];
        foreach ($lines as $i => $line) {
            if ($line[0] >= 0) {
                $keptLines[] = $line;
                $keptTruth[] = $truth[$i];
            }
        }

        return [$keptLines, $keptTruth, $profile];
    }

    /**
     * The share of the lines that have a truth whose start the alignment puts within
     * {@see TOLERANCE_MS} of it. A line the alignment takes out counts as wrong.
     *
     * @param list<array{int, int, string}> $lines
     * @param list<int|null> $truth
     */
    private static function share(SpeechAlignment $alignment, array $lines, array $truth): float
    {
        $scored = 0;
        $right = 0;
        foreach ($lines as $i => [$start]) {
            if ($truth[$i] === null) {
                continue;
            }
            $scored++;
            $part = $alignment->partOf($i + 1);
            $right += $part !== null && abs($part->timeOf($start) - $truth[$i]) <= self::TOLERANCE_MS ? 1 : 0;
        }

        return $scored === 0 ? 0.0 : $right / $scored;
    }

    /** The alignment of a fixture's subtitle with its own profile, as the corpus case it comes from. */
    private static function fixture(string $name): SpeechAlignment
    {
        $profile = (string) gzuncompress((string) file_get_contents(self::FIXTURES . $name . '.profile.zlib'));

        return (new SpeechAligner())->align($profile, self::cues(self::read($name . '.en.srt', 0)));
    }

    /**
     * @param list<array{int, int, string}> $lines
     */
    private static function cues(array $lines): CueList
    {
        $factory = new CueFactory(new CueAnalyzer());
        $cues = [];
        foreach ($lines as $i => [$start, $end, $text]) {
            $cues[] = $factory->create($i, $start, $end, $text);
        }

        return new CueList($cues);
    }

    /**
     * The lines of Night of the Living Dead, which are in sync with {@see filmProfile()}.
     *
     * @return list<array{int, int, string}>
     */
    private static function film(): array
    {
        return self::$film ??= self::read('Night of the Living Dead (1968).en.srt', 0);
    }

    private static function filmProfile(): string
    {
        return self::$filmProfile ??= (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'Night of the Living Dead (1968).profile.zlib'));
    }

    private static function profile(): string
    {
        return self::$profile ??= (string) gzuncompress((string) file_get_contents(self::FIXTURES . 'program.profile.zlib'));
    }

    /**
     * Each film's subtitle, placed where the film starts in the program.
     *
     * @return list<list<array{int, int, string}>>
     */
    private static function films(): array
    {
        return array_map(static fn(array $film): array => self::read($film[0], $film[1]), self::FILMS);
    }

    /**
     * The three films' subtitles, each placed where its film starts in the program.
     *
     * @return list<array{int, int, string}>
     */
    private static function program(): array
    {
        if (self::$program === null) {
            $lines = [];
            foreach (self::FILMS as [$file, $at]) {
                array_push($lines, ...self::read($file, $at));
            }
            self::$program = $lines;
        }

        return self::$program;
    }

    /**
     * A SubRip fixture's cues as start, end, and text, moved by `$at` milliseconds.
     *
     * @return list<array{int, int, string}>
     */
    private static function read(string $file, int $at): array
    {
        $raw = str_replace("\r", '', (string) file_get_contents(self::FIXTURES . $file));
        $lines = [];
        foreach (preg_split('/\n\s*\n/', trim($raw)) ?: [] as $block) {
            $rows = explode("\n", trim($block));
            if (count($rows) < 3 || preg_match('/(\d+):(\d\d):(\d\d)[,.](\d{3})\s*-->\s*(\d+):(\d\d):(\d\d)[,.](\d{3})/', $rows[1], $m) !== 1) {
                continue;
            }
            $start = (((int) $m[1] * 60 + (int) $m[2]) * 60 + (int) $m[3]) * 1000 + (int) $m[4];
            $end = (((int) $m[5] * 60 + (int) $m[6]) * 60 + (int) $m[7]) * 1000 + (int) $m[8];
            $lines[] = [$start + $at, $end + $at, implode("\n", array_slice($rows, 2))];
        }

        return $lines;
    }
}
