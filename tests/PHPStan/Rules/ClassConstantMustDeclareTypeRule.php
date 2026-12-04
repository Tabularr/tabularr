<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Requires an explicit type on each class, interface, trait or enum constant.
 * File traversal includes unused traits, whose members PHPStan otherwise analyzes only when used.
 * @implements Rule<FileNode>
 */
final class ClassConstantMustDeclareTypeRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FileNode);

        $finder = new NodeFinder();
        $errors = [];
        foreach ($finder->findInstanceOf($node->getNodes(), ClassConst::class) as $declaration) {
            if ($declaration->type !== null) {
                continue;
            }

            foreach ($declaration->consts as $constant) {
                $errors[] = RuleErrorBuilder::message(\sprintf(
                    'Constant %s has no declared type. Declare its type.',
                    $constant->name->toString(),
                ))
                    ->identifier('classConstant.missingType')
                    ->line($constant->getStartLine())
                    ->build();
            }
        }

        return $errors;
    }
}
