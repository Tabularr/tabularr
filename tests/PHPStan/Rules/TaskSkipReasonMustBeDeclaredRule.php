<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClassMethodsNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Holds a task's own reasons for leaving a file as it was to the constants it declares, so
 * its manual page can list every reason the task monitor can show.
 *
 * Two checks:
 *
 * - `undeclared`: a reason passed to `ItemResult::unchanged()`, `skipped()`,
 *   `skippedReason()` or `skippedFile()`, to `ProcessOutcome::unchanged()`, to `withReport()`
 *   on `ProcessOutcome::skipped()`, or to `$this->skippedItem()` is not a `TaskSkip`. It
 *   applies to every class under the covered namespaces except the engine's, which words
 *   its own reasons as `FileReport::REASON_*`.
 * - `TaskSkip::of()` in a class under the covered namespaces, the engine's included, takes
 *   `self::NAME`, `static::NAME` or `parent::NAME` from a class that extends the batch
 *   processor. The constant is a string carrying `#[SkipReason]` with a
 *   `when` sentence, the text is in sentence case with no trailing period, and the call
 *   names a value for each `{name}` placeholder and for nothing else.
 * - `TaskSkip::fromNotes()` takes its general reason the same way, and that reason holds the
 *   `{count}` and `{reasons}` placeholders `fromNotes()` fills, because a general reason stands
 *   only where the notes give different causes and then says how many parts were left and for
 *   how many causes (`taskSkip.general`).
 *
 * @implements Rule<ClassMethodsNode>
 */
final class TaskSkipReasonMustBeDeclaredRule implements Rule
{
    /** The `ItemResult` methods whose first argument is the reason. */
    private const array ITEM_RESULT_METHODS = ['unchanged', 'skipped', 'skippedReason', 'skippedFile'];

    /** The placeholders `TaskSkip::fromNotes()` fills itself. */
    private const array FROM_NOTES_PLACEHOLDERS = ['count', 'reasons'];

    /** The class names a constant fetch may use, which keep the reason on the task. */
    private const array OWN_CLASS_NAMES = ['self', 'static', 'parent'];

    /**
     * @param list<string> $coveredNamespacePrefixes
     * @param list<string> $engineNamespacePrefixes the engine, which words its own reasons
     */
    public function __construct(
        private readonly string $skipClass,
        private readonly string $attributeClass,
        private readonly string $itemResultClass,
        private readonly string $outcomeClass,
        private readonly string $baseProcessorClass,
        private readonly array  $coveredNamespacePrefixes,
        private readonly array  $engineNamespacePrefixes,
    ) {}

    public function getNodeType(): string
    {
        return ClassMethodsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassMethodsNode);

        $class   = $node->getClassReflection();
        $name    = $class->getName();
        $inApp   = $this->startsWithAny($name, $this->coveredNamespacePrefixes);
        $covered = $inApp && !$this->startsWithAny($name, $this->engineNamespacePrefixes);
        $isTask  = \in_array($this->baseProcessorClass, $class->getParentClassesNames(), true);

        $errors = [];
        foreach ($node->getMethodCalls() as $methodCall) {
            $call      = $methodCall->getNode();
            $callScope = $methodCall->getScope();
            if (!$call instanceof Expr\CallLike || $call->isFirstClassCallable()) {
                continue;
            }
            if ($call instanceof StaticCall && ($this->isCallTo($call, $this->skipClass, 'of', $callScope) || $this->isCallTo($call, $this->skipClass, 'fromNotes', $callScope))) {
                if ($inApp) {
                    array_push($errors, ...$this->checkConstruction($call, $callScope, $class, $isTask));
                }
                continue;
            }
            $reason = $covered ? $this->reasonArgument($call, $callScope) : null;
            if ($reason === null || (new ObjectType($this->skipClass))->isSuperTypeOf($callScope->getType($reason))->yes()) {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(\sprintf(
                '%s gives a reason that is not a declared constant. Declare it as a string constant carrying #[SkipReason] and pass TaskSkip::of(self::NAME), so the task\'s manual page lists it.',
                $name,
            ))->identifier('taskSkip.undeclared')->line($call->getStartLine())->build();
        }

        return $errors;
    }

