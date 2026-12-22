<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The place of the video in each step of Edit Subtitles names the video it shows, so the page keeps the
 * player when a person chooses another subtitle of that video.
 */
final class SubtitleStepVideoPlaceTest extends TestCase
{
    public function testEachStepNamesItsVideoAndNotItsSubtitle(): void
    {
        $views = glob(dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-*.php');
        self::assertIsArray($views);
        $steps = [];
        foreach ($views as $view) {
            preg_match_all('#\sdata-step-player\s.*?</div>#s', (string) file_get_contents($view), $places);
            foreach ($places[0] as $place) {
                $step = basename($view, '.php');
                $steps[] = $step;
                self::assertStringContainsString('data-step-keep="player:<?= (int) $panel[\'videoId\'] ?>" data-step-keep-always', $place, $step);
            }
        }

        self::assertEqualsCanonicalizing(
            ['_subtitle-step-clean', '_subtitle-step-convert', '_subtitle-step-cover', '_subtitle-step-edit', '_subtitle-step-fix', '_subtitle-step-speech', '_subtitle-step-sync'],
            $steps,
        );
    }

    /**
     * The place of the video has no color of its own, because the Audio menu below a video stands in it on
     * the panel. So a step that has no video to show just now draws the empty black box itself.
     */
    public function testAPlaceWithNoPlayerHoldsTheBlackBox(): void
    {
        $views = glob(dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-*.php');
        self::assertIsArray($views);
        $optional = [];
        foreach ($views as $view) {
            $markup = (string) file_get_contents($view);
            if (preg_match('#<div class="sm-vl-slot">\s*<\?php if \(.*?<\?php endif; \?>#s', $markup, $place) === 1) {
                $optional[] = basename($view, '.php');
                self::assertMatchesRegularExpression('#data-step-player.*<\?php else: \?>\s*<div class="sm-step-screen"></div>\s*<\?php endif; \?>$#s', $place[0], basename($view));
            }
        }

        self::assertSame(['_subtitle-step-cover', '_subtitle-step-fix', '_subtitle-step-speech', '_subtitle-step-sync'], $optional);
    }
}
