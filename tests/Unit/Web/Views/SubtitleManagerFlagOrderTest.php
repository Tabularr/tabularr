<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\TrackFlag;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Edit Subtitles' Flags column draws a subtitle's flags in the order TrackFlag lists them, which
 * is Forced, Default, SDH, then Commentary, the order players and Edit Tracks use and the four
 * flags New Subtitles shows, and each flag with TrackFlag's glyph, so the column has no order or
 * glyph of its own.
 */
final class SubtitleManagerFlagOrderTest extends TestCase
{
    public function testTheFlagsColumnReadsForcedDefaultSdhThenCommentary(): void
    {
        $html = $this->render(true, true, true, true);
        $xpath = $this->xpath($html);

        $glyphs = [];
        foreach ($xpath->query('//span[@data-col="flags"]/span[contains(@class, "sm-flag")]/i') ?: [] as $icon) {
            $glyphs[] = $icon instanceof \DOMElement ? $icon->getAttribute('class') : '';
        }
        self::assertSame([
            'fa-solid ' . TrackFlag::Forced->glyph(),
            'fa-solid ' . TrackFlag::Default->glyph(),
            'fa-solid ' . TrackFlag::HearingImpaired->glyph(),
            'fa-solid ' . TrackFlag::Commentary->glyph(),
        ], array_map(static fn(string $class): string => trim((string) preg_replace('/\s+/', ' ', $class)), $glyphs));

        $titles = [];
        foreach ($xpath->query('//span[@data-col="flags"]/span[contains(@class, "is-on")]/@data-tooltip') ?: [] as $title) {
            $titles[] = $title->nodeValue;
        }
        self::assertSame(['Forced', 'Default', 'Hearing impaired, read from the track title', TrackFlag::Commentary->title()], $titles);
    }

    public function testAFlagThatIsOffKeepsItsPlaceAndHasNoTitle(): void
    {
        $xpath = $this->xpath($this->render(false, true, false, false));

        $states = [];
        foreach ($xpath->query('//span[@data-col="flags"]/span[contains(@class, "sm-flag")]') ?: [] as $flag) {
            $states[] = $flag instanceof \DOMElement && str_contains($flag->getAttribute('class'), 'is-on') ? $flag->getAttribute('data-tooltip') : 'off';
        }
        self::assertSame(['off', 'Default', 'off', 'off'], $states);
    }

    /**
     * Every flag that is on draws in the teal, and Forced alone carries the modifier that draws it
     * in the gold, so it reads apart in the column, as it does on a title's Tracks tab.
     */
    public function testForcedAloneCarriesItsOwnColor(): void
    {
        $xpath = $this->xpath($this->render(true, true, true, true));

        $classes = [];
        foreach ($xpath->query('//span[@data-col="flags"]/span') ?: [] as $flag) {
            $classes[] = $flag instanceof \DOMElement ? $flag->getAttribute('class') : '';
        }
        self::assertSame(['sm-flag sm-flag--forced is-on', 'sm-flag is-on', 'sm-flag is-on', 'sm-flag is-on'], $classes);
    }

    private function render(bool $forced, bool $default, bool $hearingImpaired, bool $commentary): string
    {
        $track = new SubtitleTreeTrack(
            key: 'k1',
            id: 'embedded:1:3',
            external: false,
            name: 'English SDH',
            trackNumber: 3,
            fileName: '',
            languageCode: 'en',
            languageName: 'English',
            default: $default,
            forced: $forced,
            hearingImpaired: $hearingImpaired,
            commentary: $commentary,
            formatLabel: 'SRT',
            cueCount: 12,
            imageBased: false,
            readsAsWarning: false,
            statuses: [],
            refusals: [],
        );
        $video = new SubtitleTreeVideo(1, 'S01E01', 'Show', 'Show - S01E01.mkv', [$track], true, true);

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_subtitle-manager-video.php', ['video' => $video]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($document);
    }
}
