<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every box of settings in Setup is drawn by the card component, as Your Apps and Metadata are,
 * so the box under Choices for Every Connection, Automation's schedules, and Automation's
 * Tabularr Address have the card's light fill and round corners rather than a gray box of
 * their own. `.setup-rows` keeps only the rows' columns, because a row there carries no mark,
 * and `.setup-address` only its column of parts.
 */
final class SetupBoxesAreCardsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function boxes(): iterable
    {
        yield 'Choices for Every Connection' => ['every-connection.php', '<form class="card setup-rows"'];
        yield 'Automation\'s schedules' => ['automation.php', '<div class="card setup-rows">'];
        yield 'Automation\'s Tabularr Address' => ['automation.php', '<div class="card card--sm setup-address'];
    }

    #[Test]
    #[DataProvider('boxes')]
    public function theBoxIsACard(string $partial, string $opening): void
    {
        $markup = (string) file_get_contents(self::root() . '/src/Web/Views/partials/setup/' . $partial);

        self::assertStringContainsString($opening, $markup);
    }

    /** @return iterable<string, array{string}> */
    public static function classes(): iterable
    {
        yield 'the rows' => ['.setup-rows'];
        yield 'the address' => ['.setup-address'];
    }

    #[Test]
    #[DataProvider('classes')]
    public function theClassDrawsNoBoxOfItsOwn(string $selector): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::root() . '/web/assets/css/app/setup.css'));
        preg_match_all('/\n' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $rules);

        foreach ($rules[1] as $rule) {
            foreach (['border:', 'border-radius:', 'background:', 'padding:'] as $property) {
                self::assertStringNotContainsString($property, $rule, $selector . ' leaves ' . $property . ' to the card.');
            }
        }
        self::assertStringContainsString($selector . ' ', $css, $selector . ' still lays out what the card holds.');
    }

    /**
     * Each library row of the Libraries step, one already set up and one suggested, is a roomy
     * choice card whose checkbox comes right before the card's body, so the card draws the
     * edge, the wash, and the checked look that the other pickers of Setup have, and no rule
     * of `setup.css` draws them a second time.
     */
    #[Test]
    public function aLibraryRowIsAChoiceCard(): void
    {
        $markup = (string) file_get_contents(self::root() . '/src/Web/Views/partials/setup/library-suggestions.php');

        self::assertSame(2, substr_count($markup, '<div class="choice-card choice-card--with-desc choice-card--roomy setup-lib'), 'Both the rows of Your Libraries and the suggested rows are choice cards.');
        self::assertSame(2, preg_match_all('#<input type="checkbox"[^\n]*>\s*<div class="choice-card__body"><div class="setup-lib__grid">#', $markup), 'The checkbox comes right before the body, whose edge shows its state.');
        self::assertStringNotContainsString('is-checked', $markup);

        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::root() . '/web/assets/css/app/setup.css'));
        self::assertStringNotContainsString('.setup-lib.is-checked', $css, 'The card draws the checked look.');
        self::assertStringNotContainsString('.setup-lib.is-added', $css, 'The card draws a row that is already a library as a disabled choice.');
        preg_match_all('/\n\.setup-lib\s*\{([^}]*)\}/', $css, $rules);
        foreach ($rules[1] as $rule) {
            foreach (['border:', 'border-color:', 'border-radius:', 'background:', 'padding:'] as $property) {
                self::assertStringNotContainsString($property, $rule, '.setup-lib leaves ' . $property . ' to the choice card.');
            }
        }
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }
}
