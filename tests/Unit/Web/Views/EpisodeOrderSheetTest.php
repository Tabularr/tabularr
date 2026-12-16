<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The media panel's Order sheet shows where a series stands and changes nothing: the warnings
 * stand first, then the line that names the view the series waits in, with what that view's
 * term leaves unsaid beside it and the one button that opens
 * Metadata Matches, then the season table of the series' card, whose order names keep their own
 * direction.
 */
final class EpisodeOrderSheetTest extends TestCase
{
    public function testTheWarningsStandAboveTheLineAndTheTable(): void
    {
        $html = self::render(self::row('Seasons'), 'Plex shows the wrong episode for 2 files.');

        $warning = strpos($html, 'Plex shows the wrong episode for 2 files.');
        $line = strpos($html, '<p class="eo-standing eo-standing--needs">');
        $table = strpos($html, '<table class="pm-seasons pm-seasons--orders"');
        self::assertNotFalse($warning);
        self::assertNotFalse($line);
        self::assertNotFalse($table);
        self::assertLessThan($line, $warning);
        self::assertLessThan($table, $line);
        self::assertMatchesRegularExpression('~<div class="eo-head">\s*<p class="eo-standing eo-standing--needs">[^<]*</p>\s*(?:<p class="eo-detail">.*?</p>\s*)?<a class="btn btn--sm" href="/metadata-matches/episodes\?view=orders&amp;group=switch&amp;q=tmdb-7"~', $html, 'The one button stands beside the line.');
    }

    /**
     * The line names the view with its area, and the note between the line and the button names
     * the order that matches every file, whether or not Plex offers it, because Wrong Order is about
     * matching in Tabularr and not about Plex. The button names the page, Episode: No Match.
     */
    public function testTheLineNamesTheViewAndTheNoteSaysWhatItsTermLeavesOut(): void
    {
        $offered = self::render(self::row('Seasons'));
        $notOffered = self::render(self::row('Seasons', EpisodeOrderLine::NOT_OFFERED));

        foreach ([$offered, $notOffered] as $html) {
            self::assertMatchesRegularExpression('~<p class="eo-standing eo-standing--needs">Episode: No Match \(Wrong Order\)</p>\s*<p class="eo-detail"><span class="order-name">TMDB Seasons</span> matches every episode</p>\s*<a class="btn btn--sm"[^>]*>Open Episode: No Match</a>~', $html);
        }
    }

    /** A TMDB episode group's name may run right to left, and it keeps its own direction in the table. */
    public function testARightToLeftOrderNameKeepsItsOwnDirection(): void
    {
        $html = self::render(self::row('סדר השידור המקורי של העונות הארוכות'));

        self::assertStringContainsString('<span class="pm-seasons__label" data-tooltip="TMDB סדר השידור המקורי של העונות הארוכות"><bdi>TMDB סדר השידור המקורי של העונות הארוכות</bdi></span>', $html);
    }

    private static function row(string $orderName, string $offered = EpisodeOrderLine::OFFERED): EpisodeOrderReviewRow
    {
        return new EpisodeOrderReviewRow(7, 'Star Harbor', 2024, '/tv/Star Harbor', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [
            new EpisodeOrderLine('themoviedb', 'TMDB', $orderName, 'alternate:g1', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, $offered, true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2], new EpisodeOrderScore(1, 1, 0, 0, null), true, EpisodeOrderLine::OFFERED, false),
        ], 'Plex: the library\'s default order', '', '', true, tmdbService: 'themoviedb', tmdbId: '7');
    }

    private static function render(EpisodeOrderReviewRow $row, string $wrong = ''): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/media-detail/episode-orders.php', [
            'titleId' => 7,
            'row' => $row,
            'wrong' => $wrong,
            'serverHalf' => null,
            'dates' => new DateFormatter(),
        ]);
    }
}
