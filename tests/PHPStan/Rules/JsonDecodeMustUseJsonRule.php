<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<FuncCall> Keeps native JSON decoding at its shared utility and explicit adapter boundaries. */
final class JsonDecodeMustUseJsonRule implements Rule
{
    /** @var array<string, string> Source-relative paths with the reason each native decoder remains. */
    private const array ALLOWLIST = [
        'Core/Utils/Json.php' => 'The shared decoder owns native JSON decoding.',
        'Connections/Jellyfin/Clients/JellyfinFamilyApiClient.php' => 'Jellyfin and Emby HTTP response boundary.',
        'Connections/Plex/Clients/PlexApiClient.php' => 'Plex HTTP response boundary.',
        'Connections/Servarr/Clients/AbstractServarrClient.php' => 'Servarr HTTP response boundary, including error body excerpts.',
        'Connections/Servarr/Clients/ServarrCustomFormatClient.php' => 'Servarr custom format HTTP response boundary.',
        'Connections/Servarr/Clients/ServarrNamingConfigClient.php' => 'Servarr naming HTTP response boundary.',
        'Core/Http/HttpClient.php' => 'HTTP transport boundary.',
        'Core/Database/Migration/Steps/V86MediaManagerSatellites.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V90IdentitySchemaNames.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V92SatelliteSchema.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V94JobTables.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V95TitleDetails.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V96RemainingSchemaNames.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V97CaseVariantPeople.php' => 'This shipped migration is frozen by the migration contract.',
        'Core/Database/Migration/Steps/V98MediaManagerFileCustomFormats.php' => 'This shipped migration is frozen by the migration contract.',
    ];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly ?string $repositoryRoot = null,
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        assert($node instanceof FuncCall);
        if (!$node->name instanceof Name || !$this->reflectionProvider->hasFunction($node->name, $scope)) {
            return [];
        }
        $name = $this->reflectionProvider->getFunction($node->name, $scope)->getName();
        if (strtolower($name) !== 'json_decode') {
            return [];
        }
        $path = SourceTree::relativePath($scope->getFile(), $this->repositoryRoot);
        if ($path === null || isset(self::ALLOWLIST[$path])) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Decode JSON through App\\Core\\Utils\\Json::decodeValue() and decide how to handle its error. '
            . 'Native json_decode() is reserved for the documented adapter boundaries and frozen migrations.',
        )->identifier('json.decodeOutsideBoundary')->build()];
    }
}
