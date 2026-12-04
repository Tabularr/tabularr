<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsPage;
use App\Web\Presenters\SettingsPageBaseline;
use PHPUnit\Framework\TestCase;

final class SettingsPageBaselineTest extends TestCase
{
    public function testDefaultsComeFromTheRegistryForEveryRequestedKey(): void
    {
        $baseline = SettingsPageBaseline::build(['ui.table_grid_lines', 'ui.bulk_rename_confirm_threshold'], []);

        self::assertSame(
            [
                'ui.table_grid_lines'               => SettingsRegistry::defaultFor('ui.table_grid_lines'),
                'ui.bulk_rename_confirm_threshold' => SettingsRegistry::defaultFor('ui.bulk_rename_confirm_threshold'),
            ],
            $baseline['defaults'],
        );
    }

    /** Key order is preserved so the rendered JSON stays stable between requests. */
    public function testDefaultsKeepTheOrderOfTheKeyList(): void
    {
        $keys = ['ui.bulk_rename_confirm_threshold', 'ui.table_grid_lines', 'ui.check_file'];

        self::assertSame($keys, array_keys(SettingsPageBaseline::build($keys, [])['defaults']));
    }

    public function testAPageWithNothingStoredIsAllAtDefaults(): void
    {
        self::assertTrue(SettingsPageBaseline::build(['ui.table_grid_lines'], [])['allAtDefaults']);
    }

    public function testAStoredValueEqualToTheDefaultIsStillAtDefault(): void
    {
        $baseline = SettingsPageBaseline::build(
            ['ui.table_grid_lines'],
            ['ui.table_grid_lines' => SettingsRegistry::defaultFor('ui.table_grid_lines')],
        );

        self::assertTrue($baseline['allAtDefaults']);
    }

    public function testOneDivergingValueIsEnoughToLeaveDefaults(): void
    {
        $default = SettingsRegistry::defaultFor('ui.table_grid_lines');
        $baseline = SettingsPageBaseline::build(
            ['ui.table_grid_lines', 'ui.check_file'],
            ['ui.table_grid_lines' => $default === '1' ? '0' : '1'],
        );

        self::assertFalse($baseline['allAtDefaults']);
    }

    /**
     * A blank directory field means "fall back to the data-root default", so it must not
     * light up Reset. Resetting it would promise a change that does nothing.
     */
    public function testAnEmptyStoredValueCountsAsAtDefault(): void
    {
        self::assertTrue(SettingsPageBaseline::build(['trash_dir'], ['trash_dir' => ''])['allAtDefaults']);
        self::assertTrue(SettingsPageBaseline::build(['trash_dir'], ['trash_dir' => null])['allAtDefaults']);
    }

    /** Values for keys the page does not list are none of its business. */
    public function testValuesOutsideTheKeyListAreIgnored(): void
    {
        $baseline = SettingsPageBaseline::build(
            ['ui.table_grid_lines'],
            ['ui.table_grid_lines' => SettingsRegistry::defaultFor('ui.table_grid_lines'), 'trash_dir' => '/somewhere/else'],
        );

        self::assertSame(['ui.table_grid_lines'], array_keys($baseline['defaults']));
        self::assertTrue($baseline['allAtDefaults']);
    }

    /**
     * The views hand this whole page key lists, so every declared key must resolve.
     * `defaultFor()` throws on an unregistered one, which would be a 500 on page load
     * rather than a missing Reset entry.
     */
    public function testEveryRegisteredPageBuildsWithoutThrowing(): void
    {
        foreach (SettingsPage::cases() as $page) {
            $keys = $page->keys();
            $baseline = SettingsPageBaseline::build($keys, []);

            self::assertSame($keys, array_keys($baseline['defaults']), 'page: ' . $page->value);
        }
    }
}
