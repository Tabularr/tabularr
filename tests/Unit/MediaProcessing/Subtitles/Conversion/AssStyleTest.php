<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssStyle;
use PHPUnit\Framework\TestCase;

final class AssStyleTest extends TestCase
{
    public function testAcceptedStyleKeepsAllSixValues(): void
    {
        $result = AssStyle::fromOptions([
            'font' => 'Georgia', 'size' => 52, 'text_color' => '#55D5F5',
            'outline' => 2.5, 'shadow' => 1.0, 'bottom_margin' => 40,
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Georgia', $result->getValue()->font);
        self::assertSame('#55D5F5', $result->getValue()->textColor);
        self::assertSame(40, $result->getValue()->bottomMargin);
    }

    public function testAFontCannotInjectAnotherAssField(): void
    {
        self::assertTrue(AssStyle::fromOptions(['font' => "Arial,\nStyle: Extra"])->isFailure());
        self::assertTrue(AssStyle::fromOptions(['text_color' => '#F00'])->isFailure());
    }
}
