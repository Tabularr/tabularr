<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Requires source callers to choose Json's strict or display encoding policy.
 * @implements Rule<FuncCall>
 */
final class JsonEncodeMustUseJsonRule implements Rule
{
    /** @var array<string, string> */
    private const array RAW_BOUNDARIES = [
        'Core/Http/HttpClient.php' => 'The HTTP adapter catches JsonException and reports the transport encoding error before sending a body.',
        'Core/Logging/Logger.php' => 'The exception logging adapter preserves partial context when recursion or unsupported values prevent a complete encode.',
        'Core/Database/Migration/Steps/V86MediaManagerSatellites.php' => 'Published migration steps are immutable and this step already returns a failure before writing an invalid encode.',
    ];

    /** @param string $directory The source directory relative to the repository root. */
    public function __construct(
        private readonly string $directory = SourceTree::DIRECTORY,
        private readonly string $authority = 'Core/Utils/Json.php',
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name || strtolower($scope->resolveName($node->name)) !== 'json_encode') {
            return [];
        }
        $path = SourceTree::pathBelow($scope->getFile(), $this->directory);
        if ($path === null || $path === $this->authority || isset(self::RAW_BOUNDARIES[$path])) {
            return [];
        }

        return [RuleErrorBuilder::message('Use Json::encodeValue() for data or Json::encodeDisplayValue() for log text instead of json_encode().')
            ->identifier('json.encodeOutsideAuthority')
            ->line($node->getStartLine())
            ->build()];
    }
}
