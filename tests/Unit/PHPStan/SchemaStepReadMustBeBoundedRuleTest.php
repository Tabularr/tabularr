<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SchemaStepReadMustBeBoundedRule;

/**
 * @extends RuleTestCase<SchemaStepReadMustBeBoundedRule>
 */
final class SchemaStepReadMustBeBoundedRuleTest extends RuleTestCase
{
    private const string DATA = __DIR__ . '/../../PHPStan/data/schema-step-read-must-be-bounded/src';

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/bulk-read-must-be-bounded.neon'];
    }

    protected function getRule(): Rule
    {
        return new SchemaStepReadMustBeBoundedRule([
            'App\\Core\\Database\\Migration\\Steps\\V2AllowedFixture' => 'The test allows it.',
        ]);
    }

    public function testRefusesAWholeResultUnlessABatchOrAnIdBoundsIt(): void
    {
        $this->analyse([self::DATA . '/Core/Database/Migration/Steps/V1ReadFixture.php'], [
            [self::message('SqliteStatementRunner::fetchAll()', 'nothing in its statement bounds how many rows come back'), 17],
            [self::message('SqliteStatementRunner::fetchColumnList()', 'nothing in its statement bounds how many rows come back'), 19],
            [self::message('SqliteStatementRunner::fetchAll()', 'nothing in its statement bounds how many rows come back'), 21],
            [self::message('SqliteStatementRunner::fetchAll()', 'this check cannot read its statement'), 23],
            [self::message('SqliteResultSet::fetchAll()', 'the result set carries no statement this check can read'), 27],
        ]);
    }

    public function testAnAllowedClassAndCodeOutsideTheMigrationsAreNotRefused(): void
    {
        $this->analyse([
            self::DATA . '/Core/Database/Migration/Steps/V2AllowedFixture.php',
            self::DATA . '/Library/OutsideFixture.php',
        ], []);
    }

    public function testEveryAllowedClassExistsAndSaysWhatBoundsItsRead(): void
    {
        foreach (SchemaStepReadMustBeBoundedRule::ALLOWED as $class => $reason) {
            self::assertTrue(\class_exists($class), $class . ' is allowed but does not exist, so its entry is stale.');
            self::assertStringStartsWith('It', $reason, $class . ' needs a reason that says what keeps its rows few.');
        }
    }

    private static function message(string $read, string $why): string
    {
        return \sprintf(
            '%s holds the whole result in memory in a schema step, and %s. An update runs under the '
            . 'package\'s memory limit of 128 MB on a library of any size, so read a batch of rows at a '
            . 'time with a LIMIT, keyed on the last id read, or with an IN over a batch of ids, or stream '
            . 'them with fetchUntil() or a fetchArray() loop. When the rows cannot grow with the library, '
            . 'add the class to SchemaStepReadMustBeBoundedRule::ALLOWED with what bounds them.',
            $read,
            $why,
        );
    }
}
