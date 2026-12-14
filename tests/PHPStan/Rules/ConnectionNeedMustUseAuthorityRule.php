<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a string in `src/` that says by hand what connection a piece of work needs, such as
 * "Needs a media server", outside `ConnectionNeed`, which words it.
 *
 * Whether a schedule, a feature, a notification event, or a row of Setup has the connection it
 * needs is `ProviderAvailability::meets()`' answer, and what a page says while it does not is
 * `ProviderAvailability::unmetSentence()`. A page that writes the sentence itself also decides by
 * itself when to show it, which is how Setup once said "Needs a media server" under a file count
 * one step after the folders were counted. The rule reads the classes of `App\` and the view
 * templates under `src/Web/Views`, which have no namespace. A docblock is no string, so it may
 * quote the sentence.
 *
 * A sentence joined from pieces is read whole: a concatenation is read with each piece whose
 * value PHPStan knows, such as a literal or a constant, in its place, and a call such as
 * `sprintf()` by the value PHPStan gives its result. A piece whose value is known only at run
 * time, such as `'Needs a ' . $role`, cannot be read, so the rule cannot see such a sentence. Each
 * sentence is reported once, at the smallest expression that holds it whole.
 *
 * @implements Rule<Expr>
 */
final class ConnectionNeedMustUseAuthorityRule implements Rule
{
    /** The class that words every need. */
    public const string AUTHORITY = 'App\Connections\Registry\ConnectionNeed';

    /** A sentence that says what connection a piece of work needs, which `ConnectionNeedsAreReadFromOneAnswerTest` also looks for in the scripts. */
    public const string NEED = '/\bNeeds\s+an?\s+(?:media\s+manager|media\s+server|metadata\s+provider|subtitle\s+manager|encoder)\b/i';

    /** What stands in a joined sentence for a piece whose value is not known, which no word matches. */
    private const string UNKNOWN = "\0";

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof Node\Scalar && !$node instanceof Concat && !$node instanceof FuncCall) {
            return [];
        }
        $text = match (true) {
            $node instanceof Concat => self::spells(self::joined($node->left, $scope)) || self::spells(self::joined($node->right, $scope)) ? null : self::joined($node, $scope),
            $node instanceof FuncCall => self::anyArgumentSpells($node, $scope) ? null : self::known($node, $scope),
            default => self::textOf($node),
        };
        if ($text === null || !self::spells($text) || !self::isChecked($scope)) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'What a piece of work needs is worded by hand. Give it a ConnectionNeed and show ProviderAvailability::unmetSentence(), which decides when it is said.',
        )->identifier('connection.needSpelled')->build()];
    }

    private static function spells(?string $text): bool
    {
        return $text !== null && preg_match(self::NEED, $text) === 1;
    }

    /** A concatenation read whole, with each piece whose value is not known as {@see UNKNOWN}. */
    private static function joined(Expr $expr, Scope $scope): string
    {
        if ($expr instanceof Concat) {
            return self::joined($expr->left, $scope) . self::joined($expr->right, $scope);
        }

        return self::textOf($expr) ?? self::known($expr, $scope) ?? self::UNKNOWN;
    }

    /** The one value PHPStan knows the expression has, or null when it knows none or several. */
    private static function known(Expr $expr, Scope $scope): ?string
    {
        $values = $scope->getType($expr)->getConstantStrings();

        return count($values) === 1 ? $values[0]->getValue() : null;
    }

    /** Whether an argument of the call already holds the sentence, so the argument is reported in its place. */
    private static function anyArgumentSpells(FuncCall $call, Scope $scope): bool
    {
        foreach ($call->getArgs() as $arg) {
            if (self::spells(self::joined($arg->value, $scope))) {
                return true;
            }
        }

        return false;
    }

    private static function textOf(Node $node): ?string
    {
        if ($node instanceof String_) {
            return $node->value;
        }
        if (!$node instanceof InterpolatedString) {
            return null;
        }
        $text = '';
        foreach ($node->parts as $part) {
            $text .= $part instanceof InterpolatedStringPart ? $part->value : ' ';
        }

        return $text;
    }

    private static function isChecked(Scope $scope): bool
    {
        if ($scope->getClassReflection()?->getName() === self::AUTHORITY) {
            return false;
        }
        $namespace = $scope->getNamespace() ?? '';

        return str_starts_with($namespace . '\\', 'App\\')
            || str_contains(str_replace('\\', '/', $scope->getFile()), '/src/Web/Views/');
    }
}
