<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewContent;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see SubtitlePreviewPresenter}: what the preview column shows for each source and state.
 *
 * @phpstan-import-type PreviewView from SubtitlePreviewPresenter
 */
final class SubtitlePreviewPresenterTest extends TestCase
{
    private const string VIDEO = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04 - The Tide Table.mkv';

    public function testAnExternalFileShowsTheEpisodeCodeItsSuffixAndItsFileFacts(): void
    {
        $view = $this->present($this->external('.en.srt', SubtitleFormat::Srt), SubtitlePreviewContent::ready($this->cues(), '/tv/a.en.srt', null, 42_188));

        self::assertSame('S01E04', $view['heading']);
        self::assertSame('.en.srt', $view['name']);
        self::assertSame('', $view['track']);
        self::assertTrue($view['external']);
        self::assertSame(['Harbor Lights - S01E04 - The Tide Table.en.srt', 'SRT', 'UTF-8', '41.20 KB'], $view['fileParts']);
        self::assertSame('Harbor Lights - S01E04 - The Tide Table.mkv', $view['videoFileName']);
        self::assertSame(['kind' => 'text', 'note' => ''], $view['player']);
        self::assertTrue($view['canShowRaw']);
        self::assertTrue($view['canDownload']);
    }

    public function testAFileThatWasNotUtf8SaysSo(): void
    {
        $view = $this->present($this->external('.fr.srt', SubtitleFormat::Srt), SubtitlePreviewContent::ready($this->cues(), '/tv/a.fr.srt', null, 900, true));

        self::assertSame(['Harbor Lights - S01E04 - The Tide Table.fr.srt', 'SRT', 'Not UTF-8', '900 B'], $view['fileParts']);
    }

    public function testAnEmbeddedTrackShowsItsTitleAndTrackNumberAndTheVideo(): void
    {
        $view = $this->present($this->embedded('English', SubtitleFormat::Ass), SubtitlePreviewContent::ready($this->cues(), '/cache/t3.ass', null, 5000));

        self::assertSame('English', $view['name']);
        self::assertSame('3', $view['track']);
        self::assertFalse($view['external']);
        self::assertSame(['Harbor Lights - S01E04 - The Tide Table.mkv', 'ASS'], $view['fileParts']);
        self::assertSame(['kind' => 'ass', 'note' => ''], $view['player']);
    }

    public function testAnEmbeddedTrackWithNoTitleSaysNoTitle(): void
    {
        $view = $this->present($this->embedded('', SubtitleFormat::Srt), SubtitlePreviewContent::pending());

        self::assertSame('No title', $view['name']);
        self::assertSame('pending', $view['state']);
        self::assertSame(['kind' => '', 'note' => ''], $view['player']);
        self::assertFalse($view['canShowRaw']);
        self::assertFalse($view['canDownload']);
    }

    public function testAPgsTrackIsTimingOnlyAndDrawnFromItsStreamWhenKept(): void
    {
        $kept = $this->present($this->embedded('SDH', SubtitleFormat::Pgs), SubtitlePreviewContent::ready($this->timing(), null, '/cache/t4.sup', null));
        $dropped = $this->present($this->embedded('SDH', SubtitleFormat::Pgs), SubtitlePreviewContent::ready($this->timing(), null, null, null));

        self::assertTrue($kept['timingOnly']);
        self::assertSame(['kind' => 'bitmap', 'note' => ''], $kept['player']);
        self::assertFalse($kept['canShowRaw']);
        self::assertTrue($kept['canDownload']);
        self::assertSame([], $kept['rows'][0]['lines']);
        self::assertSame('', $dropped['player']['kind']);
        self::assertStringContainsString('over 64 MB', $dropped['player']['note']);
        self::assertFalse($dropped['canDownload']);
    }

