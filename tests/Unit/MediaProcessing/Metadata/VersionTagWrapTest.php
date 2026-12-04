<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\VersionTagWrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionTagWrapTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: VersionTagWrap}>
     */
    public static function layoutProvider(): array
    {
        return [
            ['', VersionTagWrap::Brackets],
            ['{Movie Title} {[Quality Full]}', VersionTagWrap::Brackets],
            ['{Movie Title} {[Custom Formats]}{[Quality Full]}', VersionTagWrap::Brackets],
            ['{Movie Title} {(Custom Formats)} {[Quality Full]}', VersionTagWrap::Parens],
            ['{Movie Title}{.Custom Formats} {[Quality Full]}', VersionTagWrap::Dotted],
            ['{Movie Title} {Custom Formats} {[Quality Full]}', VersionTagWrap::Space],
        ];
    }

    #[DataProvider('layoutProvider')]
    public function testFromLayout(string $layout, VersionTagWrap $expected): void
    {
        self::assertSame($expected, VersionTagWrap::fromLayout($layout));
    }

    public function testLabelIsTheWrapName(): void
    {
        self::assertSame('Brackets', VersionTagWrap::Brackets->label('CM'));
        self::assertSame('Dotted', VersionTagWrap::Dotted->label('CM'));
        self::assertSame('Automatic', VersionTagWrap::Automatic->label('CM'));
        self::assertSame('Parentheses', VersionTagWrap::Parens->label('CM'));
        self::assertSame('Space', VersionTagWrap::Space->label('CM'));
    }
}
