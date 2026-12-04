<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The name of an option or a control inside a text is set apart from the words around it, but not
 * as boldly as a field's label. In Tabularr the descriptions are small and muted, so color alone
 * does not set a name apart there, and a name keeps a medium weight of 500 in the brighter text
 * color, in the help panel as in the app. The website's text is 16 pixels, where the brighter
 * color is enough, so a name there keeps the regular weight of 400. Both ship IBM Plex Sans as a
 * variable font, so each weight draws the same in every browser.
 */
final class NamesInTextAreLighterThanALabelTest extends TestCase
{
    public function testAnOptionNameInTabularrHasAMediumWeightInTheBrighterColor(): void
    {
        $name = self::declarations('web/assets/css/app/base.css', '.option-name');

        self::assertSame('500', $name['font-weight'] ?? '');
        self::assertSame('var(--text-emphasis)', $name['color'] ?? '');
    }

    public function testANameInTheHelpPanelMatchesAnOptionName(): void
    {
        $name = self::declarations('web/assets/css/app/help-page.css', '.help-name');

        self::assertSame('500', $name['font-weight'] ?? '');
        self::assertSame('var(--text-emphasis)', $name['color'] ?? '');
    }

    public function testANameOnTheWebsiteHasTheRegularWeightInTheBrighterColor(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/site/public/assets/site.css');

        self::assertMatchesRegularExpression('/^\.ui-name \{ font-weight: 400; color: var\(--emphasis\); \}$/m', $css);
    }

    /** @return array<string, string> */
    private static function declarations(string $stylesheet, string $selector): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . $stylesheet));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $selectors, $body]) {
            if (trim($selectors) !== $selector) {
                continue;
            }
            $declarations = [];
            foreach (explode(';', $body) as $declaration) {
                [$property, $value] = array_map('trim', explode(':', $declaration, 2) + [1 => '']);
                if ($property !== '') {
                    $declarations[$property] = $value;
                }
            }

            return $declarations;
        }

        return [];
    }
}
