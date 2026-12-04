<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a parameter whose name says it carries a credential but which is missing
 * {@see \SensitiveParameter}.
 *
 * PHP 8.2+ replaces an attributed argument with `(Sensitive Parameter)` in exception
 * traces, `debug_backtrace()`, and `debug_print_backtrace()`. Without the attribute a
 * thrown exception. Or `Logger::logThrowable()`. Writes the live value into `logs/`:
 * the login password, a Plex/Jellyfin token, a Servarr API key, a Mercure JWT. Logs
 * are the artifact an operator pastes into a bug report unread, so the leak travels.
 *
 * The rule is name-based: a credential is a `string` (or an object wrapping one),
 * indistinguishable from any other string to the type system. The parameter's name
 * is the signal (`$password`, `$apiKey`, `$jwt`, `$token` for a bearer, and any
 * name ending in `Token`. `$sessionToken`, `$refreshToken`, `$csrfToken`). Booleans
 * named after a secret (`$hasApiKey`, `$settingPassword`) are not values and are
 * skipped. A `$token` / `$instanceToken` / `$processToken` that is a lease, a path
 * segment, or a search-query atom is allowlisted in phpstan.neon. Those names are
 * coincidental, not credentials. `HttpClient`'s `$headers` is a special case: every
 * Servarr/Plex/Jellyfin call puts the live key in that array, so the deepest frame
 * of every outbound request would otherwise keep the secret.
 *
 * @implements Rule<Node>
 */
final class SensitiveParameterMustBeAttributedRule implements Rule
{
    /**
     * Parameter names (lowercased) that are themselves a credential. Suffix matching
     * below covers `$mercurePublisherJwt` / `$newPassword` without listing every
     * spelling.
     *
     * `key` and `hash` are deliberately absent: most `$key`s are settings keys and
     * most `$hash`es are content hashes. Name the parameter after the secret
     * (`$jwtKey`, `$passwordHash`) so the rule can see it.
     *
     * @var list<string>
     */
    private const array EXACT_NAMES = [
        'password',
        'passwd',
        'pwd',
        'plaintext',
        'apikey',
        'api_key',
        'secret',
        'jwt',
        'bearer',
        'token',
        'presentedtoken',
        'passwordhash',
        'publisherkey',
        'subscriberkey',
        'publisherjwtkey',
        'subscriberjwtkey',
        'jwtkey',
        'secretkey',
        'authtoken',
        'accesstoken',
        'plextoken',
        'apitoken',
        'bearertoken',
        'confirmation',
        // ServarrCoverClient::httpFetch. The only URL that may carry ?apikey=.
        'urlwithkey',
    ];

    /**
     * @var list<string>
     */
    private const array SUFFIXES = [
        'password',
        'passwordhash',
        'apikey',
        'secret',
        'jwt',
        'jwtkey',
        'token',
    ];

    /**
     * Classes whose `$headers` argument routinely carries a live credential
     * (`X-Api-Key`, `X-Plex-Token`, `Authorization`). A generic `$headers` elsewhere
     * is usually a Content-Type list, not a secret.
     */
    private const string HTTP_CLIENT_CLASS = 'App\\Core\\Http\\HttpClient';

    /**
     * @param string[] $allowlistedMethods `ClassName::methodName` entries whose
     *        secret-shaped parameter names are coincidental (lease tokens, path
     *        segments, search-query atoms) rather than credentials.
     */
    public function __construct(
        private readonly array $allowlistedMethods = [],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof ClassMethod
            && !$node instanceof Function_
            && !$node instanceof Closure
            && !$node instanceof ArrowFunction
        ) {
            return [];
        }
        if (!$this->inApp($scope)) {
            return [];
        }
        // Parameters are visited as part of the signature, not the body, so
        // `$scope->getFunction()` is null on a Param node. Key off the method
        // (or skip allowlisting for closures. Those `$token`s are credentials).
        if ($this->isAllowlistedMethod($node, $scope)) {
            return [];
        }

        $className = $scope->getClassReflection()?->getName();

        $errors = [];
        foreach ($node->params as $param) {
            if (!$param->var instanceof Node\Expr\Variable || !\is_string($param->var->name)) {
                continue;
            }
            $name = $param->var->name;
            if (!$this->isSecretParameterName($name, $className)) {
                continue;
            }
            if ($this->isBooleanParam($param)) {
                continue;
            }
            if ($this->hasSensitiveParameterAttribute($param)) {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(\sprintf(
                'Parameter $%s is named for a credential but is missing #[\\SensitiveParameter]. '
                . 'Without the attribute a stack trace (exception, debug_backtrace, logThrowable) '
                . 'writes the live value into logs/. Mark it: #[\\SensitiveParameter] $%s. '
                . 'See CODING_STANDARDS.md "Secrets".',
                $name,
                $name,
            ))
                ->identifier('security.missingSensitiveParameter')
                ->line($param->getStartLine())
                ->build();
        }

        return $errors;
    }

    private function isSecretParameterName(string $name, ?string $className): bool
    {
        $lower = \strtolower($name);
        if ($className === self::HTTP_CLIENT_CLASS && $lower === 'headers') {
            return true;
        }
        if (\in_array($lower, self::EXACT_NAMES, true)) {
            return true;
        }
        foreach (self::SUFFIXES as $suffix) {
            if ($lower !== $suffix && \str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function isBooleanParam(Param $param): bool
    {
        $type = $param->type;
        if ($type instanceof NullableType) {
            $type = $type->type;
        }

        return $type instanceof Identifier && \strtolower($type->name) === 'bool';
    }

    private function hasSensitiveParameterAttribute(Param $param): bool
    {
        foreach ($param->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                if ($this->isSensitiveParameterName($attr->name)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isSensitiveParameterName(Name $name): bool
    {
        $resolved = $name->toString();

        return $resolved === 'SensitiveParameter'
            || $resolved === '\\SensitiveParameter'
            || \str_ends_with($resolved, '\\SensitiveParameter');
    }

    private function isAllowlistedMethod(
        ClassMethod|Function_|Closure|ArrowFunction $node,
        Scope $scope,
    ): bool {
        if (!$node instanceof ClassMethod) {
            return false;
        }
        $class = $scope->getClassReflection();
        if ($class === null) {
            return false;
        }

        return \in_array($class->getName() . '::' . $node->name->toString(), $this->allowlistedMethods, true);
    }

    /**
     * Production code under `App\`, including file-scope view templates that have no
     * class (they still live under `src/Web/Views`). Test fixtures opt in by living
     * in an `App\` namespace; `Tests\` is out of scope.
     */
    private function inApp(Scope $scope): bool
    {
        $class = $scope->getClassReflection();
        if ($class !== null) {
            return \str_starts_with($class->getName(), 'App\\');
        }

        $namespace = $scope->getNamespace();
        if ($namespace !== null && \str_starts_with($namespace, 'App\\')) {
            return true;
        }

        return SourceTree::relativePath($scope->getFile()) !== null;
    }
}
