<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Core\Utils\Cast;
use App\Web\Models\StyleDecoration;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see StyleDecoration}. The resolved decoration a matched value renders as.
 *
 * The inline variables omit empty colors and resolve tokens, hex, and named colors.
 */
final class StyleDecorationTest extends TestCase
{
    /** color-picker.test.js reads the same fixture, so the table and the builder draw one pill. */
    public function testFillsAndTheirTextMatchTheBrowser(): void
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/style-fill-parity.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        $cases = $fixture['cases'] ?? null;
        self::assertIsArray($cases);
        self::assertGreaterThan(5, count($cases));
        foreach ($cases as $case) {
            self::assertIsArray($case);
            $decoration = new StyleDecoration('', '', '', '', false, Cast::toString($case['color']), $case['soft'] === true);

            self::assertSame(
                '--style-deco-fill-color:' . Cast::toString($case['fill']) . ';--style-deco-fill-ink:' . Cast::toString($case['ink']),
                $decoration->inlineStyleVars(),
            );
            self::assertSame(' data-style-fill="true"', $decoration->dataAttrs());
        }
    }

    public function testUnequalChannelsKeepReadableFillInkNearTheContrastBoundary(): void
    {
        foreach (['#76c' => '#ffffff', '#85e' => '#000000', '#56090b' => '#ffffff'] as $fill => $ink) {
            $decoration = new StyleDecoration('', '', '', '', false, $fill);

            self::assertSame('--style-deco-fill-color:' . $fill . ';--style-deco-fill-ink:' . $ink, $decoration->inlineStyleVars());
        }
    }

    public function testAColorThatIsNoneDrawsNothing(): void
    {
        foreach (['#gggggg', '#00', '#f00;position:fixed', '#fff"><a href="/">', 'x);--y:url(/z', 'style-red);--y:url(/z', 'style-mauve', 'no-such-token', 'url(/z)'] as $color) {
            $decoration = new StyleDecoration('', $color, $color, $color, false, $color, true);

            self::assertSame('', $decoration->inlineStyleVars(), $color);
            self::assertSame('', $decoration->textColorVar(), $color);
            self::assertSame('', $decoration->dataAttrs(), $color);
            self::assertFalse($decoration->hasFrame(), $color);
            self::assertSame('currentcolor', StyleDecoration::cssColor($color));
        }
    }

    public function testNamedColorsAreLowercasedAndIconOnlyDefaultsToFalse(): void
    {
        $decoration = new StyleDecoration('fa-film', 'NAVY', '', '');

        self::assertFalse($decoration->iconOnly);
        self::assertSame('--style-deco-icon-color:navy', $decoration->inlineStyleVars());
    }

    public function testAllEmptyProducesNoStyleNoDataNoDecoration(): void
    {
        $deco = new StyleDecoration('', '', '', '');

        self::assertSame('', $deco->inlineStyleVars());
        self::assertSame('', $deco->dataAttrs());
    }

    public function testATokenColorWrapsInVar(): void
    {
        // "style-red" is a CSS token name to var(--style-red).
        $deco = new StyleDecoration('', 'style-red', '', '');

        self::assertSame('--style-deco-icon-color:var(--style-red)', $deco->inlineStyleVars());
    }

    public function testAHexColorPassesThroughUnwrapped(): void
    {
        // A leading '#' means a literal hex value. No var() wrapping.
        $deco = new StyleDecoration('', '#ff0000', '', '');

        self::assertSame('--style-deco-icon-color:#ff0000', $deco->inlineStyleVars());
    }

    public function testEachColorSlotEmitsItsOwnVarAndTheyJoinWithSemicolons(): void
    {
        // All three set to three parts in icon/border/text order, ';'-joined.
        $deco = new StyleDecoration('fa-star', 'style-red', 'style-blue', '#010101');

        self::assertSame(
            '--style-deco-icon-color:var(--style-red)'
            . ';--style-deco-border-color:var(--style-blue)'
            . ';--style-deco-text-color:#010101',
            $deco->inlineStyleVars(),
        );
    }

    /** A row's text has colors of its own, and a filled pill's text is read against the fill. */
    public function testAPaletteTextColorIsTheRowTextColorUnlessThePillIsFilled(): void
    {
        self::assertSame('--style-deco-text-color:var(--style-red-text)', (new StyleDecoration('', '', '', 'style-red'))->inlineStyleVars());
        self::assertSame(
            '--style-deco-border-color:var(--style-red);--style-deco-text-color:var(--style-red-text)',
            (new StyleDecoration('', '', 'style-red', 'style-red'))->inlineStyleVars(),
        );
        self::assertSame('--style-deco-text-color:var(--accent2)', (new StyleDecoration('', '', '', 'accent2'))->textColorVar());
        self::assertSame('--style-deco-text-color:var(--style-white)', (new StyleDecoration('', '', '', 'style-white', false, 'style-red'))->textColorVar());
        self::assertSame('--style-deco-text-color:var(--style-white)', (new StyleDecoration('', '', '', 'style-white', false, 'style-red', true))->textColorVar());
    }

    public function testAnEmptyColorSlotIsOmitted(): void
    {
        // Only border set to only the border var, nothing for the empty icon/text.
        $deco = new StyleDecoration('', '', 'style-blue', '');

        self::assertSame('--style-deco-border-color:var(--style-blue)', $deco->inlineStyleVars());
    }

    public function testDataAttrsReflectsOnlyTheBorder(): void
    {
        self::assertSame(
            ' data-style-border="true"',
            (new StyleDecoration('', '', 'style-blue', ''))->dataAttrs(),
        );
        // A non-border color must not emit the border data attribute.
        self::assertSame('', (new StyleDecoration('', 'style-red', '', ''))->dataAttrs());
    }

    public function testSolidFillAddsBackgroundAndReadableForeground(): void
    {
        $deco = new StyleDecoration('', '', '', '', false, 'style-yellow');

        self::assertSame(
            '--style-deco-fill-color:var(--style-yellow-solid);--style-deco-fill-ink:var(--style-yellow-content)',
            $deco->inlineStyleVars(),
        );
        self::assertSame(' data-style-fill="true"', $deco->dataAttrs());

        $dark = new StyleDecoration('', '', '', '', false, '#000000');
        self::assertSame('--style-deco-fill-color:#000000;--style-deco-fill-ink:#ffffff', $dark->inlineStyleVars());

        $light = new StyleDecoration('', '', '', '', false, '#fff');
        self::assertSame('--style-deco-fill-color:#fff;--style-deco-fill-ink:#000000', $light->inlineStyleVars());

        $named = new StyleDecoration('', 'aquamarine', 'navy', '', false, 'aquamarine');
        self::assertSame(
            '--style-deco-icon-color:aquamarine;--style-deco-border-color:navy'
            . ';--style-deco-fill-color:aquamarine;--style-deco-fill-ink:#000000',
            $named->inlineStyleVars(),
        );

        $darkNamed = new StyleDecoration('', '', '', '', false, 'navy');
        self::assertSame('--style-deco-fill-color:navy;--style-deco-fill-ink:#ffffff', $darkNamed->inlineStyleVars());
    }
}
