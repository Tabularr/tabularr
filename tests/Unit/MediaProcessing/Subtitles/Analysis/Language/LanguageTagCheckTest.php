<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagCheck;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use PHPUnit\Framework\TestCase;

final class LanguageTagCheckTest extends TestCase
{
    public function testAnUncheckedTagCarriesNoDetection(): void
    {
        $check = new LanguageTagCheck(LanguageTagVerdict::Unchecked, 'swa');

        self::assertSame(LanguageTagVerdict::Unchecked, $check->verdict);
        self::assertSame('swa', $check->tag);
        self::assertNull($check->detection);
    }
}
