<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\TitlePage;
use PHPUnit\Framework\TestCase;

/** The title page address carries the id the route reads and a readable name segment. */
final class TitlePageTest extends TestCase
{
    public function testThePathNamesTheIdAndTheSlug(): void
    {
        self::assertSame('/media/title/42/bobs-burgers', TitlePage::path(42, "Bob's Burgers"));
        self::assertSame('/media/title/42/bobs-burgers', TitlePage::path(42, "Bob\u{2019}s Burgers"));
    }

    public function testATitleWithNoNameHasNoSlugSegment(): void
    {
        self::assertSame('/media/title/7', TitlePage::path(7));
        self::assertSame('/media/title/7', TitlePage::path(7, ' ?! '));
    }

    public function testTheQueryDropsNullAndEmptyValues(): void
    {
        self::assertSame(
            '/media/title/7/up?library_ids=3&select_file=99',
            TitlePage::path(7, 'Up', ['library_ids' => '3', 'q' => null, 'temp_filters' => '', 'select_file' => 99]),
        );
    }

    public function testLettersBeyondAsciiStayAndAreEncoded(): void
    {
        self::assertSame('café-show', TitlePage::slug('Café Show'));
        self::assertSame('/media/title/1/caf%C3%A9-show', TitlePage::path(1, 'Café Show'));
        self::assertSame('アニメ-2', TitlePage::slug('アニメ 2'));
    }

    public function testALongNameIsCutAtAWordBoundary(): void
    {
        $slug = TitlePage::slug(str_repeat('word ', 20));

        self::assertLessThanOrEqual(60, mb_strlen($slug));
        self::assertStringEndsWith('word', $slug);
        self::assertSame(str_repeat('a', 60), TitlePage::slug(str_repeat('a', 70)));
    }
}
