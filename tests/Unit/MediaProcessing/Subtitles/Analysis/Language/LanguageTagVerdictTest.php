<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use PHPUnit\Framework\TestCase;

final class LanguageTagVerdictTest extends TestCase
{
    public function testOnlyMislabeledAndUntaggedAreFlagged(): void
    {
        $flagged = array_values(array_filter(
            LanguageTagVerdict::cases(),
            static fn(LanguageTagVerdict $verdict): bool => $verdict->isFlagged(),
        ));

        self::assertSame([LanguageTagVerdict::Mislabeled, LanguageTagVerdict::Untagged], $flagged);
    }
}
