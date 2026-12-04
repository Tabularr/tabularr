<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\PostersViewColumns;
use App\Web\Query\TitleColumnValues;
use PHPUnit\Framework\TestCase;

/** Pins the Posters view's five fixed columns and how a preset's columns follow them. */
final class PostersViewColumnsTest extends TestCase
{
    public function testTheFiveFixedColumnsComeFirstInTheirOrderAndNames(): void
    {
        $columns = PostersViewColumns::compose([]);

        self::assertSame(
            ['file.filename', 'title.release_year', 'title.added_at', 'calc_title.file_count', 'calc_title.total_file_size'],
            array_column($columns, 'key'),
        );
        self::assertSame(['Title', 'Year', 'Date Added', 'File Count', 'Total Size'], array_column($columns, 'label'));
        self::assertSame([true, true, true, true, true], array_column($columns, 'fixed'));
    }

    public function testTitlesSortByEveryFixedColumn(): void
    {
        foreach (array_keys(PostersViewColumns::FIXED) as $key) {
            self::assertTrue(TitleColumnValues::canSort($key), $key);
        }
    }

    public function testThePresetsColumnsFollowAndAFixedOneShowsOnceInItsPlace(): void
    {
        $columns = PostersViewColumns::compose([
            ['key' => 'title.genres', 'label' => 'Genres'],
            ['key' => 'title.release_year', 'label' => 'Released'],
            ['key' => 'file.file_path'],
            ['key' => 'file.filename', 'label' => 'Name'],
            ['key' => 'title.genres', 'label' => 'Genres'],
        ]);

        self::assertSame(
            ['file.filename', 'title.release_year', 'title.added_at', 'calc_title.file_count', 'calc_title.total_file_size', 'title.genres', 'file.file_path'],
            array_column($columns, 'key'),
        );
        self::assertSame('Year', $columns[1]['label']);
        self::assertSame('Title', $columns[0]['label']);
    }

    public function testAColumnWhoseTitleValueIsAFixedColumnsShowsOnlyInTheFixedPlace(): void
    {
        $keys = array_column(PostersViewColumns::compose([['key' => 'file.file_size'], ['key' => 'general.duration']]), 'key');

        self::assertNotContains('file.file_size', $keys);
        self::assertSame('general.duration', $keys[5]);
    }

    public function testAFixedColumnTakesTheSortThePresetGivesItsColumn(): void
    {
        $columns = PostersViewColumns::compose([['key' => 'title.genres', 'sort' => 'asc'], ['key' => 'file.file_size', 'sort' => 'desc']]);

        self::assertSame('desc', $columns[4]['sort'] ?? null);
        self::assertSame('asc', $columns[5]['sort'] ?? null);
        self::assertArrayNotHasKey('sort', $columns[0]);
    }
}
