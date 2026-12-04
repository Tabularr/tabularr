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
 * Flags SQL that rewrites a recorded file version in `media_files`.
 *
 * `media_files` is append-only. A row records one version of a file's bytes, so its path,
 * name, size, modification time, edge hash and creation time are written once, by the
 * INSERT. A file that changes gets a new row, and the old row is soft-deleted with a reason.
 * An UPDATE may still write the lifecycle columns, `deleted_at` and `deleted_reason`, and the
 * links, `media_item_id` and `library_id`. See CODING_STANDARDS "Schema changes".
 *
 * A fillable column is the one exception. Its filling class may set that column alone, from a
 * bound value, in one literal statement whose WHERE is a list of `column = :value` terms joined
 * by AND, with `column IS NULL` among them. Any other shape is flagged, so a stored value is
 * never rewritten.
 *
 * The SQL is read from string literals, from interpolated strings and from concatenations of
 * them, wherever they appear. A concatenation is reported once, at the smallest part that
 * holds both the UPDATE and the assignment. A table name computed at runtime is out of scope.
 *
 * @implements Rule<Node\Expr>
 */
final class MediaFilesVersionColumnsAreWriteOnceRule implements Rule
{
    /**
     * @param string   $table               The append-only table.
     * @param string[] $versionColumns      Columns only the INSERT may write.
     * @param string[] $allowlistedClasses  Classes permitted to rewrite a version column.
     * @param string[] $allowlistedPrefixes Namespace prefixes permitted to rewrite one.
     * @param array<string, string[]> $fillableColumns Columns an UPDATE may fill where they are
     *        NULL, each with the classes that may.
     */
    public function __construct(
        private readonly string $table,
        private readonly array $versionColumns,
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedPrefixes = [],
        private readonly array $fillableColumns = [],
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

        $column = $this->rewrittenColumn($node, $scope);
        if ($column === null) {
            return [];
        }

        // A concatenation whose own part already matches is reported at that part.
        if ($node instanceof Concat
            && ($this->rewrittenColumn($node->left, $scope) !== null
                || $this->rewrittenColumn($node->right, $scope) !== null)) {
            return [];
        }

        if ($this->isAllowlisted($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'UPDATE %1$s sets %2$s, which rewrites a recorded file version. %1$s is append-only: '
                . 'a changed file gets a new row and the old row is soft-deleted with a DeleteReason, '
                . 'as ScannedFilePipeline::applyChange() does. An UPDATE may write only deleted_at, '
                . 'deleted_reason, media_item_id and library_id, and fill an edge_hash that is NULL.',
                $this->table,
                $column,
            ))
                ->identifier('mediaFiles.versionRewritten')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /** The first version column the SQL's SET clause assigns on the table, or null. */
    private function rewrittenColumn(Node $node, Scope $scope): ?string
    {
        $sql = $this->flatten($node);
        if (stripos($sql, $this->table) === false) {
            return null;
        }

        $table = preg_quote($this->table, '/');
        $statement = '/\bUPDATE\s+(?:OR\s+\w+\s+)?"?' . $table . '"?(?!\w)[\s\S]*?\bSET\b([\s\S]*?)(?:\bWHERE\b|\bFROM\b|\bRETURNING\b|;|$)/i';
        if (preg_match_all($statement, $sql, $matches) === 0) {
            return null;
        }

        foreach ($matches[1] as $setClause) {
            foreach ($this->versionColumns as $column) {
                if (preg_match('/(?<![\w.])"?' . preg_quote($column, '/') . '"?\s*=/i', $setClause) === 1
                    && !$this->fillsAnEmptyColumn($column, $node, $scope)) {
                    return $column;
                }
            }
        }

        return null;
    }

    /** Whether a class that may fill the column sets it only where it is NULL. */
    private function fillsAnEmptyColumn(string $column, Node $node, Scope $scope): bool
    {
        $class = $scope->getClassReflection()?->getName();
        if ($class === null
            || !$node instanceof String_
            || !\in_array($class, $this->fillableColumns[$column] ?? [], true)) {
            return false;
        }

        $name = preg_quote($column, '/');
        $term = '(?:\w+\s*=\s*:\w+|\w+\s+IS\s+NULL)';
        $fill = '/^\s*UPDATE\s+' . preg_quote($this->table, '/') . '\s+SET\s+' . $name . '\s*=\s*:\w+\s+WHERE\s+('
            . $term . '(?:\s+AND\s+' . $term . ')*)\s*$/i';

        return preg_match($fill, $node->value, $match) === 1
            && preg_match('/(?<!\w)' . $name . '\s+IS\s+NULL(?!\w)/i', $match[1]) === 1;
    }

    /** The literal text of an expression, with a space standing in for each non-literal part. */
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

    private function isAllowlisted(Scope $scope): bool
    {
        $class = $scope->getClassReflection()?->getName();
        if ($class !== null && \in_array($class, $this->allowlistedClasses, true)) {
            return true;
        }

        $namespace = $scope->getNamespace() ?? '';
        foreach ($this->allowlistedPrefixes as $prefix) {
            if (str_starts_with($namespace . '\\', $prefix)) {
                return true;
            }
        }

        return false;
    }
}
