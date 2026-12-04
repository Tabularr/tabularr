<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags any {@see \getenv()} call whose argument is a string literal starting
 * with a connection-source prefix (`RADARR_`, `SONARR_`, `SERVARR_`, `PLEX_`).
 * enforcing the "one source of truth for connection settings" rule from
 * CODING_STANDARDS, the direct analog of {@see NoMercureEnvAccessRule}.
 * Plex is on the list too: the
 * Plex token/base URL are connection settings, never environment side-channels.
 *
 * Servarr connection settings (base URL, host, scheme, API key, enabled flag)
 * are resolved once by {@see \App\Config\Config} from the `connections` config
 * and exposed via `getEnabledConnections()` / `getConnection()` /
 * `buildConnectionBaseUrl()`. No other class may reach into the environment for
 * `RADARR_*` / `SONARR_*` / `SERVARR_*`: those are untyped, undocumented
 * side-channels that reintroduce the "works in one deploy, silently broken in
 * another" order-dependence the config layer exists to prevent.
 *
 * The only exception is `App\Config\Config` itself. The single resolution
 * point that owns connection settings and may bridge environment into config.
 *
 * @implements Rule<FuncCall>
 */
final class NoServarrEnvAccessRule implements Rule
{
    /** @var string[] Prefixes that trigger the rule. */
    private const array ENV_PREFIXES = ['RADARR_', 'SONARR_', 'SERVARR_', 'PLEX_'];

    /**
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                     reading Servarr connection env vars is
     *                                     permitted (the config resolution point).
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        // Only interested in function calls where the name is a simple `getenv`.
        if (!$node->name instanceof Name) {
            return [];
        }

        if ($scope->resolveName($node->name) !== 'getenv') {
            return [];
        }

        // Must have exactly one argument that is a string literal.
        $args = $node->getArgs();
        if (\count($args) !== 1) {
            return [];
        }

        $arg = $args[0]->value;
        if (!$arg instanceof String_) {
            return [];
        }

        // Only flag string literals starting with a Servarr connection prefix.
        if (!$this->hasServarrPrefix($arg->value)) {
            return [];
        }

        // Allow the approved classes.
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Direct access to connection environment variable (%s) via getenv() is not allowed. '
                . 'Connection settings (Servarr/Plex) are the single source of truth in Config; inject Config and use '
                . 'getEnabledConnections()/getConnection()/buildConnectionBaseUrl() instead of reading env vars directly.',
                $arg->value,
            ))
                ->identifier('servarr.directEnvAccess')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function hasServarrPrefix(string $envName): bool
    {
        foreach (self::ENV_PREFIXES as $prefix) {
            if (\str_starts_with($envName, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
