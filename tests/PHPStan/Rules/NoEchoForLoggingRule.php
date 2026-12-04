<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Stmt\Echo_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags `echo`/`print` inside the `App\` source tree. Machine-enforcing the
 * "never use echo/print for logging" preference. Diagnostic and status output goes
 * through the injected Logger ({@see \App\Core\Logging\LoggerInterface}) at the
 * appropriate level; the console channel is owned solely by
 * {@see \App\Core\Logging\ConsoleSink}.
 *
 * Sanctioned output boundaries that legitimately emit bytes directly are
 * allowlisted via phpstan.neon arguments (`allowlistedClasses` for class-exact
 * entries, `allowlistedNamespacePrefixes` for whole subtrees). See that file for
 * the commented entries and their rationale, in the same style as the
 * {@see NoThrowOutsideBootstrapRule} allowlist.
 *
 * File-scope entry scripts (bin/*.php, web/*.php) live outside the `App\` tree and
 * are naturally exempt, as are server-rendered templates under App\Web\Views.
 *
 * @implements Rule<Node>
 */
final class NoEchoForLoggingRule implements Rule
{
    /**
     * @param list<string> $allowlistedClasses          sanctioned output-boundary classes (exact FQN)
     * @param list<string> $allowlistedNamespacePrefixes sanctioned output-boundary subtrees (FQN prefix, no trailing backslash)
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedNamespacePrefixes = [],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof Echo_ && !$node instanceof Print_) {
            return [];
        }

        if (!$this->isCheckedAppLocation($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Using echo/print for output is not allowed here. Inject the Logger '
                . '(App\Core\Logging\LoggerInterface) and log at the appropriate level; '
                . 'the console channel is owned by ConsoleSink. '
                . 'See CODING_STANDARDS.md "Logging".',
            )
                ->identifier('logging.noEcho')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function isCheckedAppLocation(Scope $scope): bool
    {
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null) {
            $name = $classReflection->getName();
            if (!str_starts_with($name, 'App\\')) {
                return false;
            }
            if (\in_array($name, $this->allowlistedClasses, true)) {
                return false;
            }
            foreach ($this->allowlistedNamespacePrefixes as $prefix) {
                if (str_starts_with($name, $prefix . '\\')) {
                    return false;
                }
            }
            return true;
        }

        // Classless code: server-rendered templates and file-scope entry scripts.
        // Only the source tree is in scope, and templates are the sanctioned exception.
        $relative = SourceTree::relativePath($scope->getFile());
        if ($relative === null) {
            return false;
        }
        return !str_starts_with($relative, 'Web/Views/') && !str_starts_with($relative, 'Web/Templating/');
    }
}
