<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConstantFoldedCatalogMustStayPureRule;

/**
 * @extends RuleTestCase<ConstantFoldedCatalogMustStayPureRule>
 */
final class ConstantFoldedCatalogMustStayPureRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ConstantFoldedCatalogMustStayPureRule(
            forbiddenFunctions: ['getenv', 'time'],
            forbiddenClasses: ['App\\Config\\Config'],
        );
    }

    /**
     * Each of the four runtime-varying reads is flagged, and only inside the class that
     * declares a memo: the pure catalog above it and the un-memoized class below it
     * both make the same kind of calls and are silent.
     */
    public function testFlagsRuntimeStateReadInsideAMemoizedCatalog(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/constant-folded-catalog-must-stay-pure.php'],
            [
                [$this->message('the superglobal $_SERVER'), 48],
                [$this->message('getenv()'), 49],
                [$this->message('time()'), 50],
                [$this->message('App\\Config\\Config'), 51],
            ],
        );
    }

    private function message(string $what): string
    {
        return \sprintf(
            'ImpureCatalog memoizes into $entriesMemo but reads %s, which can differ between requests. '
            . 'A memo held for the life of the process is only correct while the value cannot change — '
            . 'under worker mode the first request would bake its answer in for every later one. '
            . 'Either keep the class a pure fold over its own constants, or drop the memo and cache '
            . 'through VersionedCache, which can be invalidated.',
            $what,
        );
    }
}
