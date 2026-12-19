<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Edit step's toolbar: Set In and Set Out, which start off until one cue is selected, and
 * Download, which downloads the file as it was last saved under its own name.
 */
final class SubtitleStepEditViewTest extends TestCase
{
    public function testTheToolbarSetsTimesFromTheVideoAndDownloadsTheSavedFile(): void
    {
        $html = $this->render('external:41:/tv/Show/.tmp/Show S01E01.1a2b3c4d.srt');

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--xs" data-action="subtitles\.edit-set-in" aria-keyshortcuts="Alt\+I"[^>]* disabled>Set In</button>~', $html);
        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--xs" data-action="subtitles\.edit-set-out" aria-keyshortcuts="Alt\+O"[^>]* disabled>Set Out</button>~', $html);
        self::assertStringContainsString(
            '<a class="btn btn--xs" href="/ui/subtitles/source-file?source=external%3A41%3A%2Ftv%2FShow%2F.tmp%2FShow%20S01E01.1a2b3c4d.srt&amp;download=1" download data-edit-download'
            . ' data-tooltip="Downloads Show S01E01.en.srt as it was last saved">',
            $html,
        );
    }

    public function testTheWaveformAsksForTheTrackInTheSubtitlesLanguage(): void
    {
        $html = $this->render('external:41:/tv/Show/Show S01E01.en.srt', 'en"x');

        self::assertStringContainsString('<div class="sm-wave" data-edit-wave data-video-id="41" data-language="en&quot;x"', $html);
    }

    private function render(string $focus, string $language = 'en'): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_subtitle-step-edit.php', [
            'panel' => [
                'focus' => $focus, 'videoName' => 'S01E01', 'name' => 'Show S01E01.en.srt', 'position' => 1, 'total' => 1,
                'previous' => '', 'next' => '', 'state' => 'ready', 'reason' => '', 'videoId' => 41, 'language' => $language,
                'cues' => [['key' => '1000:a', 'start' => 1000, 'end' => 2000, 'text' => 'Hi']],
            ],
            'cspNonce' => 'n',
        ]);
    }
}