    public function testAnUnreadableSourceCarriesItsReason(): void
    {
        $view = $this->present($this->external('.idx', SubtitleFormat::VobSub), SubtitlePreviewContent::unreadable('The preview cannot read VobSub subtitles, which are pictures.'));

        self::assertSame('unreadable', $view['state']);
        self::assertSame('The preview cannot read VobSub subtitles, which are pictures.', $view['reason']);
        self::assertSame(0, $view['cueCount']);
        self::assertSame('', $view['rangeLabel']);
    }

    public function testRowsCarryTheirTimesLengthLinesAndStyle(): void
    {
        $view = $this->present($this->external('.en.srt', SubtitleFormat::Srt), SubtitlePreviewContent::ready($this->cues(), '/tv/a.en.srt', null, 10));

        self::assertSame([
            'index' => 212,
            'start' => '00:14:02,120',
            'end' => '00:14:04,880',
            'length' => '2.8s',
            'startMs' => 842_120,
            'endMs' => 844_880,
            'lines' => ['The tide table says', 'we have until six.'],
            'class' => 'is-italic',
        ], $view['rows'][0]);
        self::assertSame('is-sound is-lyrics', $view['rows'][1]['class']);
        self::assertSame(2, $view['cueCount']);
    }

    public function testTheRangeNamesTheFirstAndLastCueAndTheRuntime(): void
    {
        $withRuntime = $this->present($this->external('.en.srt', SubtitleFormat::Srt), SubtitlePreviewContent::ready($this->cues(), '/a.srt', null, 1));
        $withoutRuntime = $this->present($this->external('.en.srt', SubtitleFormat::Srt), SubtitlePreviewContent::ready($this->cues(), '/a.srt', null, 1), null);

        self::assertSame('0:14:02 to 0:14:09 of 0:51:34', $withRuntime['rangeLabel']);
        self::assertSame('0:14:02 to 0:14:09', $withoutRuntime['rangeLabel']);
    }

    public function testAMovieWithNoEpisodeCodeIsHeadedByItsTitle(): void
    {
        $source = $this->external('.en.srt', SubtitleFormat::Srt);
        $movie = new VideoSubtitles(7, '/movies/Paprika (2006)/Paprika (2006).mkv', 'Paprika', null, [], '', 5400.0, new SourceFingerprint(1, 1), [$source]);

        $view = (new SubtitlePreviewPresenter(new ByteFormatter()))->present(new LocatedSubtitleSource($movie, $source), SubtitlePreviewContent::pending());

        self::assertSame('Paprika', $view['heading']);
    }

    public function testTheTimeFormats(): void
    {
        self::assertSame('01:02:03,004', SubtitlePreviewPresenter::cueTime(3_723_004));
        self::assertSame('00:00:00,000', SubtitlePreviewPresenter::cueTime(-5));
        self::assertSame('1:02:03', SubtitlePreviewPresenter::runtimeTime(3_723_999));
        self::assertSame('2.8s', SubtitlePreviewPresenter::cueLength(2_760));
        self::assertSame('0.0s', SubtitlePreviewPresenter::cueLength(-10));
    }

    public function testAVideoGoneFromItsFolderMountsNoPlayerAndSaysWhy(): void
    {
        $ready = SubtitlePreviewContent::ready($this->cues(), '/tv/a.en.srt', null, 42_188);

        $gone = $this->present($this->external('.en.srt', SubtitleFormat::Srt), $ready, videoListed: false);
        $unlisted = $this->present($this->external('.en.srt', SubtitleFormat::Srt), $ready, videoListed: null);

        self::assertSame('none', $gone['player']['kind']);
        self::assertStringContainsString('no longer in its folder', $gone['player']['note']);
        self::assertSame(['kind' => 'text', 'note' => ''], $unlisted['player']);
    }

