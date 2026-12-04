<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;

/**
 * A Settings path is held on one line with no-break spaces, so in a box narrower than the held
 * run it has no place to break. The root rule lets such a run break inside itself only when it
 * cannot fit its line, so it never runs past its box, and it leaves every box's smallest width
 * alone, which `anywhere` would not.
 */
final class HeldTextBreaksInsideItsBoxTest extends TestCase
{
    private const string BASE_CSS = __DIR__ . '/../../../../web/assets/css/app/base.css';

    public function testTheRootLetsARunWithNoBreakBreakInsideItselfWhenItCannotFit(): void
    {
        $css = (string) file_get_contents(self::BASE_CSS);

        self::assertMatchesRegularExpression('/^html\s*\{[^}]*\boverflow-wrap:\s*break-word;/m', $css);
    }

    /** The run the root rule is for: every space of a short page's path is one that cannot break. */
    public function testAShortPagesPathHasNoPlaceToBreak(): void
    {
        self::assertStringNotContainsString(' ', SettingsPath::FileNaming->value);
    }
}
