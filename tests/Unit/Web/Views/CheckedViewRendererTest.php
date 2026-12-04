<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The renderer every view test renders through, which fails a test whose view draws a native
 * title outside a clipped value.
 *
 * NativeTitleGuardTest reads the source and cannot read a title a view builds at render time
 * from a message or a provider's text, so this reads the HTML the view rendered. It reads where
 * a title sits and never what it says. ViewTestsRenderThroughTheCheckTest holds every test to it.
 */
final class CheckedViewRendererTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/data/native-title/views';

    public function testAViewThatBuildsHelpIntoATitleFailsTheTest(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches('~^help-in-title\.php renders a native title.*<button type="button" title="The server said no">~s');

        (new CheckedViewRenderer(self::VIEWS))->render('help-in-title.php');
    }

    public function testARowFragmentIsReadInPlaceRatherThanDroppedByTheParser(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('<tr title="A row\'s help">');

        (new CheckedViewRenderer(self::VIEWS))->render('row-fragment.php');
    }

    public function testAValueThroughValueTitleHelpInATooltipAndAnSvgTitlePass(): void
    {
        $html = (new CheckedViewRenderer(self::VIEWS))->render('marked.php');

        self::assertStringContainsString('data-title-value', $html);
        self::assertSame([], CheckedViewRenderer::unmarkedTitles($html));
    }
}
