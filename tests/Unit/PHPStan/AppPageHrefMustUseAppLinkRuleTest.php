<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\AppPageHrefMustUseAppLinkRule;

/** @extends RuleTestCase<AppPageHrefMustUseAppLinkRule> */
final class AppPageHrefMustUseAppLinkRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new AppPageHrefMustUseAppLinkRule(__DIR__ . '/../../PHPStan/data/app-link');
    }

    public function testFlagsLiteralHrefsAndAllowsHelperCallsAndEndpoints(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/app-link/src/Web/Views/references.php'], [
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 9],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 10],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 11],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 12],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 14],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 19],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 20],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 21],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 33],
            [AppPageHrefMustUseAppLinkRule::MESSAGE, 36],
        ]);
    }

    public function testNonWebMarkupIsOutsideTheRule(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/app-link/non-web.php'], []);
    }
}
