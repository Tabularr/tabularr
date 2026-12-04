<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags the low-level file-install primitives being called anywhere but the sole
 * sanctioned install choke point, {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}.
 *
 * The three primitives:
 *  - `FileTransfer::installNewVersion()`. The trash-then-install swap.
 *  - `FileTransfer::placeNewVersion()`. The same install without the trash move, which a join uses
 *    because its original goes to the trash only after the other parts.
 *  - `VersionTagEditor::getNewVersionPath()`. The version-tag bump path computation.
 *
 * Every file-mutating task must install/rename through `FileInstaller`, which records
 * the install→installed transition on the TaskRunFile so the reconciler can follow a
 * rename into old→new lineage. Calling these primitives directly re-opens the exact
 * gap this contract closes: a rename computed deep in a processor that never reaches
 * the reconciler, so the DB keeps a dead path and chained webhook tasks silently
 * no-op. The receiver type is checked so that calling `FileInstaller`'s OWN
 * `installNewVersion()` (the public choke-point method. Same name, different class)
 * is never flagged.
 *
 * Note: raw `rename()` is intentionally NOT flagged here. A rename can be a
 * legitimate library-file Move (declared via OutputKind::Move) or a temp/trash-file
 * shuffle, and those are indistinguishable from an install-rename at the syntax
 * level. The residual risk. A task that hand-rolls an in-place content edit + raw
 * rename and forgets to record it is caught at runtime by the reconciler's
 * output-identity contract check (a `changed` item with no replacement and no fate
 * output is marked errored).
 *
 * @implements Rule<MethodCall>
 */
final class FileMutationMustUseInstallerRule implements Rule
{
    private const string INSTALL_METHOD = 'installNewVersion';
    private const string PLACE_METHOD = 'placeNewVersion';
    private const string NEW_VERSION_METHOD = 'getNewVersionPath';

    /**
     * @param string[] $allowlistedClasses Fully-qualified classes permitted to call the
     *                                      primitives directly (the FileTransfer unit tests
     *                                      that exercise the low-level swap in isolation).
     */
    public function __construct(
        private readonly string $installerClass,
        private readonly string $fileUtilsClass,
        private readonly string $bracketEditorClass,
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (!$node->name instanceof Identifier) {
            return [];
        }
        $methodName = $node->name->toString();

        // Which low-level utility owns the flagged method?
        $expectedReceiverClass = match ($methodName) {
            self::INSTALL_METHOD, self::PLACE_METHOD => $this->fileUtilsClass,
            self::NEW_VERSION_METHOD => $this->bracketEditorClass,
            default => null,
        };
        if ($expectedReceiverClass === null) {
            return [];
        }

        // The choke point (and the allowlisted low-level tests) may call the primitives.
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        // Only flag when the receiver is actually the low-level utility. So calling
        // FileInstaller::installNewVersion() (the sanctioned path, same method name)
        // is not caught.
        if (!$this->receiverIs($scope, $node, $expectedReceiverClass)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Direct call to %s::%s() is not allowed. Install/rename library files through '
                . 'FileInstaller so the install→installed transition is recorded on the TaskRunFile '
                . 'and the reconciler can follow a rename into old→new lineage.',
                $expectedReceiverClass,
                $methodName,
            ))
                ->identifier('fileMutation.mustUseInstaller')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function receiverIs(Scope $scope, MethodCall $node, string $expectedClass): bool
    {
        return (new ObjectType($expectedClass))->isSuperTypeOf($scope->getType($node->var))->yes();
    }

    private function isAllowlisted(string $className): bool
    {
        if ($className === $this->installerClass) {
            return true;
        }
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
