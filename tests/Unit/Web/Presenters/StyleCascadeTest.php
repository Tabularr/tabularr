<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\StyleCascade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one `@import` line the three layouts emit, and the characters it refuses to carry.
 *
 * The layouts built this with `json_encode()` and two of its four HTML flags. The only
 * place in the views where the four-flag form could not be used, because the other two
 * would rewrite the quotes a CSS string needs. Filtering replaced it. These are the cases
 * that matter: the URL a real cascade carries has to survive intact, and the characters
 * that would end the string, the rule or the whole `<style>` element must not.
 */
final class StyleCascadeTest extends TestCase
{
    public function testARealCascadeUrlIsUnchanged(): void
    {
        self::assertSame(
            '@import url("/assets/css/app/tokens.css?v=1757000000") layer(tokens);' . "\n",
            StyleCascade::importRule('/assets/css/app/tokens.css?v=1757000000', 'tokens'),
        );
    }

    public function testAPercentEscapeAndAnAmpersandSurvive(): void
    {
        self::assertSame(
            '@import url("/assets/css/themes/a%20b.css?v=1&x=2") layer(tokens);' . "\n",
            StyleCascade::importRule('/assets/css/themes/a%20b.css?v=1&x=2', 'tokens'),
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function hostileHrefs(): iterable
    {
        yield 'a closing style tag' => ['/a.css") ;} </style><script>alert(1)</script>'];
        yield 'a bare quote' => ['/a.css"'];
        yield 'a single quote' => ["/a.css'"];
        yield 'a backslash' => ['/a.css\\'];
        yield 'a newline' => ["/a.css\n@import url(\"//evil/x.css\");"];
        yield 'an angle bracket' => ['/a<b.css'];
        yield 'a parenthesis' => ['/a.css)'];
    }

    #[DataProvider('hostileHrefs')]
    public function testNothingThatCouldEndTheStringOrTheElementSurvives(string $href): void
    {
        $rule = StyleCascade::importRule($href, 'tokens');

        foreach (['"', "'", '<', '>', chr(92), "\n", '(', ')'] as $character) {
            $inside = substr($rule, strlen('@import url("'), -strlen('") layer(tokens);' . "\n"));
            self::assertStringNotContainsString(
                $character,
                $inside,
                sprintf('%s survived inside the url', $character === "\n" ? 'a newline' : $character),
            );
        }
    }

    public function testALayerNameIsAnIdentifierOrNothing(): void
    {
        self::assertSame(
            '@import url("/a.css") layer(tokensalertx);' . "\n",
            StyleCascade::importRule('/a.css', 'tokens) {} alert(x'),
        );
    }

    /**
     * A layer that filters away leaves a plain import rather than `layer()`, which is a
     * syntax error that would drop the sheet.
     */
    public function testAnEmptyLayerLeavesAPlainImport(): void
    {
        self::assertSame('@import url("/a.css");' . "\n", StyleCascade::importRule('/a.css', ''));
    }

    /**
     * `@import url("")` resolves to the page itself, which is an HTML document the browser
     * would fetch a second time and then refuse to parse as CSS.
     */
    public function testAnHrefThatFiltersToNothingEmitsNoRule(): void
    {
        self::assertSame('', StyleCascade::importRule('<<<>>>', 'tokens'));
        self::assertSame('', StyleCascade::importRule('', 'tokens'));
    }
}
