<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SinglePathNormalizerRule;

/**
 * @extends RuleTestCase<SinglePathNormalizerRule>
 */
final class SinglePathNormalizerRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new SinglePathNormalizerRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedPathNormalizer',
            ],
        );
    }

    public function testFlagsReservedSignatureAliasesAndInlineCopies(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/single-path-normalizer-flagged.php'],
            [
                [
                    'normalize(string $path) declared outside PathNormalizer. PathNormalizer is the '
                    . 'single canonical path normalizer — reuse it (or add an intent method there, e.g. '
                    . 'equalsOnDisk()), never re-implement path normalization. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    12,
                ],
                [
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    14,
                ],
                [
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    22,
                ],
                [
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    35,
                ],
                [
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    46,
                ],
                [
                    'Canonical path normalization is reimplemented outside PathNormalizer. '
                    . 'Call PathNormalizer::normalize() instead of duplicating its trim/slash logic. '
                    . 'See CODING_STANDARDS.md "Paths".',
                    53,
                ],
            ],
        );
    }

    public function testDoesNotFlagAllowlistedClassOrOtherSignatures(): void
    {
        // The allowlisted PathNormalizer stand-in, plus normalize(string $value)
        // and normalizeId(int $path), none of which match the guarded signature.
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/single-path-normalizer-allowed.php'],
            [],
        );
    }
}
