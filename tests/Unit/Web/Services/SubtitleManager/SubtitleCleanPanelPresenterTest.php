<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Services\SubtitleManager\SubtitleCleanDiff;
use App\Web\Services\SubtitleManager\SubtitleCleanPanelPresenter;
use App\Web\Services\SubtitleManager\SubtitleStepPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\SubtitleSourceBuilder;

/** @phpstan-import-type CleanPanel from SubtitleCleanPanelPresenter */
final class SubtitleCleanPanelPresenterTest extends TestCase
{
    use BuildsSubtitleCleanStep;

    private const string STEM = '/tv/Show/Season 01/Show - S01E04 - Tide';

    private const array OPTIONS = ['fields' => [], 'values' => ['purge_threshold' => 2], 'presets' => [], 'preset' => 'custom', 'changed' => true, 'saveTask' => ''];

    private SubtitleSource $file;
    private SubtitleSource $track;
    private SubtitleInventory $inventory;

    protected function setUp(): void
    {
        $this->file = SubtitleSourceBuilder::external(4, self::STEM . '.en.srt');
        $this->track = SubtitleSourceBuilder::embedded(4, self::STEM . '.mkv', SubtitleFormat::Ass, uniqueId: '333', title: '');
        $this->inventory = new SubtitleInventory([new VideoSubtitles(4, self::STEM . '.mkv', 'Show', [[1, 4]], 'Tide', 3000.0, new SourceFingerprint(1, 1), [$this->file, $this->track])], [], [], false);
    }

    /** A file whose only change is a correction is written, and its row says so. */
    public function testACorrectedFileCountsAsChanged(): void
    {
        $preview = SubtitleStepPreview::ready($this->clean(['corrected', 'same']), new SourceFingerprint(41, 7), $this->file->path);

        $panel = $this->present($this->file->key(), $preview);

        self::assertSame([['text' => '1 corrected', 'kind' => 'note']], $panel['result']['chips'] ?? null);
        self::assertTrue($panel['result']['changed'] ?? null);
    }

    public function testAPreviewedFileShowsItsPlaceItsDiffAndTheResultOfItsRow(): void
    {
        $preview = SubtitleStepPreview::ready($this->clean(['removed', 'warning', 'same']), new SourceFingerprint(41, 7), $this->file->path);

        $panel = $this->present($this->file->key(), $preview);

        self::assertSame(['ready', 'S01E04', 'Show - S01E04 - Tide.en.srt', 1, 2, '', $this->track->key()], [
            $panel['state'], $panel['videoName'], $panel['name'], $panel['position'], $panel['total'], $panel['previous'], $panel['next'],
        ]);
        self::assertTrue($panel['external']);
        self::assertSame('text', $panel['playerKind']);
        self::assertNotNull($panel['diff']);
        self::assertSame('The cue matches an ad pattern. Score 3 against a threshold of 2.', $panel['diff']->rows[0]->reason, 'The file\'s threshold comes from the options.');
        self::assertSame([
            'chips' => [['text' => '1 removed', 'kind' => 'danger'], ['text' => '1 flagged', 'kind' => 'warn']],
            'changed' => true,
            'fingerprint' => ['size' => 41, 'mtime' => 7],
        ], $panel['result']);
    }

    public function testATrackNamesItsTrackAndSaysTheVideoIsRewritten(): void
    {
        $preview = SubtitleStepPreview::ready($this->clean(['removed', 'same']), new SourceFingerprint(1, 1), 'Show_track2_[en].ass');

        $panel = $this->present($this->track->key(), $preview);

        self::assertSame('English, Track 2, ASS', $panel['name']);
        self::assertSame('ass', $panel['playerKind']);
        self::assertSame(2, $panel['position']);
        self::assertNotNull($panel['diff']);
        self::assertSame('The cue matches an ad pattern. Score 3 against a threshold of 3.', $panel['diff']->rows[0]->reason, 'A track keeps the default threshold.');
        self::assertSame(['1 removed', 'Extracted, cleaned, and put back'], array_column($panel['result']['chips'] ?? [], 'text'));
    }

