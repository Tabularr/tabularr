<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SqlitePrepareErrorMustBeLoggedRule;

/**
 * @extends RuleTestCase<SqlitePrepareErrorMustBeLoggedRule>
 */
final class SqlitePrepareErrorMustBeLoggedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new SqlitePrepareErrorMustBeLoggedRule();
    }

    public function testFlagsOnlySwallowedPrepareErrors(): void
    {
        $message = 'prepare() failure for $stmt is swallowed without logging. Log the SQLite error '
            . '(e.g. $this->logger->error(..., $this->db->lastErrorMsg())) or return a '
            . 'Result::databaseFailure() before bailing out.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/sqlite-prepare-error.php'],
            [
                [$message, 18], // swallowedNoLog(): if ($stmt === false) { return null; }
                [$message, 59], // swallowedBangCheck(): if (!$stmt) { return; }
            ],
        );
    }
}
