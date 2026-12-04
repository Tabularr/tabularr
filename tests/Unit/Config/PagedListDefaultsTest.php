<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every paged list that offers a page size opens at the same one, 25, and offers it.
 *
 * Tasks opened at 100 and Staged Files at 50 while Events and Trash opened at 25, so a fresh
 * installation showed a different length on each page. Metadata Matches keeps its 20 until the
 * owner decides it.
 */
final class PagedListDefaultsTest extends TestCase
{
    private const int AGREED = 25;

    /** @return iterable<string, array{int, list<int>}> Each list's default and the sizes it offers. */
    public static function pagedLists(): iterable
    {
        yield 'Tasks' => [Cast::toInt(SettingsRegistry::defaultFor('task_dashboard.page_size')), SettingsRegistry::TASK_DASHBOARD_PAGE_SIZES];
        yield 'task monitor files' => [SettingsRegistry::TASK_MONITOR_FILES_PAGE_SIZE, SettingsRegistry::TASK_MONITOR_FILES_PAGE_SIZES];
        yield 'Staged Files' => [SettingsRegistry::STAGED_FILES_PAGE_SIZE_DEFAULT, SettingsRegistry::STAGED_FILES_PAGE_SIZES];
        yield 'Events' => [SettingsRegistry::EVENTS_DEFAULT_PER_PAGE, SettingsRegistry::SETTINGS_TABLE_PAGE_SIZES];
        yield 'Trash' => [SettingsRegistry::TRASH_DEFAULT_PER_PAGE, SettingsRegistry::SETTINGS_TABLE_PAGE_SIZES];
        yield 'log files' => [SettingsRegistry::LOG_FILES_PAGE_SIZE, SettingsRegistry::LOG_FILES_PAGE_SIZES];
        yield 'Title Tags' => [SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZE, SettingsRegistry::TITLE_TAG_VIEW_PAGE_SIZES];
    }

    /** @param list<int> $offered */
    #[DataProvider('pagedLists')]
    public function testTheListOpensAtTheAgreedSizeAndOffersIt(int $default, array $offered): void
    {
        self::assertSame(self::AGREED, $default);
        self::assertContains($default, $offered);
    }
}
