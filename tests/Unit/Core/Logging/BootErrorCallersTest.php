<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\BootError;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/** BootError calls belong to the pre-container paths and the documented logger-independent readers. */
final class BootErrorCallersTest extends TestCase
{
    private const array CALLERS = [
        'Config/ConfigSchemaGate.php',
        'Config/Loading/ConfigDocumentLoader.php',
        'Config/Loading/DirectoryValidator.php',
        'Connections/Registry/ConnectionHostLabels.php',
        'Core/Database/DatabaseDamageWatch.php',
        'Core/Database/DatabaseFileInspector.php',
        'Core/Database/Migration/MigrationState.php',
        'Core/Utils/CssNamedColor.php',
        'Web/Presenters/ViewEscape.php',
        'Web/WebKernel.php',
    ];

    public function testEveryRemainingCallerIsOnTheAllowlist(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $files = [];
        $callers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $files[] = $file->getPathname();
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            if ($this->callsBootError($source)) {
                $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        self::assertGreaterThan(1500, count($files));
        sort($callers);
        self::assertSame(self::CALLERS, $callers);
    }

    public function testTheDetectorFindsAliasedAndQualifiedCallsAndIgnoresProse(): void
    {
        self::assertTrue($this->callsBootError('<?php use App\Core\Logging\BootError as Panic; Panic::log("failure", "boot");'));
        self::assertTrue($this->callsBootError('<?php \App\Core\Logging\BootError::logBlock([], "boot");'));
        self::assertFalse($this->callsBootError('<?php /* BootError::log("comment"); */ $text = "BootError::log()"; Other::log("message");'));
    }

    /** Resolves imports so an alias cannot hide a new panic-logger caller. */
    private function callsBootError(string $source): bool
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        return (new NodeFinder())->findFirst($nodes, static fn(Node $node): bool => $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && $node->class->toString() === BootError::class
            && $node->name instanceof Node\Identifier
            && in_array(strtolower($node->name->toString()), ['log', 'logblock'], true)) !== null;
    }
}
