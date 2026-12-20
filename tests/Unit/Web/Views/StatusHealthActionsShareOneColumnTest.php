<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The rows of the Health section on Settings → Status put their links and buttons in one column
 * that the list owns, as wide as its widest action, so the text of every issue ends at the same
 * place and every action starts at the same place. Each row sized its own action column before,
 * so a short link let its row's text run further right than the row above it.
 */
final class StatusHealthActionsShareOneColumnTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/settings-status.css';

    public function testTheListOwnsTheColumnsOfItsRows(): void
    {
        $list = self::declarations('.status-health-list');

        self::assertSame('grid', $list['display'] ?? '');
        self::assertSame('calc(var(--space-10) + 30px) minmax(0, 1fr) auto calc(28px + var(--space-10))', $list['grid-template-columns'] ?? '', 'The edge columns hold the side padding of a row, which the own padding of a subgrid would take from them.');
        self::assertSame('0 var(--space-5)', $list['gap'] ?? '', 'The rows touch, because their borders divide them.');
    }

    public function testEveryRowLaysItsPartsInTheListsColumns(): void
    {
        $row = self::declarations('.status-health-row');

        self::assertSame('grid', $row['display'] ?? '');
        self::assertSame('subgrid', $row['grid-template-columns'] ?? '');
        self::assertSame('1 / -1', $row['grid-column'] ?? '');
        self::assertSame('calc(var(--list-row-padding) * 2) 0', $row['padding'] ?? '', 'A row pads only its top and bottom, twice a list row\'s, and the edge columns hold its side padding.');
    }

    /**
     * A sentence ends 32 px before the links and the widest link 24 px before the close buttons. The
     * action carries what the gap of the columns lacks, so the column grows by it for every row.
     */
    public function testAnActionStandsApartFromTheTextAndTheDismissButton(): void
    {
        $tokens = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/tokens.css');
        $px = static fn(string $token): int => preg_match('/' . preg_quote($token, '/') . ': (\d+)px;/', $tokens, $size) === 1 ? (int) $size[1] : 0;
        $margin = self::declarations('.status-health-action')['margin-inline'] ?? '';

        self::assertSame(1, preg_match('/^calc\(var\((--space-\d+)\) - var\(--space-5\)\) calc\(var\((--space-\d+)\) - var\(--space-5\)\)$/', $margin, $spaces), $margin);
        self::assertSame([32, 24], [$px($spaces[1] ?? ''), $px($spaces[2] ?? '')]);
        self::assertSame('var(--space-5)', self::declarations('.status-health-row')['gap'] ?? '', 'The margins are what the gap lacks, so the gap is the one they take off.');
    }

    public function testTheNarrowLayoutGivesTheListItsThreeColumns(): void
    {
        $css = self::css();
        self::assertSame(1, preg_match('/@media \(width < 960px\) \{(.*?)\n\}/s', $css, $narrow));
        self::assertMatchesRegularExpression('/\.status-health-list \{\s*grid-template-columns: calc\(var\(--space-10\) \+ 30px\) minmax\(0, 1fr\) calc\(28px \+ var\(--space-10\)\);/', $narrow[1] ?? '');
        self::assertMatchesRegularExpression('/\.status-health-action \{[^}]*margin-inline: 0;/', $narrow[1] ?? '', 'The action stands under the text there, at its left edge.');
        self::assertDoesNotMatchRegularExpression('/\.status-health-row \{[^}]*grid-template-columns/', $narrow[1] ?? '', 'A row takes the list\'s columns at every width.');
    }

    private static function css(): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
    }

    /** @return array<string, string> the declarations of the first rule naming exactly this selector */
    private static function declarations(string $selector): array
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', self::css(), $blocks, PREG_SET_ORDER);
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
