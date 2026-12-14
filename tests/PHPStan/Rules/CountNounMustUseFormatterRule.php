<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Ternary;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a noun chosen by a count outside `CountFormatter`, which owns "1 file" and "3 files".
 *
 * A choice is a ternary whose condition compares a value with the integer 1, by `===`, `!==`,
 * `==`, `!=`, `>` or `<=`, or with the integer 2, by `>=` or `<`, on either side, and whose two
 * branches are one noun's singular and plural. The branches' literal text is compared after their
 * common start and end are cut, with a computed part, such as a variable, standing as one unknown
 * piece, so `'file'` and `'files'`, `'' ` and `'s'`, `'1 entry'` and `$n . ' entries'`,
 * `'Copied 1 row.'` and `'Copied ' . $n . ' rows.'`, `$noun` and `$noun . 's'`, and
 * `'The subtitle file '` and `'The subtitle files '` are each a choice. A choice between two
 * values the code does not spell, such as `$count === 1 ? $one : $many`, is a private copy of
 * the formatter's own rule and is flagged too. Verbs and pronouns that follow a count, such as
 * "is" and "are", are agreement rather than a counted noun and are left alone.
 *
 * `App\Core\Utils\CountFormatter` is exempt, being the authority, and so is code outside `src/`.
 * JavaScript has its own guard, `tests/js/display-count-ownership.test.js`, over `countNoun`.
 *
 * @implements Rule<Ternary>
 */
final class CountNounMustUseFormatterRule implements Rule
{
    /** The class that owns a count's noun. */
    public const string AUTHORITY = 'App\Core\Utils\CountFormatter';

    /** Plurals the s rule does not make, singular first. */
    private const array IRREGULAR = [
        'child' => 'children',
        'person' => 'people',
        'index' => 'indexes',
        'match' => 'matches',
    ];

    public function getNodeType(): string
    {
        return Ternary::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->if === null || !self::isChecked($scope)) {
            return [];
        }
        $order = self::branchOrder($node->cond);
        if ($order === null) {
            return [];
        }
        [$one, $many] = $order === 'one-first' ? [$node->if, $node->else] : [$node->else, $node->if];

        if (self::isCallerForm($one) && self::isCallerForm($many)) {
            return [self::error('A count chooses between two forms the caller gives. Use CountFormatter::noun() or CountFormatter::withNoun(), which own that choice.')];
        }

        $singular = self::text($one);
        $plural = self::text($many);
        if ($singular === null || $plural === null || !self::isPluralOf($singular, $plural)) {
            return [];
        }

