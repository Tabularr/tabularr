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
 * with `MERCURE_`. Enforcing the "one source of truth for connection settings"
 * rule from CODING_STANDARDS.
 *
 * Mercure connection settings (hub URL, subscribe base URL, public host,
 * JWT/keys, enabled flag) are resolved once by
 * {@see \App\Realtime\Mercure\MercureSettingsFactory} from Config into an
 * immutable {@see \App\Realtime\Mercure\MercureSettings}, injected into
 * {@see \App\Realtime\Mercure\MercureTransport}. No other class may read
 * `getenv('MERCURE_*')` or sign its own JWT.
 *
 * The only exceptions are the classes `phpstan.neon` allowlists:
 *
 *  1. `App\Realtime\Mercure\MercureSettingsFactory`. The single resolution
 *     point that builds the immutable settings object.
 *  2. Subprocess hand-off launchers, such as
 *     `App\Tasks\Execution\TaskWorkerLauncher` and
 *     `App\Core\Background\BackgroundLauncher`. Each propagates the
 *     already-resolved Mercure environment variables into a spawned detached
 *     child process, as
 *     {@see \App\Realtime\Mercure\MercureSettings::propagateToEnvironment()}
 *     does for the web process with `putenv`. They forward settings and never
 *     resolve them.
 *
 * @implements Rule<FuncCall>
 */
final class NoMercureEnvAccessRule implements Rule
{
    /** @var string Prefix that triggers the rule. */
    private const string MERCURE_ENV_PREFIX = 'MERCURE_';

    /**
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                     reading Mercure env vars is permitted
     *                                     (the settings factory, config propagation,
     *                                     and worker launcher).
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

        // Only flag string literals starting with MERCURE_.
        if (!\str_starts_with($arg->value, self::MERCURE_ENV_PREFIX)) {
            return [];
        }

        // Allow the approved classes.
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Direct access to Mercure environment variable (%s) via getenv() is not allowed. '
                . 'Mercure settings are resolved once by MercureSettingsFactory from Config; '
                . 'inject MercureSettings instead of reading env vars directly.',
                $arg->value,
            ))
                ->identifier('mercure.directEnvAccess')
                ->line($node->getStartLine())
                ->build(),
        ];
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
