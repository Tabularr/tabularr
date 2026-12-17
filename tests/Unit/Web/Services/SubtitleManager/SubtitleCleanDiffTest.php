<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Services\SubtitleManager\SubtitleCleanDiff;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

final class SubtitleCleanDiffTest extends TestCase
{
    private CueFactory $cues;

    protected function setUp(): void
    {
        $this->cues = new CueFactory(new CueAnalyzer());
    }

    public function testARemovedCueHasNoAfterAndTheUnchangedCuesFormRunsBetweenTheChanges(): void
    {
        $before = $this->list([[1, 1000, 'www.opensubtitles.org'], [2, 5000, 'One'], [3, 9000, 'Two'], [4, 13000, 'Ad here'], [5, 17000, 'Three']]);
        $after = $this->list([[1, 5000, 'One'], [2, 9000, 'Two'], [3, 17000, 'Three']]);
        $changes = [
            $this->change($before->cues[0], 'removed', 6, 'The cue matches an ad pattern.'),
            $this->change($before->cues[3], 'removed', 0, 'The cue is next to an ad.'),
        ];

        $view = SubtitleCleanDiff::rows($before, $after, $changes, true, [], 3);

        self::assertSame(['removed', 'same', 'same', 'removed', 'same'], self::kinds($view));
        self::assertSame([0, 1, 1, 0, 2], array_map(static fn(CueDiffRow $row): int => $row->run, $view->rows));
        self::assertSame([], $view->rows[0]->after);
        self::assertSame([null, 1, 2, null, 3], self::afterNumbers($view));
        self::assertSame(['removed' => 2], $view->counts);
        self::assertSame(3, $view->sameCount);
        self::assertSame([5, 3], [$view->beforeCount, $view->afterCount]);
        self::assertSame('The cue matches an ad pattern. Score 6 against a threshold of 3.', $view->rows[0]->reason);
        self::assertSame('The cue is next to an ad.', $view->rows[3]->reason);
        self::assertSame('00:00:01,000', $view->rows[0]->before[0]->time);
    }

    /** The SRT formatter sorts cues by start time, so a kept cue is paired by where it starts. */
    public function testAKeptCueIsPairedWithTheAfterCueThatStartsWithIt(): void
    {
        $before = $this->list([[1, 9000, 'Late'], [2, 1000, 'Early'], [3, 5001, 'Middle']]);
        $after = $this->list([[1, 1000, 'Early'], [2, 5000, 'Middle'], [3, 9000, 'Late']]);

        $view = SubtitleCleanDiff::rows($before, $after, [], true, [], 3);

        self::assertSame([3, 1, 2], self::afterNumbers($view));
    }

    public function testWithoutAWriteEachCueIsItsOwnAfter(): void
    {
        $before = $this->list([[1, 1000, 'Look it up at harbor dot org'], [2, 5000, 'One']]);
        $changes = [$this->change($before->cues[0], 'warning', 2, 'The score is below the removal threshold.')];

        $view = SubtitleCleanDiff::rows($before, $before, $changes, false, [], 3);

        self::assertEquals($view->rows[0]->before, $view->rows[0]->after);
        self::assertSame('The score is below the removal threshold. Score 2 against a threshold of 3.', $view->rows[0]->reason);
        self::assertSame(2, $view->afterCount);
    }

    public function testEachKindOffersTheChoiceTheCleanerTakes(): void
    {
        $before = $this->list([[1, 1000, 'Ad'], [2, 3000, 'Flagged'], [3, 5000, 'Always'], [4, 7000, 'Protected'], [5, 9000, 'Kept ad']]);
        $kept = CleanCueIdentity::forLine($this->line(9.0, 'Kept ad'));
        $changes = [
            $this->change($before->cues[0], 'removed', 3, 'The cue matches an ad pattern.'),
            $this->change($before->cues[1], 'warning', 2, 'The score is below the removal threshold.'),
            $this->change($before->cues[2], 'always_warn', 1, 'The cue matches a pattern that is always flagged.'),
            $this->change($before->cues[3], 'protected', 1, 'The cue matches the keep list.'),
            $this->change($before->cues[4], 'protected', 3, 'Kept by choice.'),
        ];

        $view = SubtitleCleanDiff::rows($before, $before, $changes, true, [$kept => 'keep'], 3);

        self::assertSame(['keep', 'remove', 'remove', '', 'undo'], self::offers($view));
        self::assertSame(['Removed', 'Warning', 'Always warn', 'Protected', 'Kept'], array_map(static fn(CueDiffRow $row): string => $row->label, $view->rows));
        self::assertTrue($view->rows[4]->choice?->chosen);
        self::assertSame('', $view->rows[4]->choice->sends(), 'Undo clears the choice.');
        self::assertSame($kept, $view->rows[4]->choice->identity);
    }

