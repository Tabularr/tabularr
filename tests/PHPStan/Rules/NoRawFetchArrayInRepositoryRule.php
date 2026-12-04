<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags raw `->fetchArray(` calls inside `App\` classes. Every data
 * read should go through `SqliteStatementRunner` instead.
 *
 * The rule keeps repositories on the statement runner.
 * Once the runner adoption is complete this rule prevents new hand-rolled
 * `prepare → bind → execute → fetchArray` loops from creeping back in.
 *
 * Allowlisted classes (configured in phpstan.neon):
 *  - `App\Core\Database\SqliteStatementRunner`. The runner itself uses
 *    `fetchArray` internally; that's the single canonical place.
 *  - `App\Core\Database\Migration\SchemaMigrator`. DDL introspection
 *    (`PRAGMA table_info`, `sqlite_master` queries) that is not a
 *    parameterised data read.
 *
 * @implements Rule<MethodCall>
 */
final class NoRawFetchArrayInRepositoryRule implements Rule
{
    /**
     * @param list<string> $allowlistedClasses Fully-qualified class names, or a
     *                                         namespace prefix covering all classes
     *                                         beneath it. A prefix is not a class
     *                                         name, so this cannot be class-string.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        // Only match `->fetchArray(` calls.
        if (!$node->name instanceof Identifier || $node->name->name !== 'fetchArray') {
            return [];
        }

        // Only flag calls inside App\ namespace.
        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return [];
        }

        $className = $classReflection->getName();

        // Skip non-App classes.
        if (!str_starts_with($className, 'App\\')) {
            return [];
        }

        // Skip allowlisted classes.
        foreach ($this->allowlistedClasses as $allowlisted) {
            if ($className === $allowlisted || str_starts_with($className, $allowlisted . '\\')) {
                return [];
            }
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Raw fetchArray() call in %s is not allowed. Use SqliteStatementRunner '
                . '(fetchAll / fetchOne / fetchScalarInt / fetchColumnList / exists) instead.',
                $className,
            ))
                ->identifier('sqliteStatementRunner.noRawFetchArray')
                ->build(),
        ];
    }
}
