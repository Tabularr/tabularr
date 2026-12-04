<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\JsonDecodeMustUseJsonRule;
use Tests\PHPStan\Rules\SourceTree;

/** @extends RuleTestCase<JsonDecodeMustUseJsonRule> Pins global calls, aliases, views, and each documented exception. */
final class JsonDecodeMustUseJsonRuleTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/json-decode.neon'];
    }

    protected function getRule(): Rule
    {
        return new JsonDecodeMustUseJsonRule(
            self::getContainer()->getByType(ReflectionProvider::class),
            str_replace('\\', '/', dirname(__DIR__, 2) . '/PHPStan/data/json-decode'),
        );
    }

    public function testNativeCallsFireIncludingAliasesAndFileScope(): void
    {
        $message = 'Decode JSON through App\\Core\\Utils\\Json::decodeValue() and decide how to handle its error. '
            . 'Native json_decode() is reserved for the documented adapter boundaries and frozen migrations.';
        $this->analyse([__DIR__ . '/../../PHPStan/data/json-decode/src/Feature/Decoder.php'], [
            [$message, 11], [$message, 12], [$message, 13], [$message, 14], [$message, 17],
        ]);
        $this->analyse([__DIR__ . '/../../PHPStan/data/json-decode/src/Connections/Servarr/Services/Decoder.php'], [[$message, 5]]);
        $this->analyse([__DIR__ . '/../../PHPStan/data/json-decode/src/Core/Database/Migration/Steps/V999Decoder.php'], [[$message, 5]]);
    }

    public function testTheBoundaryAllowlistAndUnrelatedFunctionsDoNotFire(): void
    {
        $root = __DIR__ . '/../../PHPStan/data/json-decode/';
        $this->analyse([
            $root . 'src/Core/Utils/Json.php',
            $root . 'src/Connections/Jellyfin/Clients/JellyfinFamilyApiClient.php',
            $root . 'src/Connections/Plex/Clients/PlexApiClient.php',
            $root . 'src/Connections/Servarr/Clients/AbstractServarrClient.php',
            $root . 'src/Connections/Servarr/Clients/ServarrCustomFormatClient.php',
            $root . 'src/Connections/Servarr/Clients/ServarrNamingConfigClient.php',
            $root . 'src/Core/Http/HttpClient.php',
            $root . 'src/Core/Database/Migration/Steps/V86MediaManagerSatellites.php',
            $root . 'src/Core/Database/Migration/Steps/V90IdentitySchemaNames.php',
            $root . 'src/Core/Database/Migration/Steps/V92SatelliteSchema.php',
            $root . 'src/Core/Database/Migration/Steps/V94JobTables.php',
            $root . 'src/Core/Database/Migration/Steps/V95TitleDetails.php',
            $root . 'src/Core/Database/Migration/Steps/V96RemainingSchemaNames.php',
            $root . 'src/Core/Database/Migration/Steps/V97CaseVariantPeople.php',
            $root . 'src/Core/Database/Migration/Steps/V98MediaManagerFileCustomFormats.php',
            $root . 'src/Feature/Allowed.php',
            $root . 'outside.php',
        ], []);
    }

    /** Each allowlisted path names a real source file, and a real source file resolves into the rule's scope. */
    public function testTheAllowlistNamesRealSourceFilesInScope(): void
    {
        $repository = dirname(__DIR__, 3);
        /** @var array<string, string> $allowlist */
        $allowlist = (new \ReflectionClassConstant(JsonDecodeMustUseJsonRule::class, 'ALLOWLIST'))->getValue();
        foreach ($allowlist as $path => $reason) {
            self::assertFileExists($repository . '/src/' . $path);
            self::assertNotSame('', trim($reason), $path);
        }
        $json = realpath($repository . '/src/Core/Utils/Json.php');
        self::assertIsString($json);
        self::assertSame('Core/Utils/Json.php', SourceTree::relativePath($json));
    }
}
