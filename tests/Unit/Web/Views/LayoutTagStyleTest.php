<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Tag chips in General settings under Appearance reaches every chip through the root's `data-tag-style`.
 * A missing global uses Simple.
 */
final class LayoutTagStyleTest extends TestCase
{
    /** @param array<string, mixed> $globals */
    private function renderLayout(array $globals): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            foreach ($globals as $key => $value) {
                $renderer->setGlobal($key, $value);
            }

            return $renderer->render('layout.php', [
                'activeNav' => 'general',
                'contentHtml' => '',
                'csrfToken' => 'test-token',
                'pageTitle' => 'Tag style test',
                'theme' => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function styles(): iterable
    {
        yield 'colorful' => [['titleTagStyle' => 'colorful'], 'colorful'];
        yield 'simple' => [['titleTagStyle' => 'simple'], 'simple'];
        yield 'no global' => [[], 'simple'];
        yield 'a value no option names' => [['titleTagStyle' => 'loud'], 'simple'];
    }

    /** @param array<string, mixed> $globals */
    #[DataProvider('styles')]
    public function testTheRootElementCarriesTheStyle(array $globals, string $expected): void
    {
        self::assertMatchesRegularExpression(
            '/<html\b[^>]*\sdata-tag-style="' . $expected . '"/',
            $this->renderLayout($globals),
        );
    }

    /** The stylesheet keys Colorful off the attribute, and Simple is the rule without it. */
    public function testTheChipStylesheetKeysColorfulOffTheAttribute(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/tag-chip.css');

        self::assertStringContainsString('[data-tag-style="colorful"] .title-tag-chip {', $css);
        self::assertStringNotContainsString('[data-tag-style="simple"]', $css);
    }
}
