<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Library\Files\DeleteReason;
use PHPUnit\Framework\TestCase;

final class DeleteReasonTest extends TestCase
{
    /**
     * The rows that earlier scans retired hold the value `excluded`, and a scan brings such a
     * row back when its rule is removed, so the constant keeps that stored value.
     */
    public function testAFileHiddenByAnExclusionRuleKeepsItsStoredReason(): void
    {
        self::assertSame('excluded', DeleteReason::EXCLUDED);
    }

    /** File History's Details view names the rule, not "Removed" without a recorded reason. */
    public function testAFileHiddenByAnExclusionRuleIsSaidToBeHiddenByOne(): void
    {
        self::assertSame('Hidden by an exclusion rule', DeleteReason::phrase(DeleteReason::EXCLUDED));
    }

    /** No two reasons share a stored value, because a reader tells them apart by it. */
    public function testEveryReasonHasItsOwnStoredValue(): void
    {
        $values = [];
        foreach ((new \ReflectionClass(DeleteReason::class))->getConstants() as $value) {
            self::assertIsString($value);
            $values[] = $value;
        }

        self::assertSame($values, array_values(array_unique($values)));
    }
}
