<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\EpisodeCodeMustUseAuthorityRule;

/**
 * @extends RuleTestCase<EpisodeCodeMustUseAuthorityRule>
 */
final class EpisodeCodeMustUseAuthorityRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'An episode code is built by hand. Use EpisodeCode, which writes each code and each format another program reads.';

    protected function getRule(): Rule
    {
        return new EpisodeCodeMustUseAuthorityRule();
    }

    public function testFlagsEachCodeBuiltByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/episode-code/src/flagged.php'], [
            [self::MESSAGE, 12],
            [self::MESSAGE, 17],
            [self::MESSAGE, 22],
            [self::MESSAGE, 27],
        ]);
    }

    public function testAllowsTheAuthorityAndOtherNumbers(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/episode-code/src/allowed.php'], []);
    }
}
