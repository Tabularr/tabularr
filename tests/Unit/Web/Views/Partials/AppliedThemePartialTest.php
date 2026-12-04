<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The element the theme travels on, from the General page and from that page's save.
 *
 * A save cannot send a script. The Content Security Policy refuses an inline script in a
 * swapped response, and the nonce the policy names belongs to the document rather than to
 * the response that arrives later, so the theme travels as data on a swapped element and
 * `app/theme-switch` applies it.
 *
 * Both halves of that are load bearing, and neither is visible from the page. The page must
 * render the id, because HTMX drops an out-of-band swap whose id the document does not hold.
 * The element must not carry `data-theme`, because every theme stylesheet selects on that
 * attribute with no `:root` in front of it, so the element would color its own subtree.
 *
 * Mirrors: src/Web/Views/partials/settings/general/applied-theme.php.
 */
final class AppliedThemePartialTest extends TestCase
{
    public function testThePageRendersTheElementWithTheThemeAndNoSwapAttribute(): void
    {
        $html = $this->render('dark', false);

        self::assertStringContainsString('id="settings-applied-theme"', $html);
        self::assertStringContainsString('data-applied-theme="dark"', $html);
        self::assertStringContainsString('hidden', $html);
        self::assertStringNotContainsString('hx-swap-oob', $html);
    }

    /** The save's copy replaces the page's, which is what an out-of-band swap is for. */
    public function testTheSavesCopyCarriesTheOutOfBandSwap(): void
    {
        $html = $this->render('light', true);

        self::assertStringContainsString('id="settings-applied-theme"', $html);
        self::assertStringContainsString('hx-swap-oob="true"', $html);
        self::assertStringContainsString('data-applied-theme="light"', $html);
    }

    /** The attribute a theme stylesheet selects on is the one this element may never carry. */
    public function testNeitherCopyIsAThemeRootOfItsOwn(): void
    {
        self::assertStringNotContainsString('data-theme=', $this->render('dark', false));
        self::assertStringNotContainsString('data-theme=', $this->render('dark', true));
    }

    /**
     * The theme is validated by ThemeDiscovery before it gets here, and it is escaped anyway.
     * A theme id reaches this partial from a POST body, and one guard is not two.
     */
    public function testTheThemeIsEscaped(): void
    {
        $html = $this->render('"><script>alert(1)</script>', true);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    private function render(string $appliedTheme, bool $oob): string
    {
        $file = dirname(__DIR__, 5) . '/src/Web/Views/partials/settings/general/applied-theme.php';
        $render = static function (string $__file, string $__theme, bool $__oob): string {
            $appliedTheme = $__theme;
            $oob = $__oob;
            ob_start();
            try {
                include $__file;
                $html = ob_get_contents();

                return is_string($html) ? $html : '';
            } finally {
                ob_end_clean();
            }
        };

        return $render($file, $appliedTheme, $oob);
    }
}