        return [self::error(sprintf(
            'A count chooses "%s" or "%s" by hand. Use CountFormatter::withNoun(), or CountFormatter::noun() for the noun alone.',
            trim(str_replace("\0", '', $singular)),
            trim(str_replace("\0", '', $plural)),
        ))];
    }

    /**
     * Which branch holds the singular, or null when the condition is not a comparison with 1.
     *
     * @return 'one-first'|'many-first'|null
     */
    private static function branchOrder(Node\Expr $condition): ?string
    {
        if (!$condition instanceof BinaryOp) {
            return null;
        }
        $twoOnRight = $condition->right instanceof Node\Scalar\Int_ && $condition->right->value === 2;
        $twoOnLeft = $condition->left instanceof Node\Scalar\Int_ && $condition->left->value === 2;
        // `$n >= 2` and `$n < 2` are `$n > 1` and `$n <= 1` written another way, on either side.
        $twoOrder = match (true) {
            $twoOnRight && $condition instanceof BinaryOp\GreaterOrEqual, $twoOnLeft && $condition instanceof BinaryOp\SmallerOrEqual => 'many-first',
            $twoOnRight && $condition instanceof BinaryOp\Smaller, $twoOnLeft && $condition instanceof BinaryOp\Greater => 'one-first',
            default => null,
        };
        if ($twoOrder !== null) {
            return self::isFlagCall($twoOnRight ? $condition->left : $condition->right) ? null : $twoOrder;
        }
        $oneOnRight = $condition->right instanceof Node\Scalar\Int_ && $condition->right->value === 1;
        $oneOnLeft = $condition->left instanceof Node\Scalar\Int_ && $condition->left->value === 1;
        if (!$oneOnRight && !$oneOnLeft) {
            return null;
        }
        if (self::isFlagCall($oneOnRight ? $condition->left : $condition->right)) {
            return null;
        }

        return match (true) {
            $condition instanceof BinaryOp\Identical, $condition instanceof BinaryOp\Equal => 'one-first',
            $condition instanceof BinaryOp\NotIdentical, $condition instanceof BinaryOp\NotEqual => 'many-first',
            $condition instanceof BinaryOp\Greater => $oneOnRight ? 'many-first' : 'one-first',
            $condition instanceof BinaryOp\SmallerOrEqual => $oneOnRight ? 'one-first' : 'many-first',
            default => null,
        };
    }

    /** Whether the compared value is a call such as preg_match() or RowCast::int() that answers 1 as a flag, not a count. */
    private static function isFlagCall(Node\Expr $compared): bool
    {
        return $compared instanceof Node\Expr\StaticCall
            || ($compared instanceof Node\Expr\FuncCall && !($compared->name instanceof Node\Name && in_array(strtolower(ltrim($compared->name->toString(), '\\')), ['count', 'intdiv', 'round'], true)));
    }

    /**
     * Whether the branch is a form the caller gives, a variable or a property whose name says it
     * is the form for one or for many, such as `$one`, `$plural`, or `$this->itemSingular`.
     */
    private static function isCallerForm(Node\Expr $node): bool
    {
        $name = match (true) {
            $node instanceof Node\Expr\Variable => $node->name,
            $node instanceof Node\Expr\PropertyFetch => $node->name instanceof Node\Identifier ? $node->name->toString() : null,
            $node instanceof Ternary => $node->if !== null && self::isCallerForm($node->if) && self::isCallerForm($node->else) ? 'many' : null,
            default => null,
        };

        return is_string($name) && preg_match('/^(?:one|many|singular|plural|nouns?)$|Singular$|Plural$/i', $name) === 1;
    }

    /**
     * The branch's literal text with a NUL for each part the code computes, or null for a branch with
     * no literal. A variable or a property alone is one computed part, so `$noun` against
     * `$noun . 's'` compares as a noun and its plural.
     */
    private static function text(Node\Expr $node): ?string
    {
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }
        if ($node instanceof Node\Expr\Variable || $node instanceof Node\Expr\PropertyFetch) {
            return "\0";
        }
        if ($node instanceof BinaryOp\Concat) {
            $left = self::text($node->left) ?? "\0";
            $right = self::text($node->right) ?? "\0";
            $joined = $left . $right;

            return trim($joined, "\0") === '' ? null : $joined;
        }

        return null;
    }

    private static function isPluralOf(string $singular, string $plural): bool
    {
        // A literal 1 in the singular stands where the plural computes its count, at the start or
        // after a space, as in "Copied 1 row".
        $singular = preg_replace('/(?<=^|[ (])1(?= )/', "\0", $singular) ?? $singular;
        $prefix = 0;
        $limit = min(strlen($singular), strlen($plural));
        while ($prefix < $limit && $singular[$prefix] === $plural[$prefix]) {
            $prefix++;
        }
        // Keep the word the difference falls in whole.
        while ($prefix > 0 && ctype_alpha($singular[$prefix - 1])) {
            $prefix--;
        }
        $suffix = 0;
        while ($suffix < strlen($singular) - $prefix && $suffix < strlen($plural) - $prefix
            && $singular[strlen($singular) - 1 - $suffix] === $plural[strlen($plural) - 1 - $suffix]) {
            $suffix++;
        }
        while ($suffix > 0 && ctype_alpha($singular[strlen($singular) - $suffix])) {
            $suffix--;
        }
        $one = strtolower(substr($singular, $prefix, strlen($singular) - $prefix - $suffix));
        $many = strtolower(substr($plural, $prefix, strlen($plural) - $prefix - $suffix));
        if ($one === '' && $many === 's') {
            return true;
        }
        if ($one === 'y' && $many === 'ies') {
            return true;
        }
        if (preg_match('/^[a-z]+$/', $one) !== 1) {
            return false;
        }

        return $many === $one . 's'
            || $many === $one . 'es'
            || (str_ends_with($one, 'y') && $many === substr($one, 0, -1) . 'ies')
            || (self::IRREGULAR[$one] ?? null) === $many;
    }

    private static function isChecked(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());
        if (!self::isAppSource($file)) {
            return false;
        }

        return $scope->getClassReflection()?->getName() !== self::AUTHORITY;
    }

    private static function error(string $message): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('count.nounByHand')->build();
    }

    /** Whether the file is Tabularr's own source, which the websites under site/, presets/, and feedback/ are not. */
    private static function isAppSource(string $file): bool
    {
        return str_contains($file, '/src/') && preg_match('#/(?:site|presets|feedback)/src/#', $file) !== 1;
    }
}
