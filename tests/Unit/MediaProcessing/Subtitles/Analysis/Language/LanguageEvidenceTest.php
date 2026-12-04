<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use PHPUnit\Framework\TestCase;

final class LanguageEvidenceTest extends TestCase
{
    /**
     * The values are what a response or a stored result carries, so a rename is a contract change.
     */
    public function testTheValuesAreStable(): void
    {
        self::assertSame(
            ['sufficient', 'too_short', 'mixed', 'close', 'unrecognized'],
            array_map(static fn(LanguageEvidence $evidence): string => $evidence->value, LanguageEvidence::cases()),
        );
    }

    /** Each reason is its own phrase, so a run log tells the cases apart. */
    public function testEachEvidenceHasItsOwnReason(): void
    {
        $reasons = array_map(static fn(LanguageEvidence $evidence): string => $evidence->reason(), LanguageEvidence::cases());

        self::assertSame($reasons, array_values(array_unique($reasons)));
        self::assertSame('too little text', LanguageEvidence::TooShort->reason());
    }
}
