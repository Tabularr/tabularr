<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Services\SubtitleManager\SubtitleCueImageFinder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Mirrors: src/Web/Views/partials/_subtitle-step-spelling.php
 *
 * The Spelling panel carries the cues Edit shows and the images of the subtitle, says in one line that the
 * images are read or why there are none, and shows the text in every case.
 */
final class SubtitleStepSpellingViewTest extends TestCase
{
    public function testThePanelCarriesTheCuesAndTheImagesAndGoesToEdit(): void
    {
        $html = $this->render(['state' => 'ready', 'reason' => '', 'track' => 2, 'letter' => 40, 'cues' => [[1000, 2000, 300, 50, [[0, 50, 5, 290, 40]]]]]);

        self::assertMatchesRegularExpression('~<h3>.*fa-spell-check.*Check Spelling</h3>~', $html);
        self::assertStringContainsString('data-edit-cues data-format="srt" data-key="external:41:/tv/a.srt">[{"key":"1000:a","start":1000,"end":2000,"text":"Hi"}]</script>', $html);
        self::assertStringContainsString('data-spelling-images data-video-id="41" data-track="2" data-letter="40">[[1000,2000,300,50,[[0,50,5,290,40]]]]</script>', $html);
        self::assertStringContainsString('data-action="subtitles.switch-step" data-step="edit"', $html);
        self::assertStringNotContainsString('callout', $html);
        self::assertStringNotContainsString('data-step-pending', $html);
    }

    public function testThePanelSaysInOneLineThatTheImagesAreReadOrWhyThereAreNone(): void
    {
        $pending = $this->render(['state' => 'pending', 'reason' => '', 'track' => 2, 'letter' => 0, 'cues' => []]);

        self::assertMatchesRegularExpression('~data-step-pending[^>]* data-video-id="41" data-mercure-url="/hub\\?topic=images"~', $pending);
        self::assertStringContainsString('The images are being read out of the video', $pending);
        self::assertStringContainsString('"text":"Hi"', $pending, 'The text is there while the images are read.');

        $none = $this->render(['state' => 'none', 'reason' => SubtitleCueImageFinder::TRACK_GONE, 'track' => -1, 'letter' => 0, 'cues' => []]);

        self::assertStringContainsString(SubtitleCueImageFinder::TRACK_GONE, $none);
        self::assertStringNotContainsString('data-step-pending', $none);
        self::assertStringContainsString('"text":"Hi"', $none);
    }

    /** @param array{state: string, reason: string, track: int, letter: int, cues: list<array<int, mixed>>} $images */
    private function render(array $images): string
    {
        return new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views')->render('partials/_subtitle-step-spelling.php', [
            'panel' => [
                'focus' => 'external:41:/tv/a.srt', 'videoName' => 'S01E01', 'name' => 'a.srt', 'position' => 1, 'total' => 1,
                'previous' => '', 'next' => '', 'state' => 'ready', 'reason' => '', 'videoId' => 41, 'format' => 'srt',
                'imagesUrl' => '/hub?topic=images', 'images' => $images,
                'cues' => [['key' => '1000:a', 'start' => 1000, 'end' => 2000, 'text' => 'Hi']],
            ],
            'cspNonce' => 'n',
        ]);
    }
}
