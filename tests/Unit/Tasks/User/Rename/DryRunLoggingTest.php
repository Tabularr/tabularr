<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;

/** Keeps routine rename and staged-output previews below the Events log threshold. */
final class DryRunLoggingTest extends TestCase
{
    public function testDryRunBranchesContainNoWarningsOrErrors(): void
    {
        $root = dirname(__DIR__, 5);
        $files = glob($root . '/src/Tasks/User/Rename/*.php');
        self::assertIsArray($files);
        self::assertGreaterThanOrEqual(12, count($files));
        $files[] = $root . '/src/Tasks/User/Manage/RenameFiles.php';
        $files[] = $root . '/src/Tasks/User/Manage/AcceptStagedOutput.php';
        $finder = new NodeFinder();
        $branches = 0;
        $diagnostics = [];
        foreach ($files as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source);
            $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
            self::assertIsArray($nodes);
            foreach ($finder->findInstanceOf($nodes, If_::class) as $branch) {
                if ($finder->findFirst($branch->cond, static fn(Node $node): bool => $node instanceof MethodCall
                    && $node->name instanceof Identifier && $node->name->name === 'isDryRun') === null) {
                    continue;
                }
                $branches++;
                foreach ($this->elevatedDiagnostics(array_values($branch->stmts)) as $diagnostic) {
                    $diagnostics[] = $file . ':' . $branch->getStartLine() . ' ' . $diagnostic;
                }
            }
        }
        self::assertGreaterThanOrEqual(6, $branches);
        self::assertSame([], $diagnostics);
    }

    public function testDetectorRejectsLoggerAndResultDiagnostics(): void
    {
        foreach ([
            '$this->logger->warning("Dry run.");',
            '$this->logger->error("Would rename.");',
            '$this->logger->log(LogLevel::Warning, "Dry run.");',
            'return Result::success("Would rename.", LogLevel::Error);',
            'return Result::runtimeFailure("Dry run.");',
        ] as $offender) {
            $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $offender);
            self::assertIsArray($nodes);
            self::assertNotEmpty($this->elevatedDiagnostics(array_values($nodes)), $offender);
        }
    }

    /**
     * Finds fault diagnostics inside a dry-run branch, including Result log levels.
     * @param list<Node> $nodes
     * @return list<string>
     */
    private function elevatedDiagnostics(array $nodes): array
    {
        $printer = new Standard();
        $offenders = (new NodeFinder())->find($nodes, static function (Node $node): bool {
            if ($node instanceof MethodCall && $node->name instanceof Identifier) {
                return in_array($node->name->name, ['warning', 'error'], true);
            }
            if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name
                && $node->class->getLast() === 'LogLevel' && $node->name instanceof Identifier) {
                return in_array($node->name->name, ['Warning', 'Error'], true);
            }
            return $node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name
                && $node->class->getLast() === 'Result' && $node->name instanceof Identifier
                && str_ends_with($node->name->name, 'Failure');
        });
        return array_map(static fn(Node $node): string => $printer->prettyPrint([$node]), array_values($offenders));
    }
}
