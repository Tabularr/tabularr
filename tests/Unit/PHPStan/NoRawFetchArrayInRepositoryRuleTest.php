<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoRawFetchArrayInRepositoryRule;

/**
 * @extends RuleTestCase<NoRawFetchArrayInRepositoryRule>
 */
final class NoRawFetchArrayInRepositoryRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // Fixture class names, not the production allowlist (that lives in
        // phpstan.neon): the rule's allowlist *mechanism* is what is under test,
        // and only a fixture can exercise both an exact match and a namespace
        // prefix without depending on real classes staying allowlisted.
        return new NoRawFetchArrayInRepositoryRule(
            allowlistedClasses: [
                'App\Fake\Allowed\ExactlyAllowlistedRepo',
                'App\Fake\AllowedNamespace',
            ],
        );
    }

    /**
     * Both fixtures are analyzed in one pass: the violating file must produce the
     * one error below, and every call in the not-flagged file must produce none.
     * an unexpected error there fails the test, which is what pins the allowlist,
     * the App\-namespace gate, and the fetchArray()-only gate.
     */
    public function testFlagsRawFetchArrayInAppClassButNotAllowlistedOrNonAppClasses(): void
    {
        $this->analyse(
            [
                __DIR__ . '/../../PHPStan/data/no-raw-fetcharray-in-repository.php',
                __DIR__ . '/../../PHPStan/data/no-raw-fetcharray-not-flagged.php',
            ],
            [
                [
                    'Raw fetchArray() call in App\Fake\ViolatingRepo is not allowed.'
                    . ' Use SqliteStatementRunner (fetchAll / fetchOne / fetchScalarInt'
                    . ' / fetchColumnList / exists) instead.',
                    20,
                ],
            ],
        );
    }
}
