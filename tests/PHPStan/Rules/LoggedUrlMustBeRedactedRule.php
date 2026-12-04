<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags a logger call (or a `Result::…Failure()` message) that interpolates a
 * URL-shaped expression without passing it through
 * {@see \App\Core\Net\UrlRedactor::redact()}.
 *
 * Servarr accepts `?apikey=`, Plex accepts `?X-Plex-Token=`, and a sender may still put
 * an app token in `?token=`. So a URL in this app routinely carries a live credential.
 * `HttpClient::request()` logged the raw URL on every call, which put the operator's
 * Sonarr API key in plaintext in `logs/` roughly fifty times per page load. Logs are
 * the one artifact that gets pasted into a bug report unread, so the leak travels.
 *
 * The rule is deliberately name-based rather than type-based: a URL is a `string`,
 * indistinguishable from any other string to the type system, so the variable's name
 * is the only signal available. That makes it a lint, not a proof. It catches the
 * shape the leak actually took (`$url`, `$uri`, `$endpoint`) and leaves an author who
 * genuinely has no secret free to rename or redact anyway (redacting a URL without
 * one is a no-op).
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class LoggedUrlMustBeRedactedRule implements Rule
{
    /** Logger methods that write their argument somewhere durable. */
    private const array LOG_METHODS = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency',
    ];

    /**
     * Variable/property names treated as carrying a URL, in both house casings:
     * snake/whole-word (`$url`, `$request_url`) and camel (`$baseUrl`, `$requestUri`).
     *
     * The camel half is deliberately case-SENSITIVE on the capital: a case-insensitive
     * `[a-z]url$` would match `$curl`, which is a handle, not an address.
     */
    private const string URL_NAME_PATTERN = '/(?i:(?:^|_)(?:url|uri|endpoint)s?$)|(?:[a-z0-9](?:Url|Uri|Endpoint)s?$)/';

    private const string REDACTOR_CLASS = 'App\\Core\\Net\\UrlRedactor';

    /**
     * @param string[] $loggerInterfaces FQCNs whose methods count as logging.
     * @param string[] $resultClasses FQCNs whose static failure factories carry a logged message.
     * @param string[] $allowlistedClasses FQCNs exempt from the rule.
     */
    public function __construct(
        private readonly array $loggerInterfaces = [],
        private readonly array $resultClasses = [],
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof MethodCall && !$node instanceof StaticCall) {
            return [];
        }
        if ($this->isAllowlisted($scope)) {
            return [];
        }
        if (!$this->isLoggingSink($node, $scope)) {
            return [];
        }

        foreach ($node->getArgs() as $arg) {
            if ($this->containsUnredactedUrl($arg->value, $scope, false)) {
                return [
                    RuleErrorBuilder::message(
                        'A URL is written to the log without UrlRedactor::redact(). URLs in this app carry '
                        . 'credentials (?apikey=, ?token=, ?X-Plex-Token=), so a raw one lands in logs/ in '
                        . 'plaintext. Wrap it: UrlRedactor::redact($url). See App\\Core\\Net\\UrlRedactor.',
                    )
                        ->identifier('logging.unredactedUrl')
                        ->line($node->getStartLine())
                        ->build(),
                ];
            }
        }

        return [];
    }

    /**
     * True when this call's arguments end up in a log line: a logger method, or a
     * `Result` failure factory (every Result message is logged before it dies).
     */
    private function isLoggingSink(MethodCall|StaticCall $node, Scope $scope): bool
    {
        if (!$node->name instanceof Identifier) {
            return false;
        }
        $method = \strtolower($node->name->toString());

        if ($node instanceof StaticCall) {
            if (!$node->class instanceof Name) {
                return false;
            }

            return \in_array($scope->resolveName($node->class), $this->resultClasses, true)
                && \str_contains($method, 'failure');
        }

        if (!\in_array($method, self::LOG_METHODS, true)) {
            return false;
        }

        $callerType = $scope->getType($node->var);
        foreach ($this->loggerInterfaces as $loggerInterface) {
            if ((new ObjectType($loggerInterface))->isSuperTypeOf($callerType)->yes()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walks the expression for a URL-shaped variable that is not inside a
     * `UrlRedactor::redact()` call. `$insideRedactor` is carried down the tree so a
     * redacted URL nested in a `sprintf()`/concatenation still counts as covered.
     */
    private function containsUnredactedUrl(Node $node, Scope $scope, bool $insideRedactor): bool
    {
        if (!$insideRedactor && $this->isUrlExpression($node)) {
            return true;
        }

        $insideRedactor = $insideRedactor || $this->isRedactorCall($node, $scope);

        foreach ($node->getSubNodeNames() as $subNodeName) {
            /** @var mixed $subNode */
            $subNode = $node->{$subNodeName};
            foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof Node && $this->containsUnredactedUrl($child, $scope, $insideRedactor)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isUrlExpression(Node $node): bool
    {
        if ($node instanceof Variable && \is_string($node->name)) {
            return \preg_match(self::URL_NAME_PATTERN, $node->name) === 1;
        }
        if ($node instanceof PropertyFetch && $node->name instanceof Identifier) {
            return \preg_match(self::URL_NAME_PATTERN, $node->name->toString()) === 1;
        }

        return false;
    }

    private function isRedactorCall(Node $node, Scope $scope): bool
    {
        return $node instanceof StaticCall
            && $node->class instanceof Name
            && $scope->resolveName($node->class) === self::REDACTOR_CLASS;
    }

    private function isAllowlisted(Scope $scope): bool
    {
        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return false;
        }

        return \in_array($classReflection->getName(), $this->allowlistedClasses, true);
    }
}
