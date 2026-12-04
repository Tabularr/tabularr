<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use PHPUnit\Framework\TestCase;
use SubcleanerScoring;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/subcleaner-scoring.php';

/**
 * The feedback loop for editing the subtitle ad profile.
 *
 * `tools/subcleaner-score.php` exists so a regex edit can be checked against a line
 * before it reaches a library. A report that named the wrong pattern, or that disagreed
 * with the run it claims to predict, would send the edit the wrong way, so the verdict
 * comes from the app's own scorer and the attribution is checked against it.
 */
final class SubcleanerScoringTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CROATIAN_CUE = 'Gdje su titlovi za ovaj film?';
    private const string CROATIAN_AD = 'Još titlova na titlovi.com';

    public function testAnAdIsDeletedAndThePatternIsNamed(): void
    {
        $line = $this->judgeOne(self::CROATIAN_AD);

        self::assertSame('DELETE', $line['verdict']);
        self::assertSame(5, $line['score']);
        self::assertSame(['titlovi.com'], array_keys($line['attribution']['PURGE_REGEX']));
        self::assertContains('PURGE_REGEX_WEBSITES.Regex1', $line['attribution']['PURGE_REGEX']['titlovi.com']);
    }

    public function testOrdinaryDialogueIsLeftAlone(): void
    {
        $line = $this->judgeOne('Wait for me by the door.');

        self::assertSame('ok', $line['verdict']);
        self::assertSame(-1, $line['score'], 'a cue that matches nothing scores -1');
        self::assertSame([], $line['attribution']['PURGE_REGEX']);
        self::assertSame([], $line['attribution']['WARNING_REGEX']);
    }

    /**
     * The attribution is this tool's own reading of the patterns and the score is the
     * app's. A report that showed one while the run did the other would be worse than no
     * report, so every cue carries the comparison.
     */
    public function testTheAttributionAgreesWithTheScoreItExplains(): void
    {
        $cues = [
            self::CROATIAN_CUE,
            'Wait for me by the door.',
            'El editor, el corrector y el transcritor discuten.',
            'Support us and become a VIP member',
            'Viki, gyere ide!',
            'Tu veux un chamallow grille?',
        ];

        foreach ($cues as $cue) {
            self::assertNull($this->judgeOne($cue)['disagreement'], $cue);
        }
    }

    /** The opening grace is one free point, and it shows up in the comparison too. */
    public function testTheOpeningGraceIsCountedInBothHalves(): void
    {
        $report = $this->scoring()->judge(
            [['text' => 'Visit www.example.com', 'start' => 0.5, 'end' => 3.0]],
            'srt',
            new SubtitleCleaningOptions(),
        );

        self::assertSame(3, $report[0]['score'], 'two URL signals plus the opening grace');
        self::assertSame('DELETE', $report[0]['verdict']);
        self::assertNull($report[0]['disagreement']);
    }

    /**
     * A hand-edited profile is what the tool is for, so it reads the file it is given and
     * nothing else.
     */
    public function testAProfileGivenOnTheCommandLineIsTheOneScored(): void
    {
        $profile = $this->createTemporaryDirectory('subscore') . '/edited.php';
        file_put_contents(
            $profile,
            "<?php\n\nreturn ['WHITELIST_REGEX' => [], 'ALWAYS_WARN_REGEX' => [], 'WARNING_REGEX' => [], 'PURGE_REGEX' => ['regex1' => '/marzipan/ui']];\n",
        );

        $scoring = SubcleanerScoring::fromProfile($profile);
        $report = $scoring->judge(
            [
                ['text' => 'Pass the marzipan.', 'start' => 10.0, 'end' => 12.0],
                ['text' => self::CROATIAN_CUE, 'start' => 100.0, 'end' => 102.0],
            ],
            'srt',
            new SubtitleCleaningOptions(),
        );

        self::assertSame('DELETE', $report[0]['verdict']);
        self::assertSame('ok', $report[1]['verdict'], 'the shipped profile is not consulted');
        self::assertSame(['PURGE_REGEX' => 1, 'WARNING_REGEX' => 0, 'ALWAYS_WARN_REGEX' => 0, 'WHITELIST_REGEX' => 0], $scoring->patternCounts());
    }

    /**
     * `META` is settings rather than patterns, and its `language_codes` is blank. Read
     * as a pattern it is an empty regex, which matches every line in the file.
     */
    public function testTheMetaSectionIsNotScoredAsAPattern(): void
    {
        self::assertSame(
            ['PURGE_REGEX', 'WARNING_REGEX', 'ALWAYS_WARN_REGEX', 'WHITELIST_REGEX'],
            array_keys($this->scoring()->patternCounts()),
        );
        self::assertSame([], $this->judgeOne('Wait for me by the door.')['attribution']['WHITELIST_REGEX']);
    }

    public function testAMissingProfileIsRefusedRatherThanScoredAsEmpty(): void
    {
        $this->expectException(\RuntimeException::class);

        SubcleanerScoring::fromProfile($this->createTemporaryDirectory('subscore') . '/absent.php');
    }

    /** A real subtitle is read with the app's own reader and parser, timings and all. */
    public function testARealSubtitleIsReadIntoCues(): void
    {
        $path = $this->createTemporaryDirectory('subscore') . '/Film.hr.srt';
        file_put_contents(
            $path,
            "1\r\n00:00:01,000 --> 00:00:04,000\r\n" . self::CROATIAN_CUE . "\r\n\r\n"
            . "2\r\n00:00:04,500 --> 00:00:06,000\r\nNemam pojma.\r\n",
        );

        $cues = SubcleanerScoring::readSubtitle($path);

        self::assertCount(2, $cues);
        self::assertSame(self::CROATIAN_CUE, $cues[0]['text']);
        self::assertSame(1.0, $cues[0]['start']);
        self::assertSame(4.5, $cues[1]['start']);
    }

    /**
     * A folder is walked with its subfolders, and only the files the parser has a reader for
     * are scored. A macOS `._` file carries a subtitle's name but holds no subtitle.
     */
    public function testAFolderListsTheSubtitlesTheCleanerReads(): void
    {
        $folder = $this->createTemporaryDirectory('subscore');
        mkdir($folder . '/Season 1');
        foreach (['b.srt', 'a.ass', 'Season 1/c.vtt', 'Season 1/D.SRT', '._b.srt', 'e.smi', 'srt'] as $name) {
            file_put_contents($folder . '/' . $name, '');
        }

        $found = SubcleanerScoring::subtitlesIn($folder);

        self::assertSame(['Season 1/D.SRT', 'Season 1/c.vtt', 'a.ass', 'b.srt'], self::relativeTo($folder, $found['subtitles']));
        self::assertSame(['._b.srt', 'e.smi', 'srt'], self::relativeTo($folder, $found['skipped']));
    }

    public function testAMissingFolderIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        SubcleanerScoring::subtitlesIn($this->createTemporaryDirectory('subscore') . '/absent');
    }

    /**
     * A folder report prints what the cleaner acts on, and `--edges` adds the first and last
     * cues of each file, where an ad the patterns miss usually sits.
     */
    public function testTheReportShowsWhatTheCleanerActsOnAndTheEdgesAskedFor(): void
    {
        $report = array_map(
            static fn(string $verdict, int $number): array => ['number' => $number, 'verdict' => $verdict],
            ['ok', 'ok', 'warn', 'ok', 'ok', 'DELETE', 'ok'],
            range(1, 7),
        );
        $numbers = static fn(array $shown): array => array_column($shown, 'number');

        self::assertSame([3, 6], $numbers(SubcleanerScoring::shown($report, false, 0)));
        self::assertSame([1, 3, 6, 7], $numbers(SubcleanerScoring::shown($report, false, 1)));
        self::assertSame([1, 2, 3, 6, 7], $numbers(SubcleanerScoring::shown($report, false, 2)));
        self::assertSame(range(1, 7), $numbers(SubcleanerScoring::shown($report, true, 0)));
        self::assertSame(range(1, 7), $numbers(SubcleanerScoring::shown($report, false, 10)));
    }

    /** The header tells the user whether the gate would let the file through at all. */
    public function testTheLanguageTheGateWouldReadIsAvailableToTheReport(): void
    {
        self::assertSame('HR', SubcleanerScoring::languageOf('Film.hr.srt'));
        self::assertSame('Croatian', SubcleanerScoring::languageName('HR'));
        self::assertNull(SubcleanerScoring::languageOf('Film.srt'));
    }

    /**
     * One cue, judged alone against the shipped profile, which is what a cue given on the
     * command line gets.
     *
     * @return array{
     *     number: int,
     *     text: string,
     *     start: float,
     *     score: int,
     *     verdict: string,
     *     attribution: array<string, array<string, list<string>>>,
     *     disagreement: string|null,
     * }
     */
    private function judgeOne(string $cue): array
    {
        return $this->scoring()->judge(
            [['text' => $cue, 'start' => 10.0, 'end' => 12.0]],
            'srt',
            new SubtitleCleaningOptions(),
        )[0];
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function relativeTo(string $folder, array $paths): array
    {
        $relative = [];
        foreach ($paths as $path) {
            $relative[] = str_replace('\\', '/', substr($path, strlen($folder) + 1));
        }

        return $relative;
    }

    private function scoring(): SubcleanerScoring
    {
        return SubcleanerScoring::fromProfile(
            dirname(__DIR__, 3) . '/' . SubtitleRegexProfile::SHIPPED,
        );
    }
}
