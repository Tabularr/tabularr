<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\JsonEncodeMustUseJsonRule;

/** @extends RuleTestCase<JsonEncodeMustUseJsonRule> */
final class JsonEncodeMustUseJsonRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'Use Json::encodeValue() for data or Json::encodeDisplayValue() for log text instead of json_encode().';
    private bool $productionScope = false;
    private bool $probeAuthority = false;

    protected function getRule(): Rule
    {
        return new JsonEncodeMustUseJsonRule(
            $this->productionScope ? 'src' : 'tests/PHPStan/data/json-encode/src',
            $this->probeAuthority ? 'Missing.php' : 'Core/Utils/Json.php',
        );
    }

    public function testReportsPlainQualifiedAndAliasedCalls(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/json-encode/src/Calls.php'], [
            [self::MESSAGE, 10],
            [self::MESSAGE, 11],
            [self::MESSAGE, 12],
        ]);
    }

    public function testAllowsAuthorityAndReasonedBoundaries(): void
    {
        $base = __DIR__ . '/../../PHPStan/data/json-encode/src/';
        $this->analyse([
            $base . 'Core/Utils/Json.php',
            $base . 'Core/Http/HttpClient.php',
            $base . 'Core/Logging/Logger.php',
            $base . 'Core/Database/Migration/Steps/V86MediaManagerSatellites.php',
        ], []);
    }

    public function testDefaultScopeExcludesFixturesAndAllowsRealAuthorityAndBoundaries(): void
    {
        $this->productionScope = true;
        $this->analyse([
            __DIR__ . '/../../PHPStan/data/json-encode/src/Calls.php',
            __DIR__ . '/../../../src/Core/Utils/Json.php',
            __DIR__ . '/../../../src/Core/Http/HttpClient.php',
            __DIR__ . '/../../../src/Core/Logging/Logger.php',
            __DIR__ . '/../../../src/Core/Database/Migration/Steps/V86MediaManagerSatellites.php',
        ], []);
    }

    public function testDefaultScopeChecksRealSource(): void
    {
        $this->productionScope = true;
        $this->probeAuthority = true;
        $errors = $this->gatherAnalyserErrors([__DIR__ . '/../../../src/Core/Utils/Json.php']);
        self::assertCount(1, $errors);
        self::assertSame(self::MESSAGE, $errors[0]->getMessage());
    }
}
