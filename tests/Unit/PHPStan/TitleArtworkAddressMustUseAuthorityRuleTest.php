<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\TitleArtworkAddressMustUseAuthorityRule;

/**
 * @extends RuleTestCase<TitleArtworkAddressMustUseAuthorityRule>
 */
final class TitleArtworkAddressMustUseAuthorityRuleTest extends RuleTestCase
{
    private const string DIRECTORY = 'tests/PHPStan/data/title-artwork-address';

    protected function getRule(): Rule
    {
        return new TitleArtworkAddressMustUseAuthorityRule(
            [self::DIRECTORY],
            'App\Fixture\TitleArtwork\Builder',
            [self::DIRECTORY . '/Authority.php', self::DIRECTORY . '/Builder.php'],
        );
    }

    public function testFlagsTheBuilderAndTheRoutesPathOutsideTheAuthority(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/title-artwork-address/builds-addresses.php'],
            [
                [self::message('uses Builder'), 11],
                [self::message('writes the artwork route'), 20],
                [self::message('writes the artwork route'), 25],
                [self::message('writes the artwork route'), 35],
                [self::message('writes the artwork route'), 40],
            ],
        );
    }

    public function testTheAuthorityAndTheBuilderMayBuildAnAddress(): void
    {
        $this->analyse(
            [
                __DIR__ . '/../../PHPStan/data/title-artwork-address/Authority.php',
                __DIR__ . '/../../PHPStan/data/title-artwork-address/Builder.php',
            ],
            [],
        );
    }

    private static function message(string $what): string
    {
        return 'This ' . $what . ', so it builds the address of a title\'s image outside TitleArtworkUrls. Ask TitleArtworkUrls for the address, '
            . 'because it chooses whether the image comes from a media server, a media manager, or a metadata provider. '
            . 'See CODING_STANDARDS.md "Title artwork addresses".';
    }
}
