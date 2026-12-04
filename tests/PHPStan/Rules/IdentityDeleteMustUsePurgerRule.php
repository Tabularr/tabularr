<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Fences the two ways to delete media identity: the repository methods that do it, and
 * raw SQL that goes around them.
 *
 * Media identity is durable. The `media_titles → media_volumes → media_entries`
 * (+ `media_entry_items`) → `media_items` chain is kept indefinitely. File records come
 * and go; identity does not. A file that disappears and comes back reconnects to the
 * same item id, and everything hung off that id (tags, Servarr links, people, per-title
 * probe state) survives the gap. Only the explicit, user-confirmed purge
 * ({@see \App\Library\Cleanup\LibraryDataPurger}) may break the chain. A scan, a
 * missing file, or a library/path removal soft-deletes `media_files` and keeps
 * `media_item_id`. It never deletes identity. See `docs/MEDIA_IDENTITY.md`.
 *
 * `MediaIdentityRepository::deleteOrphanedMediaTitlesInScope()` ran the orphan sweep
 * from the per-scan cleanup path, so every scan purged identity for titles whose files
 * were merely absent that run.
 * {@see \Tests\Unit\Library\Files\MediaFileRepositoryCleanupTest} pins that the
 * method stays deleted. Pinning one removed name cannot stop the next caller wiring the
 * surviving methods into a sweep.
 *
 * Two checks, because fencing the method names alone would leave the fence one line
 * wide:
 *
 *  1. Call sites. The `deleteOrphaned*()` methods may only be invoked from the
 *     sanctioned callers. Those `DELETE`s are correct where they are (ref-counted,
 *     guarded by `NOT EXISTS` on the children). What must stay scarce is who invokes
 *     them. The receiver type is checked, so a same-named `delete*()` on some other
 *     repository is never flagged.
 *  2. Raw SQL. A `DELETE FROM media_titles` in some other repository never touches
 *     those methods. Any string literal deleting from an identity table is flagged
 *     outside the identity repositories, mirroring {@see MediaFilesBackboneMustNotGrowRule}.
 *     A class in `sqlOwnerClasses` may write such SQL and is still fenced from the methods.
 *     Interpolated strings are covered too (`"DELETE FROM media_items WHERE id IN
 *     ({$placeholders})"` is how the real ones are written).
 *
 * `media_files` is not an identity table here. Purging file rows is ordinary work, and
 * keeping `media_item_id` on them is the self-healing.
 *
 * @implements Rule<Node>
 */
final class IdentityDeleteMustUsePurgerRule implements Rule
{
    /**
     * @param string   $repositoryClass     The identity repository that owns the deletes.
     * @param string[] $methods             Method names that remove identity rows.
     * @param string[] $identityTables      Tables whose rows ARE the identity chain.
     * @param string[] $allowlistedClasses  Fully-qualified classes permitted to delete identity.
     * @param string[] $allowlistedPrefixes Namespace prefixes permitted to delete identity.
     * @param string[] $sqlOwnerClasses     Classes whose own SQL may delete identity rows, and
     *                                      which may not call the fenced methods.
     */
    public function __construct(
        private readonly string $repositoryClass,
        private readonly array $methods = [],
        private readonly array $identityTables = [],
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedPrefixes = [],
        private readonly array $sqlOwnerClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $isSqlCandidate = $node instanceof String_ || $node instanceof InterpolatedString;
        if (!$node instanceof MethodCall && !$isSqlCandidate) {
            return [];
        }

        $callerClass = $scope->getClassReflection()?->getName();
        if ($callerClass !== null && $this->isAllowlisted($callerClass)) {
            return [];
        }

        if ($isSqlCandidate) {
            if ($callerClass !== null && \in_array($callerClass, $this->sqlOwnerClasses, true)) {
                return [];
            }

            $table = $this->deletedIdentityTable($this->literalText($node));

            return $table === null ? [] : [$this->error($node, \sprintf('Raw `DELETE FROM %s`', $table))];
        }

        if (!$node->name instanceof Identifier) {
            return [];
        }

        $methodName = $node->name->toString();
        if (!\in_array($methodName, $this->methods, true)) {
            return [];
        }

        // Only flag when the receiver really is the identity repository.
        if (!(new ObjectType($this->repositoryClass))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        return [$this->error($node, \sprintf('Call to %s::%s()', $this->repositoryClass, $methodName))];
    }

    /**
     * The identity table a `DELETE` statement targets, or null when the text is not one.
     */
    private function deletedIdentityTable(string $sql): ?string
    {
        foreach ($this->identityTables as $table) {
            $pattern = '/\bDELETE\s+FROM\s+"?' . preg_quote($table, '/') . '"?(?![A-Za-z0-9_])/i';
            if (preg_match($pattern, $sql) === 1) {
                return $table;
            }
        }

        return null;
    }

    /**
     * The literal text of a string node. An interpolated string keeps its literal parts
     * and stands a `?` in for each embedded expression. Enough for the table name, which
     * always precedes the first placeholder in a `DELETE`.
     */
    private function literalText(String_|InterpolatedString $node): string
    {
        if ($node instanceof String_) {
            return $node->value;
        }

        $text = '';
        foreach ($node->parts as $part) {
            $text .= $part instanceof Expr ? ' ? ' : $part->value;
        }

        return $text;
    }

    private function error(Node $node, string $what): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s outside the sanctioned purge path is not allowed. Media identity '
            . '(media_titles → media_volumes → media_entries → media_items) is durable: a scan, '
            . 'a missing file, or a library removal soft-deletes media_files and keeps '
            . 'media_item_id, so a returning file reconnects to the same item id and keeps its '
            . 'tags, Servarr links and probe state. Only the explicit user-confirmed purge '
            . '(LibraryDataPurger) may delete identity. '
            . 'See docs/MEDIA_IDENTITY.md and CODING_STANDARDS.md '
            . '"Media identity is durable — never auto-delete it".',
            $what,
        ))
            ->identifier('mediaIdentity.deleteOutsidePurger')
            ->line($node->getStartLine())
            ->build();
    }

    private function isAllowlisted(string $className): bool
    {
        if ($className === $this->repositoryClass) {
            return true;
        }

        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }

        foreach ($this->allowlistedPrefixes as $prefix) {
            if (str_starts_with($className, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
