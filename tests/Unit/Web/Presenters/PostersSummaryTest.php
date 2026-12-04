<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PostersSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the Posters view's footer and the link to the files no card shows. */
final class PostersSummaryTest extends TestCase
{
    /** It counts titles and files, and says nothing of files in no title while there are none. */
    public function testItCountsTitlesAndFiles(): void
    {
        self::assertSame('Showing 1 title, 1,200 files', strip_tags(PostersSummary::html(1, 1200, 0, false, [])));
        self::assertSame('Showing 2 titles, 1 file matching, 3 files in no title', strip_tags(PostersSummary::html(2, 1, 3, true, [])));
        self::assertStringNotContainsString('<a ', PostersSummary::html(1, 1, 0, false, []));
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>}> */
    public static function filters(): iterable
    {
        $untitled = ['source' => 'title', 'field' => 'title_path', 'operator' => 'is_null', 'values' => []];
        $one = ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['1']];
        yield 'no temporary filter' => ['', [$untitled]];
        yield 'one rule' => [(string) json_encode([$one]), [$untitled, $one]];
        // Each run an "or" ends is a group of its own, so each names it.
        yield 'two groups' => [(string) json_encode([$one + ['connector' => 'or'], $one]), [$untitled, $one + ['connector' => 'or'], $untitled, $one]];
        yield 'not a list' => ['{', [$untitled]];
        // A filter with an object past the member limit of a request is read as no filter.
        yield 'an object past the member limit' => ['[{' . implode(',', array_map(static fn(int $i): string => '"k' . $i . '":1', range(0, \App\Config\SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS))) . '}]', [$untitled]];
    }

    /**
     * The link keeps the folder, the libraries, the search, and the filter, and adds "in no title".
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('filters')]
    public function testTheLinkShowsTheFilesInNoTitle(string $tempFilters, array $rules): void
    {
        $html = PostersSummary::html(1, 1, 2, false, ['path' => '/m/A & B', 'q' => '"x"', 'library_ids' => '3', 'filter_preset_id' => '9', 'temp_filters' => $tempFilters, 'sort' => 'x']);

        self::assertSame(1, preg_match('/<a class="reference-link" data-action="posters-view\.untitled" href="([^"]*)">2 files in no title<\/a>$/', $html, $found));
        parse_str((string) parse_url(htmlspecialchars_decode($found[1] ?? ''), PHP_URL_QUERY), $query);
        self::assertSame(['view' => 'flat', 'temp_filters' => (string) json_encode($rules), 'path' => '/m/A & B', 'q' => '"x"', 'library_ids' => '3', 'filter_preset_id' => '9'], $query);
    }
}
