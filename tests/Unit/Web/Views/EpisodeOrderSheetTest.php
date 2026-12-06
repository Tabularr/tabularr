<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\DateFormatter;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;

/**
 * The detail panel's Order sheet keeps what a person acts on above the fold: each provider's
 * episode order dropdown comes before the sentence that only describes them, and Set in Plex and
 * Fetch Other TMDB Orders stand side by side in one row.
 */
final class EpisodeOrderSheetTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/media-detail/';

    public function testTheOrderDropdownsComeBeforeTheSentenceThatDescribesThem(): void
    {
        $panel = static fn(string $service, string $label): EpisodeOrderPanel => new EpisodeOrderPanel(
            7,
            $service,
            $label,
            [['group' => '', 'options' => [['value' => EpisodeOrderPanel::AUTOMATIC, 'label' => 'Automatic']]]],
            EpisodeOrderPanel::AUTOMATIC,
            [$label . '\'s episodes are in the Aired order, from the media manager.'],
        );
        $html = self::render('episode-order.php', ['titleId' => 7, 'panels' => [$panel('thetvdb', 'TVDB'), $panel('tmdb', 'TMDB')]]);

        $tvdb = strpos($html, 'TVDB Episode Order</label>');
        $tmdb = strpos($html, 'TMDB Episode Order</label>');
        $description = strpos($html, ViewEscape::escape(EpisodeOrderPanel::DESCRIPTION));
        self::assertNotFalse($tvdb);
        self::assertNotFalse($tmdb);
        self::assertNotFalse($description);
        self::assertGreaterThan($tmdb, $description, 'The description follows both dropdowns.');
        self::assertGreaterThan($tvdb, $description);
    }

    public function testSetInPlexAndFetchOtherOrdersShareOneRow(): void
    {
        $line = new EpisodeOrderLine('tmdb', 'TMDB', 'Aired', 'aired', [], new EpisodeOrderScore(10, 0, 0, 0, true), true, 'Yes');
        $html = self::render('episode-orders.php', [
            'titleId' => 7,
            'lines' => [$line],
            'specials' => 0,
            'canFetch' => true,
            'failures' => [],
            'wrong' => '',
            'next' => '',
            'notice' => '',
            'failed' => false,
            'undo' => null,
            'dates' => new DateFormatter(),
        ]);

        self::assertMatchesRegularExpression('#<div class="eo-actions">\s*<button[^>]*data-action="set-episode-order.open-dialog"[^>]*>Set in Plex…</button>\s*<button[^>]*>Fetch Other TMDB Orders</button>\s*</div>#', $html);
        // The two buttons and the legend share the title's row, over the orders, so the sheet shows them above its fold and gives the orders the rest.
        self::assertMatchesRegularExpression('#<div class="eo-head">\s*<h3 class="eo-title">Your 10 Episodes in Each Order</h3>\s*<div class="eo-actions">.*?</div>\s*<p class="eo-legend">#s', $html);
        self::assertLessThan((int) strpos($html, '<table'), (int) strpos($html, 'class="eo-legend"'));

        $none = self::render('episode-orders.php', ['lines' => [], 'canFetch' => true] + self::vars($line));
        self::assertSame(1, substr_count($none, 'Fetch Other TMDB Orders'), 'With no order compared yet, Fetch stands on its own.');
        self::assertStringNotContainsString('eo-head', $none);
    }

    /**
     * The headings longer than their column's figures wrap, so the table keeps to its column beside
     * the provider choices. On one line "Not at the Same Episode Number" and the wider Set in
     * Tabularr button pushed the table under the choices at 1440 pixels.
     */
    public function testTheLongHeadingsWrapSoTheTableKeepsToItsColumn(): void
    {
        $line = new EpisodeOrderLine('tmdb', 'TMDB', 'Aired', 'aired', [], new EpisodeOrderScore(10, 0, 0, 0, true), true, 'Yes');
        $html = self::render('episode-orders.php', self::vars($line));

        self::assertStringContainsString('<th class="data-table__wrap">Not at the Same Episode Number</th>', $html);
        self::assertStringContainsString('<th class="data-table__wrap">Plex Offers It</th>', $html);
    }

    /** @return array<string, mixed> */
    private static function vars(EpisodeOrderLine $line): array
    {
        return [
            'titleId' => 7,
            'lines' => [$line],
            'specials' => 0,
            'canFetch' => true,
            'failures' => [],
            'wrong' => '',
            'next' => '',
            'notice' => '',
            'failed' => false,
            'undo' => null,
            'dates' => new DateFormatter(),
        ];
    }

    /** @param array<string, mixed> $vars */
    private static function render(string $partial, array $vars): string
    {
        $render = static function (string $__file, array $__vars): string {
            extract($__vars);
            ob_start();
            try {
                include $__file;
            } finally {
                $html = (string) ob_get_clean();
            }

            return $html;
        };

        return $render(self::VIEWS . $partial, $vars);
    }
}
