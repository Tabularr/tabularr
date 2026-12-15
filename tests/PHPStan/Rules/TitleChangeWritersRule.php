<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags SQL that writes a table or a column the Title History records, outside the classes
 * listed for it.
 *
 * Triggers write a row of `media_title_events` for every such change, so no writer can change a
 * title without its record, but a trigger cannot know who acted: a folder row says Tabularr and a
 * choice row says a person. A writer whose change is another's, such as a merge that copies a
 * person's choices, names the cause through `App\Library\TitleHistory\TitleHistory::record()`.
 * Keeping the writers to a list makes a new writer decide that once, where it is added. See
 * docs/MEDIA_IDENTITY.md "Title History".
 *
 * A table is written by an INSERT, a REPLACE, an UPDATE, or a DELETE of it. A column is written by
 * an UPDATE of its table whose SET clause assigns it. The SQL is read from string literals, from
 * interpolated strings, and from concatenations of them, and a concatenation is reported once, at
 * the smallest part that holds the whole write. A table name computed at run time is out of scope.
 *
 * @implements Rule<Node\Expr>
 */
final class TitleChangeWritersRule implements Rule
{
    /**
     * @param array<string, list<string>> $tables The recorded tables, each with the classes that may write it.
     * @param array<string, array{columns: list<string>, classes: list<string>}> $columns The recorded columns, by table, with the classes that may set them.
     * @param list<string> $allowlistedPrefixes Namespace prefixes that may write any of them.
     */
    public function __construct(
        private readonly array $tables,
        private readonly array $columns,
        private readonly array $allowlistedPrefixes = [],
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof String_ && !$node instanceof InterpolatedString && !$node instanceof Concat) {
            return [];
        }
        $written = $this->written($node, $scope);
        if ($written === null) {
            return [];
        }
        if ($node instanceof Concat && ($this->written($node->left, $scope) !== null || $this->written($node->right, $scope) !== null)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'SQL writes %s, which the Title History records. Add the class to TitleChangeWritersRule in phpstan.neon, '
                . 'and when its change is not the one its trigger names, Tabularr for a folder and a person for a choice, '
                . 'run the write inside TitleHistory::record() with the cause.',
                $written,
            ))
                ->identifier('titleHistory.unlistedWriter')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /** The table or `table.column` the SQL writes that the class may not, or null. */
    private function written(Node $node, Scope $scope): ?string
    {
        $sql = $this->flatten($node);
        $class = $scope->getClassReflection()?->getName() ?? '';
        $namespace = ($scope->getNamespace() ?? '') . '\\';
        foreach ($this->allowlistedPrefixes as $prefix) {
            if (str_starts_with($namespace, $prefix)) {
                return null;
            }
        }
        foreach ($this->tables as $table => $classes) {
            if (stripos($sql, $table) === false || in_array($class, $classes, true)) {
                continue;
            }
            $quoted = preg_quote($table, '/');
            if (preg_match('/\b(?:INSERT\s+(?:OR\s+\w+\s+)?INTO|REPLACE\s+INTO|DELETE\s+FROM|UPDATE(?:\s+OR\s+\w+)?)\s+"?' . $quoted . '"?(?!\w)/i', $sql) === 1) {
                return $table;
            }
        }
        foreach ($this->columns as $table => $shape) {
            if (stripos($sql, $table) === false || in_array($class, $shape['classes'], true)) {
                continue;
            }
            $statement = '/\bUPDATE\s+(?:OR\s+\w+\s+)?"?' . preg_quote($table, '/') . '"?(?!\w)[\s\S]*?\bSET\b([\s\S]*?)(?:\bWHERE\b|\bFROM\b|\bRETURNING\b|;|$)/i';
            if (preg_match_all($statement, $sql, $matches) === 0) {
                continue;
            }
            foreach ($matches[1] as $set) {
                foreach ($shape['columns'] as $column) {
                    if (preg_match('/(?<![\w.])"?' . preg_quote($column, '/') . '"?\s*=/i', $set) === 1) {
                        return $table . '.' . $column;
                    }
                }
            }
        }

        return null;
    }

    /** The literal text of an expression, with a space standing in for each part that is not. */
    private function flatten(Node $node): string
    {
        if ($node instanceof String_) {
            return $node->value;
        }
        if ($node instanceof InterpolatedString) {
            $text = '';
            foreach ($node->parts as $part) {
                $text .= $part instanceof InterpolatedStringPart ? $part->value : ' ';
            }

            return $text;
        }
        if ($node instanceof Concat) {
            return $this->flatten($node->left) . $this->flatten($node->right);
        }

        return ' ';
    }
}
