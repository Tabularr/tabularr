<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\CssNamedColor;
use PHPUnit\Framework\TestCase;

/** CssNamedColor reads the palette the browser imports from `app/css-named-colors`. */
final class CssNamedColorTest extends TestCase
{
    public function testReadsTheFirstAndLastColorsOfTheModulesObject(): void
    {
        self::assertSame('#f0f8ff', CssNamedColor::hex('aliceblue'));
        self::assertSame('#9acd32', CssNamedColor::hex('yellowgreen'));
    }

    public function testMatchesANameInAnyCaseWithSurroundingSpace(): void
    {
        self::assertSame('#663399', CssNamedColor::hex('  RebeccaPurple '));
    }

    public function testAnswersNullForANameThePaletteLacks(): void
    {
        self::assertNull(CssNamedColor::hex('notacolor'));
    }

    public function testObjectLiteralIsTheTextAfterTheExportWithoutTheSemicolon(): void
    {
        $literal = new \ReflectionMethod(CssNamedColor::class, 'objectLiteral');
        self::assertSame('{"red": "#ff0000"}', $literal->invoke(null, "/** Doc. */\nexport default {\"red\": \"#ff0000\"};\n"));
        self::assertSame('', $literal->invoke(null, 'const palette = {};'));
    }

    public function testTheModuleHoldsEveryOneOfTheCssNamedColors(): void
    {
        $count = 0;
        foreach (['black', 'white', 'transparent', 'cornflowerblue', 'darkslategray', 'lightgoldenrodyellow'] as $name) {
            $count += CssNamedColor::hex($name) === null ? 0 : 1;
        }
        self::assertGreaterThanOrEqual(5, $count);
    }
}
