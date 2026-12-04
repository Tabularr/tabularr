<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Every shell loads tokens.css before the theme files, in the same `tokens` layer, as layout.php does.
 *
 * tokens.css gives every control token a default on `:root`, such as the danger button's text in
 * the danger color, and a theme sets its own value of the same token with a selector of the same
 * weight, such as the dark theme's lighter danger text. Inside one layer the later sheet wins, so a
 * theme has to come after tokens.css, or the defaults beat the theme. That happened on the pages
 * layout-gate.php draws, where the red Start New Database button was hard to read on the dark card,
 * and on the sign-in pages layout-auth.php draws.
 */
final class StandaloneShellsLoadThemesAfterTokensTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function shells(): iterable
    {
        yield 'the gate pages' => ['layout-gate.php', ['pageTitle' => 'Updating the database', 'contentHtml' => '', 'refreshSeconds' => 0, 'cspNonce' => 'the-nonce']];
        yield 'the sign-in pages' => ['layout-auth.php', ['pageTitle' => 'Sign In', 'contentHtml' => '', 'theme' => 'dark', 'cspNonce' => 'the-nonce', 'csrfToken' => 'a-token']];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('shells')]
    public function testEveryThemeComesAfterTokensInTheSameLayer(string $layout, array $data): void
    {
        preg_match_all('~@import url\("([^"?]+)[^"]*"\) layer\((\w+)\);~', $this->render($layout, $data), $imports, PREG_SET_ORDER);
        $sheets = array_map(static fn(array $import): string => $import[1] . ' ' . $import[2], $imports);

        $tokens = array_search('/assets/css/app/tokens.css tokens', $sheets, true);
        $themes = array_keys(array_filter($sheets, static fn(string $sheet): bool => str_starts_with($sheet, '/assets/css/themes/')));
        self::assertIsInt($tokens, $layout . ' loads tokens.css in the tokens layer');
        self::assertNotSame([], $themes, $layout . ' loads a theme');
        foreach ($themes as $theme) {
            self::assertStringEndsWith(' tokens', $sheets[$theme], $layout);
            self::assertGreaterThan($tokens, $theme, $layout . ' loads ' . $sheets[$theme] . ' before tokens.css');
        }
    }

    /** The app's own shell, which the two follow, keeps the same order. */
    public function testTheAppShellLoadsTheThemesAfterTokens(): void
    {
        $layout = (string) file_get_contents(self::ROOT . '/src/Web/Views/layout.php');

        self::assertMatchesRegularExpression("~'tokens'\s*=>\s*\['fonts', 'tokens'\]~", $layout);
        self::assertLessThan(strpos($layout, '$addTheme($themeFile)'), strpos($layout, 'foreach ($cssLayers as $layer => $cssModules)'));
    }

    /** @param array<string, mixed> $data */
    private function render(string $layout, array $data): string
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = self::ROOT . '/web';
        try {
            return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render($layout, $data);
        } finally {
            if ($documentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
            }
        }
    }
}
