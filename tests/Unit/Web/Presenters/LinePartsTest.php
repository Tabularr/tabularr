<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\LineParts;
use PHPUnit\Framework\TestCase;

final class LinePartsTest extends TestCase
{
    public function testEachPartIsAnEscapedSpanWithASpaceBetweenAndNoEmptyPart(): void
    {
        self::assertSame('<span>2007</span> <span>R&amp;D</span> <span>3 files</span>', LineParts::html(['2007', '', 'R&D', ' ', '3 files']));
    }

    public function testAPartOfHtmlKeepsItsMarkup(): void
    {
        self::assertSame('<span><bdi>A</bdi></span> <span>2</span>', LineParts::htmlOf(['<bdi>A</bdi>', '2']));
    }

    public function testNoPartsWriteNothing(): void
    {
        self::assertSame('', LineParts::html([]));
        self::assertSame('', LineParts::html(['', '']));
    }
}
