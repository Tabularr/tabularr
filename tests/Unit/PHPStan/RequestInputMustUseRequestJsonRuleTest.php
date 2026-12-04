<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Collectors\RequestInputFlowCollector;
use Tests\PHPStan\Rules\RequestInputMustUseRequestJsonRule;

/**
 * Pins where a value read from a request may be decoded as JSON: only through RequestJson,
 * followed through variables, a `foreach`, helpers in the same class, services in another,
 * an interface, a property, a helper's return value, and the text functions such as `strtr()`.
 *
 * @extends RuleTestCase<RequestInputMustUseRequestJsonRule>
 */
final class RequestInputMustUseRequestJsonRuleTest extends RuleTestCase
{
    private const string DECODED = 'A value read from a request is decoded as JSON outside App\\Core\\Http\\RequestJson, so neither the memory limit nor '
        . 'the limit of members in one object holds for it. Decode it with RequestJson. See docs/SECURITY.md "Request bodies".';

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/request-json.neon'];
    }

    protected function getRule(): Rule
    {
        return new RequestInputMustUseRequestJsonRule();
    }

    protected function getCollectors(): array
    {
        return [new RequestInputFlowCollector(self::getContainer()->getByType(ReflectionProvider::class), sourceOnly: false)];
    }

    private static function passed(string $callee): string
    {
        return sprintf(
            'A value read from a request is passed to %s(), which decodes it as JSON outside App\\Core\\Http\\RequestJson, so '
            . 'neither the memory limit nor the limit of members in one object holds for it. Decode it there with RequestJson. '
            . 'See docs/SECURITY.md "Request bodies".',
            $callee,
        );
    }

    public function testEveryWayARequestValueReachesADecodeIsReported(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/request-json/flagged.php'], [
            [self::DECODED, 16],
            [self::DECODED, 17],
            [self::DECODED, 18],
            [self::DECODED, 25],
            [self::DECODED, 28],
            [self::passed('App\\RequestJsonFixtures\\FlaggedController::helper'), 34],
            [self::passed('App\\RequestJsonFixtures\\FieldReader::read'), 35],
            [self::passed('App\\RequestJsonFixtures\\Parser::parse'), 36],
            [self::passed('App\\RequestJsonFixtures\\FlaggedController::forward'), 38],
            // S1 as it was: the filter of a link, kept in a property and decoded by another class.
            [self::passed('App\\RequestJsonFixtures\\TempFilterParser::parseWithErrors'), 94],
            [self::DECODED, 123],
            [self::DECODED, 134],
            [self::DECODED, 135],
            [self::DECODED, 142],
            [self::DECODED, 147],
            [self::DECODED, 149],
            [self::DECODED, 150],
            [self::DECODED, 151],
            // The superglobals a request fills.
            [self::DECODED, 170],
            [self::DECODED, 172],
            [self::DECODED, 173],
            [self::DECODED, 174],
            [self::DECODED, 175],
            // A `??`, text built around the value, `.=`, a reference, and every text function.
            [self::DECODED, 185],
            [self::DECODED, 187],
            [self::DECODED, 190],
            [self::DECODED, 193],
            [self::DECODED, 194],
            [self::DECODED, 195],
            [self::DECODED, 196],
            [self::DECODED, 197],
            [self::DECODED, 198],
            [self::DECODED, 199],
            [self::DECODED, 200],
            [self::DECODED, 201],
            [self::DECODED, 202],
            [self::DECODED, 203],
            [self::DECODED, 204],
            [self::DECODED, 205],
            [self::DECODED, 206],
            [self::DECODED, 207],
            [self::DECODED, 208],
            // Closures, which share the variables of the function around them.
            [self::DECODED, 216],
            [self::DECODED, 218],
            [self::DECODED, 219],
            // A method a parent class declares.
            [self::passed('App\\RequestJsonFixtures\\BaseDocumentReader::readDocument'), 225],
            // The value given by name after another argument.
            [self::DECODED, 247],
            [self::DECODED, 248],
            [self::DECODED, 249],
            [self::DECODED, 250],
            // A value taken apart by destructuring, in an assignment and in a foreach.
            [self::DECODED, 256],
            [self::DECODED, 258],
            [self::DECODED, 260],
            [self::DECODED, 262],
            [self::DECODED, 264],
        ]);
    }

    public function testTheDecoderAndTheAppsOwnDataAreAllowed(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/request-json/allowed.php'], []);
    }
}