    /**
     * A trimmed cue is paired with the After cue it became, which holds only its line of
     * dialogue, and offers Remove, which removes the whole cue.
     */
    public function testATrimmedCueShowsTheLineItKeepsAndOffersRemove(): void
    {
        $before = $this->list([[1, 1000, "Did you turn these away?\nSubtitles by someone"], [2, 5000, 'One']]);
        $after = $this->list([[1, 1000, 'Did you turn these away?'], [2, 5000, 'One']]);
        $changes = [$this->change($before->cues[0], 'trimmed', 6, 'The cue holds an ad line, which is removed, and a line of dialogue, which stays.')];

        $view = SubtitleCleanDiff::rows($before, $after, $changes, true, [], 3);

        self::assertSame(['trimmed', 'same'], self::kinds($view));
        self::assertSame([1, 2], self::afterNumbers($view));
        self::assertSame(['remove', ''], self::offers($view));
        self::assertSame(['Did you turn these away?'], $view->rows[0]->after[0]->lines);
        self::assertSame('The cue holds an ad line, which is removed, and a line of dialogue, which stays. Score 6 against a threshold of 3.', $view->rows[0]->reason);
        self::assertSame(['trimmed' => 1], $view->counts);
    }

    /**
     * A cue a person edited is Edited with Undo, which clears the edit, and opens the editor on
     * the person's text. A removed cue opens it on its own text, and offers Always Keep.
     */
    public function testAnEditedCueIsEditedAndARemovedCueCanBeEditedAndTaughtToKeep(): void
    {
        $before = $this->list([[1, 1000, "Ad line\nDialogue."], [2, 5000, 'One'], [3, 9000, 'Ad']]);
        $after = $this->list([[1, 1000, 'Dialogue.'], [2, 5000, 'One']]);
        $edited = SubtitleCleanDiff::identity($before->cues[0]);
        $changes = [
            $this->change($before->cues[0], 'edited', 0, ''),
            $this->change($before->cues[2], 'removed', 6, 'The cue matches an ad pattern.'),
        ];

        $view = SubtitleCleanDiff::rows($before, $after, $changes, true, [], 3, [$edited => 'Dialogue.']);

        self::assertSame(['edited', 'same', 'removed'], self::kinds($view));
        self::assertSame(['undo', '', 'keep'], self::offers($view));
        self::assertSame('edit', $view->rows[0]->choice?->subject);
        self::assertSame('', $view->rows[0]->choice->sends());
        self::assertSame('Dialogue.', $view->rows[0]->edit?->text);
        self::assertTrue($view->rows[0]->edit->edited);
        self::assertSame('Ad', $view->rows[2]->edit?->text, 'a removed cue is edited from its own text');
        self::assertSame(['', '', 'strings_to_keep'], array_map(static fn(CueDiffRow $row): string => $row->teach->list ?? '', $view->rows));
        self::assertSame(['edited' => 1, 'removed' => 1], $view->counts);
    }

    /** A cue the person removed offers Always Remove, until Strings to Remove holds its text. */
    public function testACueThePersonRemovedTeachesTheRemovalListUntilItHoldsTheText(): void
    {
        $before = $this->list([[1, 1000, 'Visit our site'], [2, 5000, 'One']]);
        $removed = SubtitleCleanDiff::identity($before->cues[0]);
        $changes = [$this->change($before->cues[0], 'removed', 0, 'Removed by choice.')];

        $view = SubtitleCleanDiff::rows($before, $this->list([[2, 5000, 'One']]), $changes, true, [$removed => 'remove'], 3);
        $taught = SubtitleCleanDiff::rows($before, $this->list([[2, 5000, 'One']]), $changes, true, [$removed => 'remove'], 3, [], SubtitleCleaningOptions::fromValues(['strings_to_remove' => ['visit our SITE']]));

        self::assertSame('strings_to_remove', $view->rows[0]->teach?->list);
        self::assertSame('Visit our site', $view->rows[0]->teach->text);
        self::assertSame('Always Remove', $view->rows[0]->teach->label());
        self::assertNull($taught->rows[0]->teach);
    }

