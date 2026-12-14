<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags SQL in `App\` that spells whether a connection is in use, or whether Tabularr can ask it,
 * outside `ConnectionInUseSql`, which owns both conditions.
 *
 * A string that holds both `enabled = 1` and `deleted_at IS NULL` spells "in use", as does one
 * that holds `enabled = 0` and `deleted_at IS NOT NULL`, its negation, and a string that compares
 * `api_key` with an empty string spells "can be asked". A bound parameter such as `:enabled` is
 * a value, not the column. Each copy written by hand
 * once drifted from the others, some asking for the key and some not, so every read builds the
 * condition through `ConnectionInUseSql::predicate()`, `row()` or `canBeAskedRow()`. The migration
 * steps keep the SQL they shipped with, so their namespace is exempt.
 *
 * A condition split across two strings, one with `enabled = 1` and one with the deletion, is not
 * seen, because `enabled = 1` alone is also the test of a schedule or a tag mapping.
 *
 * @implements Rule<Node\Scalar>
 */
final class ConnectionInUseMustUseAuthorityRule implements Rule
{
    /** The class that owns both conditions. */
    public const string AUTHORITY = 'App\Connections\Registry\ConnectionInUseSql';

    /** @var list<string> namespaces whose SQL is frozen at the version that wrote it */
    public const array EXEMPT_NAMESPACES = ['App\Core\Database\Migration'];

    private const string ENABLED = '/(?<![:\w])enabled\s*(?:=\s*1|<>\s*0|!=\s*0)\b/i';

    private const string NOT_DELETED = '/\bdeleted_at\s+IS\s+NULL\b/i';

    private const string NOT_ENABLED = '/(?<![:\w])enabled\s*(?:=\s*0|<>\s*1|!=\s*1)\b/i';

    private const string DELETED = '/\bdeleted_at\s+IS\s+NOT\s+NULL\b/i';

    private const string HAS_KEY = "/\\bapi_key\\s*(?:<>|!=)\\s*''/i";

    public function getNodeType(): string
    {
        return Node\Scalar::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $text = self::textOf($node);
        if ($text === null || !self::isChecked($scope)) {
            return [];
        }

        if (preg_match(self::HAS_KEY, $text) === 1) {
            return [RuleErrorBuilder::message(
                'Whether Tabularr can ask a connection is spelled by hand. Use ConnectionInUseSql::canBeAskedRow(), which owns the condition.',
            )->identifier('connection.canBeAskedSpelled')->build()];
        }

        if ((preg_match(self::ENABLED, $text) === 1 && preg_match(self::NOT_DELETED, $text) === 1)
            || (preg_match(self::NOT_ENABLED, $text) === 1 && preg_match(self::DELETED, $text) === 1)) {
            return [RuleErrorBuilder::message(
                'Whether a connection is in use is spelled by hand. Use ConnectionInUseSql::predicate() or ConnectionInUseSql::row(), which own the condition.',
            )->identifier('connection.inUseSpelled')->build()];
        }

        return [];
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
        $namespace = $scope->getNamespace() ?? '';
        if (!str_starts_with($namespace . '\\', 'App\\')) {
            return false;
        }
        foreach (self::EXEMPT_NAMESPACES as $exempt) {
            if ($namespace === $exempt || str_starts_with($namespace, $exempt . '\\')) {
                return false;
            }
        }

        return $scope->getClassReflection()?->getName() !== self::AUTHORITY;
    }
}
