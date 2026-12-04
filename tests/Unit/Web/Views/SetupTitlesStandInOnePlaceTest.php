<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Setup\SetupStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every page of Setup has its title at one height: the step's count, empty where a place has
 * none, then the title, first on the page. `setup-titles.spec.js` of the visual suite measures it.
 */
final class SetupTitlesStandInOnePlaceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    /** @return iterable<string, array{string}> */
    public static function places(): iterable
    {
        foreach (SetupStep::cases() as $step) {
            yield $step->value => [$step->value];
        }
    }

    #[DataProvider('places')]
    public function testThePageOpensWithTheCountThenTheTitle(string $place): void
    {
        $source = (string) file_get_contents(self::ROOT . "src/Web/Views/partials/setup/{$place}.php");
        $markup = (string) preg_replace('/<\?php.*?\?>|<\?=.*?\?>/s', '', $source);

        self::assertSame(
            1,
            preg_match('~^\s*(?:<(?:form|div)\b[^>]*>\s*){1,3}<div class="setup-step-head">\s*<div class="setup-step-head__text">\s*<span class="setup-step-head__count"[^>]*>[^<]*</span>\s*<h2>~', $markup),
            "The {$place} page opens with something else than the step head.",
        );
    }

    public function testTheStyleHoldsTheHeightOfAnEmptyCountAndCentersNothing(): void
    {
        $css = (string) file_get_contents(self::ROOT . 'web/assets/css/app/setup.css');

        self::assertMatchesRegularExpression('/\.setup-step-head__count \{[^}]*display: block;[^}]*min-height: 1lh;/', $css);
        self::assertMatchesRegularExpression('/\.setup-step-head \{[^}]*align-items: flex-start;/', $css);
        self::assertDoesNotMatchRegularExpression('/\.setup-(?:page__body|welcome|stack)[^{]*\{[^}]*(?:justify-content: center|margin-inline: auto|margin-top)/', $css);
    }
}
