<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoThrowOutsideBootstrapRule;

/**
 * @extends RuleTestCase<NoThrowOutsideBootstrapRule>
 */
final class NoThrowOutsideBootstrapRuleTest extends RuleTestCase
{
    /** @return NoThrowOutsideBootstrapRule */
    protected function getRule(): Rule
    {
        // Allowlist the fixture's bootstrap-class so it passes silently, and treat the
        // fixture directory as an entry-point directory so the file-scope throw at the
        // bottom of the fixture stands in for a bin/*.php script. Drop the second
        // argument and that throw is flagged, which is the assertion.
        return new NoThrowOutsideBootstrapRule([
            'Tests\\PHPStan\\data\\AllowedBootstrapClass',
        ], ['tests/PHPStan/data']);
    }

    public function testFlagsThrowsOutsideBootstrap(): void
    {
        $message = 'throw is not allowed outside bootstrap/fatal paths. '
            . 'Use Result::failure() instead and propagate it up the call chain '
            . '(log at the boundary via ResultHandler::log()).';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-throw-outside-bootstrap.php'],
            [
                [$message, 17], // UnrelatedService::doWork(). Direct throw
                [$message, 24], // UnrelatedService::guardClause(). Throw in guard
                [$message, 32], // UnrelatedService::nullCoalesceThrow(). Throw in ??
            ],
        );
    }
}
