<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The destination input carries Browse, Recent and Favorites at its end, over one lazy list region. */
final class DestinationFieldTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function fields(): iterable
    {
        foreach (['move', 'copy'] as $action) {
            yield $action . ' empty' => [$action, []];
            yield $action . ' favorites' => [$action, ['/media/Movies', 'T:/TV & Movies']];
        }
    }

    /** @param list<string> $favoritePaths */
    #[DataProvider('fields')]
    public function testTheInputJoinsItsThreeButtonsOverOneCollapsedRegion(string $action, array $favoritePaths): void
    {
        $inputId = 'ctx-path-' . $action . '-dest';
        $html = $this->render($inputId, $favoritePaths);

        self::assertMatchesRegularExpression(
            '#<div class="control-join has-end">\s*<input[^>]+id="' . $inputId . '"[^>]*>\s*<button[^>]+data-ctx-browse-trigger'
            . '.*?data-path-list-trigger="recent".*?data-path-list-trigger="favorites".*?</button>\s*</div>#s',
            $html,
        );
        self::assertSame(3, substr_count($html, 'class="btn btn--icon control-join__end"'));
        self::assertSame(3, substr_count($html, 'aria-expanded="false"'));
        self::assertSame(2, substr_count($html, 'aria-controls="' . $inputId . '-lists"'));
        self::assertStringContainsString('aria-controls="' . $inputId . '-browse"', $html);
        self::assertStringContainsString('id="' . $inputId . '-browse" class="ctx-dialog-browse-region"', $html);
        self::assertStringContainsString('data-path-list-source="#' . $inputId . '"', $html);
        self::assertStringContainsString('class="card card--flush ctx-dialog-dest-panel" data-destination-list-panel', $html);
        self::assertStringNotContainsString('data-path-list="', $html);
        self::assertStringNotContainsString('chip', $html);
        self::assertStringContainsString('fa-clock-rotate-left', $html);
        self::assertStringContainsString(
            'data-favorite-paths="' . htmlspecialchars((string) json_encode($favoritePaths, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') . '"',
            $html,
        );
    }

    /** The region sits inside the dialog's form, so a favorite save sends its own fields only. */
    public function testTheListRegionLimitsHtmxToTheFavoriteFields(): void
    {
        $html = $this->render('ctx-path-move-dest', []);

        self::assertMatchesRegularExpression(
            '#data-destination-list-panel\s+hx-params="mode,_csrf,id,path,label,group,icon" hidden></div>#',
            $html,
        );
    }

    /** @param list<string> $favoritePaths */
    private function render(string $inputId, array $favoritePaths): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/ctx-dialog-dest-field.php', [
            'destInputId' => $inputId,
            'destStatusId' => 'status',
            'prefillPath' => '/media/Movies',
            'favoritePaths' => $favoritePaths,
        ]);
    }
}
