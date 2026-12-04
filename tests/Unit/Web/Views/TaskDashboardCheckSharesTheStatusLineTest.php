<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A history row's checkbox and its status dot center on one line. The checkbox cell takes the
 * status cell's offset from the row's top, its font size and a box one line tall, so the two
 * centers match at every width rather than through two offsets tuned by eye.
 */
final class TaskDashboardCheckSharesTheStatusLineTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/task-dashboard.css';

    public function testTheCheckboxCellTakesTheStatusLinesBox(): void
    {
        $check = self::declarations('.td-row-check');
        $status = self::declarations('.td-row-status');

        self::assertSame('var(--td-row-status-top)', $check['margin-top'] ?? '');
        self::assertSame($check['margin-top'] ?? '', $status['margin-top'] ?? '');
        self::assertSame($status['font-size'] ?? '', $check['font-size'] ?? '');
        self::assertSame('1lh', $check['height'] ?? '');
        self::assertSame('center', $check['align-items'] ?? '');
        self::assertSame('1lh', self::declarations('.td-row-status-dot')['height'] ?? '');
    }

    public function testNoRuleMovesOneCellOffTheSharedLine(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        foreach ($blocks as [, $selectors, $body]) {
            if (preg_match('/\.td-row-(check|status)\b(?![-\w])/', $selectors) !== 1 || preg_match('/\.td-row-header/', $selectors) === 1) {
                continue;
            }
            if (preg_match('/(?:^|;)\s*margin-top:\s*([^;]+)/', $body, $match) === 1) {
                self::assertSame('var(--td-row-status-top)', trim($match[1]), trim($selectors));
            }
        }
    }

    /** @return array<string, string> the declarations of the first rule naming exactly this selector */
    private static function declarations(string $selector): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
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
