<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Tests\PHPStan\Collectors\ClassPropertyMutationCollector;
use Tests\PHPStan\Collectors\ConstructorOnlyPropertyCollector;
use Tests\PHPStan\Collectors\PropertyMutationCollector;

/**
 * Requires `readonly` on a typed instance property of a class under `src/` that only its own
 * constructor writes, promoted or assigned there.
 *
 * CODING_STANDARDS says constructor-injected dependencies are `private readonly`, and with
 * nothing holding it there about 345 promoted parameters and 160 hand-assigned constructors
 * had drifted from it. A property nobody writes after construction that is not readonly
 * reads as state something may change, which sends a reader looking for a writer that does
 * not exist.
 *
 * The answer needs the whole program, because a property can be written from another class,
 * a subclass in another file or a test, so it is a collector rule.
 * {@see ConstructorOnlyPropertyCollector} gathers the candidates: a typed, non-static,
 * non-readonly property of a class that is not a readonly class, which `__construct()`
 * initializes and no other method of the class writes. {@see PropertyMutationCollector}
 * gathers every write elsewhere, wherever it is: an assignment or a compound one, `++` and
 * `--`, `unset()`, a reference (`=&`, a `foreach` by reference, `&` in an array), a write
 * through an array offset, a dynamic property name, and a
 * `(new ReflectionProperty(...))->setValue()` test seam. {@see ClassPropertyMutationCollector}
 * adds what PHPStan itself records as a write, such as a by-reference argument and a
 * clone-with. A candidate any of them names is left alone.
 *
 * @implements Rule<CollectedDataNode>
 */
final class ConstructorOnlyPropertyMustBeReadonlyRule implements Rule
{
    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof CollectedDataNode);
        // A run over some files does not see the writes in the others.
        if ($node->isOnlyFilesAnalysis()) {
            return [];
        }
        $mutable = [];
        $mutations = array_merge(
            array_values($node->get(PropertyMutationCollector::class)),
            array_values($node->get(ClassPropertyMutationCollector::class)),
        );
        foreach ($mutations as $fileWrites) {
            foreach ($fileWrites as $writes) {
                foreach ($writes as $write) {
                    $mutable[$write['class']][$write['name']] = true;
                }
            }
        }

        $errors = [];
        foreach ($node->get(ConstructorOnlyPropertyCollector::class) as $file => $classes) {
            foreach ($classes as $properties) {
                foreach ($properties as $property) {
                    $mutations = $mutable[$property['class']] ?? [];
                    if (isset($mutations[$property['name']]) || isset($mutations['*'])) {
                        continue;
                    }
                    $errors[] = RuleErrorBuilder::message(sprintf(
                        'Property %s::$%s is written only in __construct(). Declare it readonly.',
                        $property['label'],
                        $property['name'],
                    ))
                        ->identifier('property.constructorOnlyReadonly')
                        ->file($file)
                        ->line($property['line'])
                        ->build();
                }
            }
        }
        return $errors;
    }
}
