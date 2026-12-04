<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The detail rows of a task card on the Tasks page, such as Target, Path, Sources, Changes, Log,
 * and Note, put their labels in one column that is as wide as the card's widest label, so every
 * value starts at the same place and a label is never broken inside a word. A fixed label width
 * of 48 pixels broke "SOURCES" and "CHANGES" after their last letter but one, because the labels
 * are drawn in capitals with letter spacing. The task monitor's side panel keeps its facts on one
 * line each for the same reason.
 */
final class TaskCardLabelsShareOneColumnTest extends TestCase
{
    public function testTheCardOwnsOneLabelColumnAsWideAsItsWidestLabel(): void
    {
        $detail = self::declarations('web/assets/css/app/task-dashboard.css', '.td-run-detail');

        self::assertSame('grid', $detail['display'] ?? '');
        self::assertSame('max-content minmax(0, 1fr)', $detail['grid-template-columns'] ?? '');
    }

    public function testEveryRowLaysItsLabelAndValueInTheCardsColumns(): void
    {
        $row = self::declarations('web/assets/css/app/task-dashboard.css', '.td-detail-row');

        self::assertSame('grid', $row['display'] ?? '');
        self::assertSame('subgrid', $row['grid-template-columns'] ?? '');
        self::assertSame('1 / -1', $row['grid-column'] ?? '');
    }

    public function testALabelHasNoFixedWidthAndNeverWraps(): void
    {
        $label = self::declarations('web/assets/css/app/task-dashboard.css', '.td-detail-label');

        self::assertArrayNotHasKey('width', $label);
        self::assertArrayNotHasKey('min-width', $label);
        self::assertArrayNotHasKey('max-width', $label);
        self::assertSame('nowrap', $label['white-space'] ?? '');
    }

    /**
     * The Log row is always exactly four lines tall, so every card in a row of the Tasks page
     * lines up whether its run has written nothing yet or a line that runs to fourteen. A line
     * that fits starts at the top, and a longer line shows its last four lines, because its end
     * holds the count that moves while a run counts. The line is a column whose text is followed
     * by a spacer that takes the room a short line leaves, and the column packs at its end, so a
     * longer line overflows at the top, where it is hidden. The span's title shows it whole.
     */
    public function testTheLogLineIsExactlyFourLinesTallAndKeepsTheEndOfALongerLineInView(): void
    {
        $log = self::declarations('web/assets/css/app/task-dashboard.css', '.td-detail-value.is-log');
        $spacer = self::declarations('web/assets/css/app/task-dashboard.css', '.td-detail-value.is-log::after');

        self::assertSame('4lh', $log['height'] ?? '');
        self::assertSame('normal', $log['white-space'] ?? '');
        self::assertSame('flex', $log['display'] ?? '');
        self::assertSame('column', $log['flex-direction'] ?? '');
        self::assertSame('flex-end', $log['justify-content'] ?? '');
        self::assertSame('hidden', $log['overflow'] ?? '');
        self::assertArrayNotHasKey('-webkit-line-clamp', $log);
        self::assertSame('""', $spacer['content'] ?? '');
        self::assertSame('1 0 0', $spacer['flex'] ?? '');
    }

    public function testTheSidePanelsFactLabelsNeverWrap(): void
    {
        self::assertSame('nowrap', self::declarations('web/assets/css/app/task-monitor.css', '.tm-side-facts dt')['white-space'] ?? '');
    }

    /** @return array<string, string> the declarations of the first rule naming exactly this selector */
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