    public function testAFileTheLanguageGateSkipsShowsTheReasonAndNoDiff(): void
    {
        $clean = $this->clean(['same']);
        $clean['skipped'] = 'Skipping. The subtitle is not English.';

        $panel = $this->present($this->file->key(), SubtitleStepPreview::ready($clean, new SourceFingerprint(1, 1), $this->file->path));

        self::assertNull($panel['diff']);
        self::assertSame('Skipping. The subtitle is not English.', $panel['skipped']);
        self::assertSame([['text' => 'Skipped', 'kind' => 'muted']], $panel['result']['chips'] ?? null);
        self::assertFalse($panel['result']['changed'] ?? true);
    }

    public function testAPendingTrackSubscribesToItsVideosExtraction(): void
    {
        $panel = $this->present($this->track->key(), SubtitleStepPreview::pending());

        self::assertSame('pending', $panel['state']);
        self::assertStringContainsString(rawurlencode(MercureTopics::embeddedText(4)), $panel['mercureUrl']);
        self::assertNull($panel['result']);
    }

    public function testAFailureWithChoicesSaysTheChoicesNoLongerMatch(): void
    {
        $failed = SubtitleStepPreview::failed('A subtitle line override no longer matches one source cue.', new SourceFingerprint(1, 1));

        $withChoices = $this->present($this->file->key(), $failed, ['1:x' => 'keep']);
        $without = $this->present($this->file->key(), $failed);

        self::assertTrue($withChoices['resetChoices']);
        self::assertSame('The choices and edits you made no longer match this subtitle, which changed after you made them.', $withChoices['reason']);
        self::assertFalse($without['resetChoices']);
        self::assertSame('A subtitle line override no longer matches one source cue.', $without['reason']);
    }

    public function testNoSubtitleToPreviewGivesAnEmptyPanelThatStillCarriesTheOptions(): void
    {
        $panel = $this->cleanPanelPresenter()->present($this->inventory, [], '', null, self::OPTIONS, []);

        self::assertSame(['empty', '', 0], [$panel['state'], $panel['focus'], $panel['total']]);
        self::assertSame(self::OPTIONS, $panel['options']);
    }

    /**
     * @param array<string, 'keep'|'remove'> $choices
     * @return CleanPanel
     */
    private function present(string $focus, SubtitleStepPreview $preview, array $choices = []): array
    {
        return $this->cleanPanelPresenter()->present($this->inventory, [$this->file->key(), $this->track->key()], $focus, $preview, self::OPTIONS, $choices);
    }

    /**
     * A clean result whose cues take these kinds in order, each removed cue scoring 3.
     *
     * @param list<string> $kinds
     * @return array{before: CueList, after: CueList, afterText: string, wouldWrite: bool, skipped: string, changes: list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}>, reasons: list<string>}
     */
    private function clean(array $kinds): array
    {
        $factory = new CueFactory(new CueAnalyzer());
        $before = new CueList(array_map(static fn(int $i): Cue => $factory->create($i + 1, $i * 1000, $i * 1000 + 500, 'Cue ' . $i), array_keys($kinds)));
        $changes = [];
        foreach ($kinds as $i => $kind) {
            if ($kind !== 'same') {
                $changes[] = [
                    'identity' => SubtitleCleanDiff::identity($before->cues[$i]),
                    'originalIndex' => $i + 1,
                    'kind' => $kind,
                    'score' => 3,
                    'reason' => $kind === 'removed' ? 'The cue matches an ad pattern.' : 'The score is below the removal threshold.',
                    'corrected' => '',
                ];
            }
        }

        return ['before' => $before, 'after' => $before, 'afterText' => '', 'wouldWrite' => false, 'skipped' => '', 'changes' => $changes, 'reasons' => []];
    }
}
