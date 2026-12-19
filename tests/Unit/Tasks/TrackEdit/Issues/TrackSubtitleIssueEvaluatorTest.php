<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Issues;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisFactory;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueCode;
use App\Tasks\TrackEdit\Issues\TrackIssueConfidence;
use App\Tasks\TrackEdit\Issues\TrackMetadataIssueEvaluator;
use App\Tasks\TrackEdit\Issues\TrackOutputProjection;
use App\Tasks\TrackEdit\Issues\TrackSelectionGroups;
use App\Tasks\TrackEdit\Issues\TrackSubtitleIssueEvaluator;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins content evidence, one-to-one dialogue coverage, pending tags and unavailable segmentation. */
final class TrackSubtitleIssueEvaluatorTest extends TestCase
{
    private function checker(): LanguageTagChecker
    {
        return new LanguageTagChecker(new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()), new LanguageUtils());
    }

    private function track(int $order, bool $forced = false, string $language = 'en', StreamKind $kind = StreamKind::Text): TrackSnapshot
    {
        return TrackSnapshotFactory::create(
            (string) $order,
            $kind,
            $order,
            $order,
            $language,
            $language,
            '',
            'SRT',
            null,
            '',
            '',
            ['forced' => TrackFlagState::fromNullable($forced), 'enabled' => TrackFlagState::KnownTrue],
            duration: $kind === StreamKind::Video ? 120.0 : null,
        );
    }

    /** @param list<Cue> $cues */
    private function analysis(int $order, array $cues, string $format = 'srt', string $contents = ''): EmbeddedSubtitleAnalysis
    {
        return (new EmbeddedSubtitleAnalysisFactory($this->checker()))->create('text:uid:' . $order, $format, new CueList($cues), $contents, true);
    }

    private function cue(int $index, int $shift = 0, string $text = ''): Cue
    {
        $text = $text === '' ? 'Dialogue number ' . $index : $text;
        return new Cue($index, $index * 1000 + $shift, $index * 1000 + 700 + $shift, $text, $text, false, false, false);
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<EmbeddedSubtitleAnalysis> $analysisResults
     * @return list<TrackIssue>
     */
    private function evaluate(array $tracks, array $analysisResults): array
    {
        $languages = new TrackLanguageNormalizer(new LanguageUtils());
        $roles = new TrackRoleDetector();
        $groups = new TrackSelectionGroups($languages, $roles);
        $metadata = new TrackMetadataIssueEvaluator($groups, $roles, $languages, new LanguageUtils());
        $map = [];
        foreach ($analysisResults as $analysis) {
            $map[$analysis->trackKey] = $analysis;
        }
        return (new TrackSubtitleIssueEvaluator($groups, $roles, $metadata, $this->checker(), new LanguageUtils()))
            ->evaluate(new TrackOutputProjection(new TrackFileSnapshot(1, '/movie.mkv', 'mkv', 'en', $tracks), $tracks), $map);
    }

    /** @return iterable<string,array{int,int,int}> */
    public static function coverage(): iterable
    {
        yield 'ninety percent' => [90, 500, 1];
        yield 'below coverage' => [89, 0, 0];
        yield 'beyond timing tolerance' => [100, 501, 0];
        yield 'half dialogue' => [50, 0, 0];
    }

    #[DataProvider('coverage')]
    public function testForcedDialogueNeedsMatchingTextAndTiming(int $count, int $shift, int $expected): void
    {
        $reference = array_map($this->cue(...), range(1, 100));
        $subject = array_map(fn(int $index): Cue => $this->cue($index, $shift), range(1, $count));
        $issues = $this->evaluate([$this->track(2, true), $this->track(3)], [$this->analysis(2, $subject), $this->analysis(3, $reference)]);
        $strong = array_values(array_filter($issues, static fn(TrackIssue $issue): bool => $issue->code === TrackIssueCode::ForcedFullDialogue));
        self::assertCount($expected, $strong);
        if ($expected) {
            self::assertSame(90, $strong[0]->evidence->facts['matched_dialogue_cues']);
        }
    }

    public function testRepeatedLinesCannotReuseOneSubjectCue(): void
    {
        $reference = array_fill(0, 100, $this->cue(1, text: 'Again'));
        $subject = [$this->cue(1, text: 'Again'), ...array_map($this->cue(...), range(3, 100))];
        self::assertSame([], $this->evaluate([$this->track(2, true), $this->track(3)], [$this->analysis(2, $subject), $this->analysis(3, $reference)]));
    }

    public function testRegionalLanguageAndMixedTextDoNotCompare(): void
    {
        $cues = array_map($this->cue(...), range(1, 100));
        $issues = $this->evaluate([$this->track(2, true, 'en-GB'), $this->track(3, language: 'en-US')], [$this->analysis(2, $cues), $this->analysis(3, $cues)]);
        self::assertSame([TrackIssueCode::DuplicateSubtitleContent], array_map(static fn(TrackIssue $issue): TrackIssueCode => $issue->code, $issues));
    }

    public function testDuplicatesRequireParsedEventsAndStyledRenderingIdentity(): void
    {
        $cues = [$this->cue(1)];
        $duplicates = $this->evaluate([$this->track(2), $this->track(3, true), $this->track(4)], [$this->analysis(2, $cues), $this->analysis(3, $cues), $this->analysis(4, $cues)]);
        self::assertCount(1, $duplicates);
        self::assertSame(TrackIssueConfidence::Factual, $duplicates[0]->confidence);
        $regularFacts = $duplicates[0]->evidence->facts['track_3'];
        $forcedFacts = $duplicates[0]->evidence->facts['track_4'];
        self::assertIsString($regularFacts);
        self::assertIsString($forcedFacts);
        self::assertStringContainsString('roles: regular', $regularFacts);
        self::assertStringContainsString('roles: forced', $forcedFacts);
        self::assertStringContainsString('forced: true', $forcedFacts);
        self::assertSame([], $this->evaluate([$this->track(2), $this->track(3)], [$this->analysis(2, $cues, 'ass', 'Style: red'), $this->analysis(3, $cues, 'ass', 'Style: green')]));
        self::assertSame([], $this->evaluate([$this->track(2), $this->track(3)], [$this->analysis(2, $cues), $this->analysis(3, [$this->cue(1, 1)])]));
    }

    public function testTimingUsesCueEndsAndTwoSecondTolerance(): void
    {
        $cues = [new Cue(1, 119000, 122000, '', '', false, false, false), new Cue(2, 119000, 122001, '', '', false, false, false)];
        $analysis = (new EmbeddedSubtitleAnalysisFactory($this->checker()))->create('text:uid:2', 'pgs', new CueList($cues), '', false);
        $issues = $this->evaluate([$this->track(0, kind: StreamKind::Video), $this->track(2)], [$analysis]);
        self::assertCount(1, $issues);
        self::assertSame(TrackIssueCode::SubtitleOutsideVideo, $issues[0]->code);
        self::assertSame(TrackIssueConfidence::Factual, $issues[0]->confidence);
        self::assertSame(1, $issues[0]->evidence->facts['offending_cues']);
    }

    public function testLanguageVerdictUsesThePendingTagAndReliablePolicy(): void
    {
        $detection = new LanguageDetection('ES', 0.95, 'PT', 0.1, LanguageEvidence::Sufficient);
        $analysis = new EmbeddedSubtitleAnalysis('text:uid:2', 'srt', '', [], [], true, true, false, $detection);
        self::assertCount(1, $this->evaluate([$this->track(2)], [$analysis]));
        self::assertSame([], $this->evaluate([$this->track(2, language: 'es')], [$analysis]));
        self::assertSame([], $this->evaluate([$this->track(2, language: 'und')], [$analysis]));
        self::assertSame([], $this->evaluate([$this->track(2)], [new EmbeddedSubtitleAnalysis('text:uid:2', 'srt', '', [], [], true, true, false, LanguageDetection::undetermined())]));
    }

    public function testStyledFragmentsMergeConservatively(): void
    {
        $cues = [$this->cue(1), $this->cue(1), $this->cue(2)];
        $analysis = $this->analysis(2, $cues, 'ass');
        self::assertTrue($analysis->dialogueAvailable);
        self::assertCount(2, $analysis->dialogue);
        self::assertFalse($this->analysis(2, [$this->cue(1), $this->cue(1, text: 'Another fragment')], 'ass')->dialogueAvailable);
        self::assertFalse($this->analysis(2, [$this->cue(1, text: '{\\pos(20,40)}Positioned')], 'ass')->dialogueAvailable);
    }

    /** A track is blank by the rule CueList::isBlank() holds, whichever tool wrote it, and a blank track is never compared. */
    public function testATrackWithNoVisibleTextIsBlankWhicheverToolMadeIt(): void
    {
        $blank = new Cue(1, 0, 3000, "\u{200B}", "\u{200B}", false, false, false);
        $analysis = $this->analysis(2, [$blank], 'srt', BlankSubtitleFormat::Srt->contents());
        self::assertTrue($analysis->blank);
        self::assertNull($analysis->language, 'The language detection ran on a blank track.');
        $other = $this->analysis(2, [new Cue(1, 0, 3000, ' ', '<i> </i>', true, false, false), new Cue(2, 4000, 5000, '', '{\\an8}', false, false, false)], 'srt', "1\n00:00:00,000 --> 00:00:03,000\n<i> </i>\n");
        self::assertTrue($other->blank, 'A blank track another tool made is not blank.');
        self::assertFalse($this->analysis(2, [$this->cue(1)], 'srt', 'Blank')->blank);
        self::assertSame([], $this->evaluate([$this->track(2, true), $this->track(3, true)], [$analysis, $this->analysis(3, [$blank], 'srt', BlankSubtitleFormat::Srt->contents())]));
        self::assertEquals($analysis, EmbeddedSubtitleAnalysis::fromArray($analysis->toArray()));
    }
}