    /** The cleaner refuses a choice that names two cues, so a repeated cue offers none. */
    public function testACueAnotherCueRepeatsOffersNoChoice(): void
    {
        $before = $this->list([[1, 1000, 'Ad'], [2, 1000, 'Ad']]);
        $changes = [$this->change($before->cues[0], 'removed', 3, 'The cue matches an ad pattern.'), $this->change($before->cues[1], 'removed', 3, 'The cue matches an ad pattern.')];

        $view = SubtitleCleanDiff::rows($before, $this->list([]), $changes, true, [], 3);

        self::assertSame(['', ''], self::offers($view));
    }

    public function testACuesIdentityIsTheOneTheCleanerGivesItsLine(): void
    {
        $cue = $this->cues->create(4, 61_250, 62_000, "<i>Two</i>\nlines");

        self::assertSame(CleanCueIdentity::forLine($this->line(61.25, "<i>Two</i>\nlines")), SubtitleCleanDiff::identity($cue));
    }

    /** On the real cleaner's output, every kept cue finds its After cue. */
    public function testEveryKeptCueOfARealCleanFindsItsAfterCue(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $srt = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n"
            . "3\n00:00:30,000 --> 00:00:31,000\nAn earlier line out of order.\n\n";
        $result = $preview->fromText($srt, 'Show.en.srt');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $clean = $result->getValue();

        $view = SubtitleCleanDiff::rows($clean['before'], $clean['after'], $clean['changes'], $clean['wouldWrite'], [], 3);

        self::assertSame(['removed', 'same', 'same'], self::kinds($view));
        self::assertSame([null, 2, 1], self::afterNumbers($view));
    }

    /** A cue the corrections changed shows both texts, and a flagged one names its corrections. */
    public function testACorrectedCueShowsItsNewTextAndWhatWasCorrected(): void
    {
        $before = $this->list([[1, 1000, '¶ Sing ¶'], [2, 5000, 'www.example.com ¶'], [3, 9000, 'Plain']]);
        $after = $this->list([[1, 1000, '♪ Sing ♪'], [2, 5000, 'www.example.com ♪'], [3, 9000, 'Plain']]);
        $sung = $this->change($before->cues[0], 'corrected', 0, 'Corrects music notes.');
        $sung['corrected'] = 'Corrects music notes.';
        $flagged = $this->change($before->cues[1], 'warning', 2, 'The score is below the removal threshold.');
        $flagged['corrected'] = 'Corrects music notes.';

        $view = SubtitleCleanDiff::rows($before, $after, [$sung, $flagged], true, [], 3);

        self::assertSame(['corrected', 'warning', 'same'], self::kinds($view));
        self::assertSame(['Corrected', 'Warning', ''], array_map(static fn(CueDiffRow $row): string => $row->label, $view->rows));
        self::assertSame('Corrects music notes.', $view->rows[0]->reason);
        self::assertSame('The score is below the removal threshold. Score 2 against a threshold of 3. Corrects music notes.', $view->rows[1]->reason);
        self::assertSame(['♪ Sing ♪'], $view->rows[0]->after[0]->lines);
        self::assertSame(['', 'remove', ''], self::offers($view), 'A corrected cue offers no choice.');
        self::assertSame(1, $view->count('corrected'));
    }

    /** @return list<string> */
    private static function kinds(CueDiff $view): array
    {
        return array_map(static fn(CueDiffRow $row): string => $row->kind, $view->rows);
    }

    /** @return list<int|null> */
    private static function afterNumbers(CueDiff $view): array
    {
        return array_map(static fn(CueDiffRow $row): ?int => $row->after[0]->n ?? null, $view->rows);
    }

    /** @return list<string> */
    private static function offers(CueDiff $view): array
    {
        return array_map(static fn(CueDiffRow $row): string => $row->choice->offer ?? '', $view->rows);
    }

    /** @param list<array{int, int, string}> $rows index, start and text */
    private function list(array $rows): CueList
    {
        return new CueList(array_map(fn(array $row): Cue => $this->cues->create($row[0], $row[1], $row[1] + 900, $row[2]), $rows));
    }

    /** @return array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string} */
    private function change(Cue $cue, string $kind, int $score, string $reason): array
    {
        return ['identity' => SubtitleCleanDiff::identity($cue), 'originalIndex' => $cue->index, 'kind' => $kind, 'score' => $score, 'reason' => $reason, 'corrected' => ''];
    }

    private function line(float $start, string $text): \App\MediaProcessing\Subtitles\SubtitleLine
    {
        $line = (new SubtitleLineFactory())->create();
        $line->setStartTime($start);
        $line->setText($text);

        return $line;
    }
}
