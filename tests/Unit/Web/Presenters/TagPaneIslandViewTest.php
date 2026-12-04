<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Http\Request;
use App\Web\Presenters\TagPaneIsland;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A settings search link to the Title Tags page opens the view that holds what it found. */
final class TagPaneIslandViewTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, string}> */
    public static function links(): iterable
    {
        yield 'Auto Tagging' => [['setting' => 'tags.view.rules'], 'rules'];
        yield 'Tag Sets' => [['setting' => 'tags.view.sets'], 'sets'];
        yield 'New Tag' => [['setting' => 'tags.new'], 'all'];
        yield 'a view the link names' => [['view' => 'archived', 'setting' => 'tags.view.sets'], 'archived'];
        yield 'nothing' => [[], 'all'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('links')]
    public function testASearchLinkOpensTheViewOfWhatItFound(array $query, string $view): void
    {
        self::assertSame($view, TagPaneIsland::viewOf(new Request('GET', '/settings/tags', query: $query)));
        self::assertSame($view, TagPaneIsland::query(new Request('GET', '/settings/tags', query: $query))['view']);
    }
}
