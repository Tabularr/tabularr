<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags a log/Result message whose literal (or first concatenation operand)
 * starts with `[`. Identity belongs in the category parameter / withCategory().
 *
 * Inspects the `message` / `messages` named argument when present; otherwise
 * the positional message argument. Named args that are not those two names
 * are ignored (they are not the message).
 *
 * @implements Rule<Node>
 */
final class NoBracketPrefixInLogMessageRule implements Rule
{
    private const string MESSAGE = 'Log/Result messages must not embed a [Category] prefix — pass it as the category parameter / withCategory().';

    /** @var list<string> */
    private const array LOGGER_METHODS = ['debug', 'verbose', 'info', 'notice', 'warning', 'error', 'log'];

    /** @var list<string> */
    private const array RESULT_FACTORIES = [
        'success', 'successWithArray', 'successWithInt', 'successWithBool', 'successWithObject',
        'noOp', 'failure', 'commandFailure', 'databaseFailure', 'databaseReadOnlyFailure',
        'dependencyFailure', 'fileNotFoundFailure', 'fileSizeFailure', 'fileSystemFailure',
        'invalidArgumentFailure', 'invalidFileExtensionFailure', 'invalidJsonFailure',
        'invalidMetadataFailure', 'logicFailure', 'parsingFailure', 'runtimeFailure',
        'unexpectedValueFailure', 'fileInUseNoOp', 'dryRunNoOp',
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof MethodCall) {
            return $this->checkLoggerCall($node, $scope);
        }
        if ($node instanceof StaticCall) {
            return $this->checkResultFactory($node, $scope);
        }

        return [];
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function checkLoggerCall(MethodCall $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier) {
            return [];
        }
        $method = $node->name->toString();
        if (!in_array($method, self::LOGGER_METHODS, true)) {
            return [];
        }
        $type = $scope->getType($node->var);
        if (!(new ObjectType('App\\Core\\Logging\\LoggerInterface'))->isSuperTypeOf($type)->yes()
            && !(new ObjectType('App\\Core\\Logging\\Logger'))->isSuperTypeOf($type)->yes()) {
            return [];
        }

        $messageArg = $this->messageArg($node->args, $method === 'log' ? 1 : 0);
        if ($messageArg === null) {
            return [];
        }

        return $this->flagIfPrefixed($messageArg, $node);
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function checkResultFactory(StaticCall $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier) {
            return [];
        }
        $method = $node->name->toString();
        if (!in_array($method, self::RESULT_FACTORIES, true)) {
            return [];
        }
        if (!$node->class instanceof Node\Name || strtolower($node->class->getLast()) !== 'result') {
            return [];
        }

        $messageArg = $this->messageArg($node->args, 0);
        if ($messageArg === null) {
            return [];
        }

        return $this->flagIfPrefixed($messageArg, $node);
    }

    /**
     * @param array<Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args
     */
    private function messageArg(array $args, int $positionalIndex): ?Arg
    {
        foreach ($args as $arg) {
            if (!$arg instanceof Arg || $arg->name === null) {
                continue;
            }
            $name = $arg->name->toString();
            if ($name === 'message' || $name === 'messages') {
                return $arg;
            }
        }

        $position = 0;
        foreach ($args as $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }
            if ($arg->name !== null) {
                continue;
            }
            if ($position === $positionalIndex) {
                return $arg;
            }
            $position++;
        }

        return null;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function flagIfPrefixed(Arg $arg, Node $node): array
    {
        $expr = $arg->value;
        $literal = null;
        if ($expr instanceof String_) {
            $literal = $expr->value;
        } elseif ($expr instanceof Node\Expr\BinaryOp\Concat) {
            if ($expr->left instanceof String_) {
                $literal = $expr->left->value;
            }
        }
        if ($literal === null || !str_starts_with($literal, '[')) {
            return [];
        }

        $line = $arg->getStartLine();
        if ($line < 1) {
            $line = $node->getStartLine() > 0 ? $node->getStartLine() : 1;
        }

        return [
            RuleErrorBuilder::message(self::MESSAGE)
                ->identifier('logging.noBracketPrefix')
                ->line($line)
                ->build(),
        ];
    }
}
