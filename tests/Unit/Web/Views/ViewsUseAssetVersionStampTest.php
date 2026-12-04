<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Keeps asset modification stamps in AssetVersionStamp rather than the views. */
final class ViewsUseAssetVersionStampTest extends TestCase
{
    /** Every live view delegates file modification stamps to the shared owner. */
    public function testViewsDoNotCallFilemtime(): void
    {
        $root = dirname(__DIR__, 4) . '/src/Web/Views';
        $files = 0;
        $offenders = [];
        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $files++;
            foreach (self::filemtimeCalls((string) file_get_contents($file->getPathname())) as $line) {
                $offenders[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) . ':' . $line;
            }
        }

        self::assertGreaterThan(150, $files, 'The guard must inspect the live views.');
        self::assertSame([], $offenders, 'Use AssetVersionStamp for asset URLs.');
    }

    /** The detector reports planted calls and ignores non-call text. */
    #[DataProvider('callSpellings')]
    public function testTheGuardDetectsFilemtimeCalls(string $source, bool $expected): void
    {
        self::assertSame($expected, self::filemtimeCalls($source) !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function callSpellings(): iterable
    {
        yield 'inline URL' => ['<?= "/assets/app.js?v=" . filemtime($path) ?>', true];
        yield 'qualified call' => ['<?php $v = \\filemtime($path);', true];
        yield 'case insensitive' => ['<?php $v = FILEMTIME($path);', true];
        yield 'function alias' => ['<?php use function filemtime as stamp; $v = stamp($path);', true];
        yield 'closure' => ['<?php $stamp = fn($path) => filemtime($path);', true];
        yield 'comment' => ['<?php /* filemtime($path) */', false];
        yield 'literal' => ['<?php $label = \'filemtime($path)\';', false];
        yield 'method' => ['<?php $object->filemtime($path);', false];
        yield 'shared owner' => ['<?= $assetStamp->url("/assets/app.js") ?>', false];
    }

    /** @return list<int> */
    private static function filemtimeCalls(string $source): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver(null, ['replaceNodes' => false])))->traverse($nodes);
        $calls = (new NodeFinder())->findInstanceOf($nodes, FuncCall::class);
        $lines = [];
        foreach ($calls as $call) {
            $name = $call->name->getAttribute('resolvedName', $call->name);
            if ($name instanceof Name && strtolower($name->toString()) === 'filemtime') {
                $lines[] = $call->getStartLine();
            }
        }

        return $lines;
    }
}
