<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogRecord;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Requires derived class categories or declared channels at logging boundaries and their forwarding APIs.
 *
 * @implements Rule<Node>
 */
final class LogCategoryMustBeDeclaredRule implements Rule
{
    private const string MESSAGE = 'Log categories use LogCategory::forClass(), a LogChannel constant or a ConsoleLabel constant, never an arbitrary string.';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (str_starts_with($scope->getNamespace() ?? '', 'Tests\\')) {
            return [];
        }
        if ($node instanceof Node\Param && $node->var instanceof Expr\Variable
            && in_array($node->var->name, ['category', 'logCategory'], true)
            && $node->default !== null
            && !in_array($scope->getClassReflection()?->getName(), [
                'App\\Tasks\\Contracts\\Task',
                'App\\Tasks\\Execution\\Models\\TaskDefinition',
            ], true)
            && !$this->isDeclared($node->default, $scope)) {
            return [RuleErrorBuilder::message(self::MESSAGE)
                ->identifier('logging.categoryMustBeDeclared')
                ->line($node->default->getStartLine())
                ->build()];
        }
        if ($node instanceof New_ && $node->class instanceof Name
            && $scope->resolveName($node->class) === LogRecord::class) {
            return $this->checkArguments($node->args, ['category' => 5], $scope);
        }
        if (!$node instanceof MethodCall && !$node instanceof StaticCall) {
            return [];
        }
        if (!$node->name instanceof Identifier || $node->isFirstClassCallable()) {
            return [];
        }
        $type = $node instanceof StaticCall
            ? ($node->class instanceof Name ? $scope->resolveTypeByName($node->class) : $scope->getType($node->class))
            : $scope->getType($node->var);
        $method = $node->name->toString();
        if (!$type->hasMethod($method)->yes()) {
            return [];
        }
        $reflection = $type->getMethod($method, $scope);
        if (!str_starts_with($reflection->getDeclaringClass()->getName(), 'App\\')) {
            return [];
        }
        $parameters = ParametersAcceptorSelector::selectFromArgs($scope, $node->getArgs(), $reflection->getVariants())->getParameters();
        $categories = [];
        foreach ($parameters as $index => $parameter) {
            if (in_array($parameter->getName(), ['category', 'logCategory'], true)) {
                $categories[$parameter->getName()] = $index;
            }
        }

        return $this->checkArguments($node->args, $categories, $scope);
    }

    /**
     * @param array<Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args
     * @param array<string, int> $categories
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function checkArguments(array $args, array $categories, Scope $scope): array
    {
        $errors = [];
        foreach ($args as $index => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                continue;
            }
            $isCategory = $arg->name !== null
                ? isset($categories[$arg->name->toString()])
                : in_array($index, $categories, true);
            if (!$isCategory || $this->isDeclared($arg->value, $scope)) {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(self::MESSAGE)
                ->identifier('logging.categoryMustBeDeclared')
                ->line($arg->getStartLine())
                ->build();
        }

        return $errors;
    }

    /** Allows dynamic forwarding while rejecting literals, literal variables and local string constants. */
    private function isDeclared(Expr $value, Scope $scope): bool
    {
        if ($value instanceof ClassConstFetch && $value->class instanceof Name
            && $value->name instanceof Identifier && $value->name->toString() !== 'class'
            && in_array($scope->resolveName($value->class), [LogChannel::class, ConsoleLabel::class], true)) {
            return true;
        }
        if ($value instanceof StaticCall && $value->class instanceof Name
            && $scope->resolveName($value->class) === LogCategory::class
            && $value->name instanceof Identifier && $value->name->toString() === 'forClass') {
            return true;
        }
        $type = $scope->getType($value);

        return $type->getConstantStrings() === [] && !$type->isClassString()->yes();
    }
}
