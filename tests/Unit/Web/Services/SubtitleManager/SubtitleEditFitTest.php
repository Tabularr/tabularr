<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplySelection;
use App\Web\Services\SubtitleManager\SubtitleEditFit;
use App\Web\Services\SubtitleManager\SubtitleStepPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;

/**
 * What an open dialog sends is brought to the files as they are now: an edit whose text is still there
 * is dated by the new file, and one whose text changed or is gone is named and never saved.
 */
#[CoversClass(SubtitleEditFit::class)]
final class SubtitleEditFitTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    private const string EDITED = "1\n00:00:01,000 --> 00:00:02,500\n<i>The tide table lies</i>\n\n2\n00:00:03,000 --> 00:00:04,000\n[bell ringing]\n";

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnEditOfATextThatStayedIsDatedByTheFileAsItIsNow(): void
    {
        $key = $this->externalKey('.en.srt');

        ['request' => $request, 'lost' => $lost] = $this->bring($key, $this->edits(self::SRT_TEXT, 'srt', 41, 1_700_000_000), true);

        self::assertSame([], $lost);
        self::assertTrue(self::only($request)->fingerprint()?->equals($this->dateOf($key)) ?? false);
        self::assertNotNull(self::only($request)->editedCues);
    }

    /** A program can write another text of the same size within the second, which no size or time shows. */
    public function testAnEditOfAChangedTextIsNamedThoughTheFileHasTheSameSizeAndTime(): void
    {
        $key = $this->externalKey('.en.srt');
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';
        $seen = $this->dateOf($key);
        $other = str_replace('says', 'lies', self::SRT_TEXT);
        file_put_contents($path, $other);
        touch($path, $seen->mtime);
        self::assertTrue($this->dateOf($key)->equals($seen));

        foreach ([true, false] as $applies) {
            ['request' => $request, 'lost' => $lost] = $this->bring($key, $this->edits(self::SRT_TEXT, 'srt', $seen->size, $seen->mtime), $applies);

            self::assertSame([['key' => $key, 'reason' => 'Harbor Lights - S01E04 - The Tide Table.en.srt changed after you edited it, so Tabularr does not save your edits to it.']], $lost);
            self::assertSame([null, null], [self::only($request)->editedCues, self::only($request)->fingerprint()]);
        }
    }

    public function testAPencilEditOfAChangedTextIsNamedToo(): void
    {
        $key = $this->externalKey('.en.srt');
        $sent = ['cue_edits' => ['1000:' . str_repeat('a', 64) => 'Mine'], 'fingerprint' => self::dated(self::EDITED, 'srt', 41, 1_700_000_000)];

        self::assertCount(1, $this->bring($key, $sent, true)['lost']);
    }

    public function testAnEditOfASubtitleThatIsGoneIsNamedWithItsFile(): void
    {
        $key = $this->externalKey('.de.srt');

        $lost = $this->bring($key, $this->edits(self::SRT_TEXT, 'srt', 41, 1_700_000_000), true)['lost'];

        self::assertSame([['key' => $key, 'reason' => 'Harbor Lights - S01E04 - The Tide Table.de.srt is gone, so Tabularr cannot save your edits to it.']], $lost);
    }

    /** With no edits a step previews the file as it is now, and an Apply still refuses a file the person did not see. */
    public function testASubtitleWithoutEditsIsPreviewedAgainAndAnApplyKeepsItsDate(): void
    {
        $track = $this->embeddedKey('333');
        $seen = ['fingerprint' => self::dated(self::EDITED, 'srt', 41, 1_700_000_000)];

        self::assertNull(self::only($this->bring($track, $seen, false)['request'])->fingerprint());
        self::assertEquals(new SourceFingerprint(41, 1_700_000_000), self::only($this->bring($track, $seen, true)['request'])->fingerprint());
    }

    /** The run that wrote the video again left the track as it was, so nothing about it needs another preview. */
    public function testATrackLeftAloneInANewVideoIsAppliedWithTheNewVideosDate(): void
    {
        $track = $this->embeddedKey('333');

        ['request' => $request, 'lost' => $lost] = $this->bring($track, ['fingerprint' => self::dated(self::SRT_TEXT, 'srt', 41, 1_700_000_000)], true);

        self::assertSame([], $lost);
        self::assertTrue(self::only($request)->fingerprint()?->equals($this->dateOf($track)) ?? false);
    }

    /** An edit of a track nobody read yet out of the new video keeps the old date, so it is compared once the text is there. */
    public function testAnEditWaitsForTheTextOfANewVideo(): void
    {
        $track = $this->embeddedKey('333');
        $edits = $this->edits(self::EDITED, 'srt', 41, 1_700_000_000);

        ['request' => $request, 'lost' => $lost, 'waits' => $waits] = $this->bring($track, $edits, false, read: false);

        self::assertSame([[], true], [$lost, $waits]);
        self::assertNull(self::only($request)->fingerprint(), 'The step says no new date, so the page keeps its own.');
        self::assertNotNull(self::only($request)->editedCues);
        self::assertCount(1, $this->bring($track, $edits, false)['lost']);
    }

    /** @return array<string, mixed> */
    private function edits(string $saw, string $extension, int $size, int $mtime): array
    {
        return ['cues' => [['from' => '', 'start' => 1000, 'end' => 2000, 'text' => 'Mine']], 'fingerprint' => self::dated($saw, $extension, $size, $mtime)];
    }

    /** @return array{size: int, mtime: int, text?: string} */
    private static function dated(string $text, string $extension, int $size, int $mtime): array
    {
        return (new SourceFingerprint($size, $mtime))->ofText($text, $extension)->toPage();
    }

    private function dateOf(string $key): SourceFingerprint
    {
        clearstatcache();
        $located = $this->locator()->locate($key)->getValue();
        if ($located->source->fingerprint !== null) {
            return $located->source->fingerprint;
        }
        $path = $located->source->isExternal() ? $located->source->path : $located->video->path;

        return new SourceFingerprint((int) filesize($path), (int) filemtime($path));
    }

    private static function only(SubtitleApplyRequest $request): SubtitleApplySelection
    {
        self::assertCount(1, $request->selections);

        return $request->selections[0];
    }

    /**
     * @param array<string, mixed> $sent
     * @return array{request: SubtitleApplyRequest, lost: list<array{key: string, reason: string}>, waits: bool, renamed: array<string, string>}
     */
    private function bring(string $key, array $sent, bool $applies, bool $read = true): array
    {
        clearstatcache();
        if ($read) {
            $this->extracted([new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => self::SRT_TEXT]);
        }
        $request = SubtitleApplyRequest::fromArray(['sources' => [['key' => $key, ...$sent]], 'options' => []]);
        self::assertTrue($request->isSuccess(), $request->getMessage());
        $inventory = $this->inventoryService()->forVideos([$this->videoId]);
        self::assertTrue($inventory->isSuccess(), $inventory->getMessage());
        self::assertInstanceOf(SubtitleInventory::class, $inventory->getValue());
        $trackText = self::createStub(SubtitleTrackText::class);
        $trackText->method('read')->willReturn(Result::successWithString(self::SRT_TEXT));
        $languages = new LanguageUtils();

        return (new SubtitleEditFit($this->stepTextReader($this->reader(), $this->library, $trackText), new SubtitleStepPresenter($languages, new LanguageCatalog($languages))))
            ->bring($request->getValue(), $inventory->getValue(), $applies);
    }
}