    /**
     * @param list<string> $prefixes
     */
    private function startsWithAny(string $class, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** The argument that carries the reason, or null for a call that takes none. */
    private function reasonArgument(Expr\CallLike $call, Scope $scope): ?Expr
    {
        $takesReason = match (true) {
            $call instanceof StaticCall => \in_array($this->methodName($call->name), self::ITEM_RESULT_METHODS, true)
                && $this->isCallTo($call, $this->itemResultClass, $this->methodName($call->name), $scope)
                || $this->isCallTo($call, $this->outcomeClass, 'unchanged', $scope),
            $call instanceof MethodCall => $this->methodName($call->name) === 'withReport'
                && $call->var instanceof StaticCall && $this->isCallTo($call->var, $this->outcomeClass, 'skipped', $scope)
                || $this->methodName($call->name) === 'skippedItem'
                && $call->var instanceof Variable && $call->var->name === 'this',
            default => false,
        };

        return $takesReason ? ($call->getArgs()[0]->value ?? null) : null;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkConstruction(StaticCall $call, Scope $scope, ClassReflection $class, bool $isTask): array
    {
        $line = $call->getStartLine();
        if (!$isTask) {
            return [$this->error(
                'TaskSkip::of() is called in %s, which is not a task. The manual page lists the reasons a task and its parents declare, so build the reason in the task.',
                [$class->getName()],
                'notInTask',
                $line,
            )];
        }

        $args  = $call->getArgs();
        $fetch = $args[0]->value ?? null;
        if (!$fetch instanceof ClassConstFetch || !$fetch->class instanceof Name || !$fetch->name instanceof Identifier
            || !\in_array($fetch->class->toLowerString(), self::OWN_CLASS_NAMES, true)) {
            return [$this->error(
                'TaskSkip::of() in %s takes something other than the task\'s own constant. Pass self::NAME, where NAME is a string constant carrying #[SkipReason].',
                [$class->getName()],
                'notConstant',
                $line,
            )];
        }

        $owner = $fetch->class->toLowerString() === 'parent' ? $class->getParentClass() : $class;
        $constantName = $fetch->name->toString();
        if ($owner === null || !$owner->hasConstant($constantName)) {
            return [];
        }
        $constant = $owner->getConstant($constantName);
        $label    = $constant->getDeclaringClass()->getName() . '::' . $constantName;

        $attribute = null;
        foreach ($constant->getAttributes() as $candidate) {
            if ($candidate->getName() === $this->attributeClass) {
                $attribute = $candidate;
            }
        }
        if ($attribute === null) {
            return [$this->error('%s is passed to TaskSkip::of() but carries no #[SkipReason]. Add it, with the sentence that says when the task gives the reason.', [$label], 'notDeclared', $line)];
        }

        $errors = [];
        $whens  = ($attribute->getArgumentTypes()['when'] ?? null)?->getConstantStrings() ?? [];
        $when   = \count($whens) === 1 ? trim($whens[0]->getValue()) : '';
        if ($when === '' || !str_ends_with($when, '.')) {
            $errors[] = $this->error('%s\'s #[SkipReason] needs a when that ends in a period.', [$label], 'when', $line);
        }

        // A typed constant's value type is its declared type, so the text is read from the
        // literal it holds.
        $value = $constant->getValueExpr();
        if (!$value instanceof String_) {
            $errors[] = $this->error('%s is not a string literal, so it cannot be a skip reason.', [$label], 'notString', $line);

            return $errors;
        }
        $text = $value->value;
        // A name the reason opens with is written between asterisks, which the report turns into
        // the name's mark, so the capital is the one after the asterisk.
        if (preg_match('/^\*?(\p{Lu}|\p{N}|\{)/u', $text) !== 1 || str_ends_with($text, '.')) {
            $errors[] = $this->error('%s is shown as a report, so it starts with a capital, a digit or a placeholder and ends with no period.', [$label], 'prose', $line);
        }

        $placeholders = preg_match_all('/\{([a-z][a-zA-Z0-9]*)\}/', $text, $matches) > 0 ? array_unique($matches[1]) : [];
        $named = [];
        $fromNotes = $this->methodName($call->name) === 'fromNotes';
        if ($fromNotes) {
            if (array_diff(self::FROM_NOTES_PLACEHOLDERS, $placeholders) !== []) {
                $errors[] = $this->error('%s is the general reason of TaskSkip::fromNotes(), which stands only where the notes give different causes, so it says how many parts were left and for how many causes with {count} and {reasons}.', [$label], 'general', $line);
            }
            $named = array_values(array_intersect(self::FROM_NOTES_PLACEHOLDERS, $placeholders));
        }
        foreach (\array_slice($args, $fromNotes ? 2 : 1) as $arg) {
            if ($arg->name === null || $arg->unpack) {
                $errors[] = $this->error('TaskSkip::of(%s) passes a value without a name. Name each value after its placeholder.', [$label], 'placeholder', $line);
                continue;
            }
            $named[] = $arg->name->toString();
        }
        foreach (array_diff($placeholders, $named) as $missing) {
            $errors[] = $this->error('TaskSkip::of(%s) leaves {%s} unfilled. Pass %s: with its value.', [$label, $missing, $missing], 'placeholder', $line);
        }
        foreach (array_diff($named, $placeholders) as $extra) {
            $errors[] = $this->error('TaskSkip::of(%s) passes %s, which the reason has no placeholder for.', [$label, $extra], 'placeholder', $line);
        }

        return $errors;
    }

    private function isCallTo(StaticCall $call, string $class, string $method, Scope $scope): bool
    {
        return $call->class instanceof Name
            && $scope->resolveName($call->class) === $class
            && $this->methodName($call->name) === $method;
    }

    private function methodName(Node $name): string
    {
        return $name instanceof Identifier ? $name->toString() : '';
    }

    /**
     * @param list<string> $values
     */
    private function error(string $message, array $values, string $check, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf($message, ...$values))
            ->identifier('taskSkip.' . $check)
            ->line($line)
            ->build();
    }
}
