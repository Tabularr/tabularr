<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\DatabaseTimestampMustUseDbClockRule;

/**
 * A database timestamp written with gmdate() in the application's code fails the build however
 * its format is spelled, and other gmdate() formats, DbClock itself, DbClock's own methods, and
 * code outside App\ pass.
 *
 * @extends RuleTestCase<DatabaseTimestampMustUseDbClockRule>
 */
final class DatabaseTimestampMustUseDbClockRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'A database timestamp comes from DbClock::now() or DbClock::fromTimestamp(), not gmdate(), '
        . 'because DbClock owns the format of every datetime column. '
        . 'See CODING_STANDARDS.md "SQL & Database Handling".';

    protected function getRule(): Rule
    {
        return new DatabaseTimestampMustUseDbClockRule();
    }

    public function testFlagsEveryGmdateInTheDatabaseFormat(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/database-timestamp-must-use-db-clock.php'],
            [
                [self::MESSAGE, 18],
                [self::MESSAGE, 19],
                [self::MESSAGE, 20],
                [self::MESSAGE, 21],
                [self::MESSAGE, 22],
            ],
        );
    }

    public function testCodeOutsideTheApplicationIsLeftAlone(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/database-timestamp-outside-app.php'], []);
    }

    public function testDbClockItselfMayCallGmdate(): void
    {
        $this->analyse([__DIR__ . '/../../../src/Core/Utils/DbClock.php'], []);
    }
}
