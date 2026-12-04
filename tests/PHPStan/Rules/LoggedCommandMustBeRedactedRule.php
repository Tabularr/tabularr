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
 * command-shaped expression without passing it through
 * {@see \App\Core\Process\CommandRedactor::redact()}.
 *
 * The sibling of {@see LoggedUrlMustBeRedactedRule} for the other shape a secret
 * travels in. A detached child starts with an empty environment, so a launcher hands
 * its credentials forward as a `NAME='value' ` prefix on the command it shells out.
 * and `TaskWorkerLauncher` logged that command verbatim, putting the Mercure
 * publisher JWT key in plaintext in the production `app.log`, `index.log` and
 * `scheduler.log` on every single worker spawn.
 *
 * Like the URL rule this is deliberately name-based rather than type-based: a
 * command is a `string`, indistinguishable from any other string to the type system.
 * That makes it a lint, not a proof. And an author whose command genuinely carries
 * no credential is free to redact anyway, because redacting a command without an env
 * prefix is a no-op.
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class LoggedCommandMustBeRedactedRule implements Rule
{
    /** Logger methods that write their argument somewhere durable. */
    private const array LOG_METHODS = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency',
    ];

    /**
     * Variable/property names treated as carrying a shell command, in both house
     * casings: snake/whole-word (`$command`, `$full_command`) and camel
     * (`$fullCommand`, `$probeCmd`).
     *
     * Whole-word on the snake half so `$commandName`. The Servarr *command* to run,
     * a bare identifier like `RescanMovie` is not swallowed; it is not a shell
     * command and carries nothing.
     */
    private const string COMMAND_NAME_PATTERN = '/(?i:(?:^|_)(?:command|cmd|commandline)s?$)|(?:[a-z0-9](?:Command|Cmd|CommandLine)s?$)/';

    private const string REDACTOR_CLASS = 'App\\Core\\Process\\CommandRedactor';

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
            if ($this->containsUnredactedCommand($arg->value, $scope, false)) {
                return [
                    RuleErrorBuilder::message(
                        'A shell command is written to the log without CommandRedactor::redact(). A '
                        . 'launcher forwards credentials to a detached child as a NAME=value prefix on '
                        . 'the command, so a raw one lands in logs/ in plaintext. Wrap it: '
                        . 'CommandRedactor::redact($command). See App\\Core\\Process\\CommandRedactor.',
                    )
                        ->identifier('logging.unredactedCommand')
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
     * Walks the expression for a command-shaped variable that is not inside a
     * `CommandRedactor::redact()` call. `$insideRedactor` is carried down the tree so a
     * redacted command nested in a `sprintf()`/array/concatenation still counts as covered.
     */
    private function containsUnredactedCommand(Node $node, Scope $scope, bool $insideRedactor): bool
    {
        if (!$insideRedactor && $this->isCommandExpression($node, $scope)) {
            return true;
        }

        $insideRedactor = $insideRedactor || $this->isRedactorCall($node, $scope);

        foreach ($node->getSubNodeNames() as $subNodeName) {
            /** @var mixed $subNode */
            $subNode = $node->{$subNodeName};
            foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof Node && $this->containsUnredactedCommand($child, $scope, $insideRedactor)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A command-shaped NAME whose value is actually a string.
     *
     * The type check is what the URL rule could not have: a URL is always a `string`,
     * so there the name was the only signal. Here the dominant false positive is
     * `$this->execCommand`, the injected {@see \App\Core\Process\CommandExecutor} that
     * every media processor logs the *output* and *return code* of. A
     * `$this->execCommand->output()` call is not a command reaching a log, and the
     * object type says so. Name narrows, type confirms; both must agree.
     */
    private function isCommandExpression(Node $node, Scope $scope): bool
    {
        if ($node instanceof Variable && \is_string($node->name)) {
            $matchesName = \preg_match(self::COMMAND_NAME_PATTERN, $node->name) === 1;
        } elseif ($node instanceof PropertyFetch && $node->name instanceof Identifier) {
            $matchesName = \preg_match(self::COMMAND_NAME_PATTERN, $node->name->toString()) === 1;
        } else {
            return false;
        }

        return $matchesName && $scope->getType($node)->isString()->yes();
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
