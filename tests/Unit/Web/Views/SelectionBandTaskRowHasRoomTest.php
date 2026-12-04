<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The row of the media panel's selection band that holds the pinned tasks and Choose Task has
 * room above and below it, so its buttons do not touch the count over them or the tabs under
 * them. The pinned tasks sit inside that row, so the room is given to the row alone, because
 * room on the pinned tasks as well would make the row taller and move Choose Task down as soon
 * as a task is pinned.
 */
final class SelectionBandTaskRowHasRoomTest extends TestCase
{
    private const string STYLESHEET = 'web/assets/css/app/media-detail-panel.css';

    public function testTheTaskRowHasRoomAboveAndBelow(): void
    {
        self::assertSame(['var(--space-2) 0'], self::paddingsOf('.media-selection__tasks'));
    }

    public function testThePinnedTasksInsideTheRowAddNoRoomOfTheirOwn(): void
    {
        self::assertSame([], self::paddingsOf('.media-selection__pinned'));
    }

    /** @return list<string> the padding of every rule whose selector list names exactly this class, in order */
    private static function paddingsOf(string $selector): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::STYLESHEET));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
        $paddings = [];
        foreach ($blocks as [, $selectors, $body]) {
            if (!in_array($selector, array_map('trim', explode(',', $selectors)), true)) {
                continue;
            }
            if (preg_match('/(?:^|;)\s*padding(?:-block|-top|-bottom)?:\s*([^;]+)/', $body, $match) === 1) {
                $paddings[] = trim($match[1]);
            }
        }

        return $paddings;
    }
}