    /** @return PreviewView */
    private function present(SubtitleSource $source, SubtitlePreviewContent $content, ?float $runtime = 3094.0, ?bool $videoListed = true): array
    {
        $video = new VideoSubtitles(12, self::VIDEO, 'Harbor Lights', 1, [4], 'The Tide Table', $runtime, new SourceFingerprint(1000, 1), [$source], $videoListed);

        return (new SubtitlePreviewPresenter(new ByteFormatter()))->present(new LocatedSubtitleSource($video, $source), $content);
    }

    private function external(string $suffix, SubtitleFormat $format): SubtitleSource
    {
        $path = '/tv/Harbor Lights/Season 01/Harbor Lights - S01E04 - The Tide Table' . $suffix;

        return new SubtitleSource(SubtitleOrigin::External, 12, $path, basename($path), $suffix, null, null, '', 'en', 'en', false, false, false, false, $format, $format->label(), null, null, null, null);
    }

    private function embedded(string $title, SubtitleFormat $format): SubtitleSource
    {
        return new SubtitleSource(SubtitleOrigin::Embedded, 12, self::VIDEO, basename(self::VIDEO), '', '9', 3, $title, 'en', 'en', false, false, false, false, $format, $format->label(), 10, new SourceFingerprint(1000, 1), null, null);
    }

    private function cues(): CueList
    {
        return new CueList([
            new Cue(212, 842_120, 844_880, "The tide table says\nwe have until six.", "<i>The tide table says\nwe have until six.</i>", true, false, false),
            new Cue(213, 847_940, 849_450, '[bell] ♪', '[bell] ♪', false, true, true),
        ]);
    }

    private function timing(): CueList
    {
        return new CueList([new Cue(1, 1000, 2000, '', '', false, false, false)]);
    }

    public function testTimesAtMinuteAndHourBoundaries(): void
    {
        foreach ([59_999 => '00:00:59,999', 60_000 => '00:01:00,000', 3_599_999 => '00:59:59,999', 3_600_000 => '01:00:00,000'] as $ms => $expected) {
            self::assertSame($expected, SubtitlePreviewPresenter::cueTime($ms));
        }
        self::assertSame('0:59:59', SubtitlePreviewPresenter::runtimeTime(3_599_000));
        self::assertSame('1:00:00', SubtitlePreviewPresenter::runtimeTime(3_600_000));
        self::assertSame('50.0s', SubtitlePreviewPresenter::cueLength(50_000));
    }

    public function testFileSizeBoundariesAndMissingTextKeepTheirOwnStates(): void
    {
        $source = $this->external('.en.srt', SubtitleFormat::Srt);
        foreach ([0 => '0 B', 512 => '512 B', 1023 => '1,023 B', 1024 => '1.00 KB', 1_048_575 => '1,024.00 KB', 1_048_576 => '1.00 MB', 1_048_577 => '1.00 MB', 900_000 => '878.91 KB', 1_099_511_627_776 => '1.00 TB'] as $bytes => $label) {
            $view = $this->present($source, SubtitlePreviewContent::ready($this->cues(), '/cache/a.srt', null, $bytes));
            self::assertSame($label, $view['fileParts'][3]);
            self::assertSame($source->key(), $view['key']);
            self::assertSame(12, $view['videoId']);
            self::assertFalse($view['timingOnly']);
        }
        $view = $this->present($source, SubtitlePreviewContent::ready($this->cues(), null, null, null), 0.0);
        self::assertSame(['kind' => '', 'note' => ''], $view['player']);
        self::assertSame('0:14:02 to 0:14:09', $view['rangeLabel']);
        self::assertFalse($view['canShowRaw']);
        self::assertFalse($view['canDownload']);
        self::assertSame('0:14:02 to 0:14:09 of 0:00:01', $this->present($source, SubtitlePreviewContent::ready($this->cues(), null, null, null), 0.9996)['rangeLabel']);
        self::assertSame('0:14:02 to 0:14:09 of 0:00:00', $this->present($source, SubtitlePreviewContent::ready($this->cues(), null, null, null), 0.9994)['rangeLabel']);
    }
}
