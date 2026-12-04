<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Updates\UpdateOutcome;
use PHPUnit\Framework\TestCase;

/** The file Setup leaves for the app that started it. */
final class UpdateOutcomeTest extends TestCase
{
    /** A refusal carries its reason as one line. */
    public function testARefusalCarriesItsReasonOnOneLine(): void
    {
        $outcome = UpdateOutcome::parse("\xEF\xBB\xBFrefused\r\nThe data folder is a link. No files were changed.\r\n\r\nRun Setup again once this is fixed.");

        self::assertNotNull($outcome);
        self::assertTrue($outcome->refused);
        self::assertSame('The data folder is a link. No files were changed. Run Setup again once this is fixed.', $outcome->reason);
    }

    /** A run that goes on says so with no reason. */
    public function testACheckedRunRefusesNothing(): void
    {
        $outcome = UpdateOutcome::parse("checked\r\n");

        self::assertNotNull($outcome);
        self::assertFalse($outcome->refused);
        self::assertSame('', $outcome->reason);
    }

    /** Any other text is no outcome, an empty file included. */
    public function testOtherTextIsNoOutcome(): void
    {
        foreach (['', "\n", 'refuse', "checked again\n"] as $text) {
            self::assertNull(UpdateOutcome::parse($text), $text);
        }
    }
}
