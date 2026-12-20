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
}
