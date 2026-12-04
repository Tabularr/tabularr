<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Realtime\Mercure\MercureTopics;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

final class MercureTopicsTest extends TestCase
{
    public function testTasksReturnsExactLegacyString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks', MercureTopics::tasks());
    }

    public function testTaskReturnsExactLegacyString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks/42', MercureTopics::task(42));
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks/1', MercureTopics::task(1));
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks/0', MercureTopics::task(0));
    }

    public function testTaskFilesReturnsExactLegacyString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks/42/files', MercureTopics::taskFiles(42));
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/tasks/1/files', MercureTopics::taskFiles(1));
    }

    public function testMemReturnsExactLegacyString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/mem', MercureTopics::mem());
    }

    public function testEventsReturnsExactString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/events', MercureTopics::events());
    }

    public function testScriptTasksReturnsExactString(): void
    {
        $this->assertSame('/script-tasks', MercureTopics::scriptTasks());
    }

    public function testMediaRowsReturnsExactString(): void
    {
        /** @phpstan-ignore mercure.hardcodedTopic */
        $this->assertSame('/media/rows', MercureTopics::mediaRows());
    }

    public function testEmbeddedTextIsScopedToOneVideo(): void
    {
        $this->assertSame('/subtitles/embedded/42', MercureTopics::embeddedText(42));
    }

    /**
     * The Mercure 1 hub drops an update for a subscriber that names a URI template, so every
     * topic is an exact name. A topic method takes only int arguments, because a string
     * argument could carry a template into the name.
     */
    public function testEveryTopicIsAnExactName(): void
    {
        $topics = [];
        foreach ((new \ReflectionClass(MercureTopics::class))->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_STATIC) as $method) {
            foreach ($method->getParameters() as $parameter) {
                self::assertSame('int', (string) $parameter->getType(), $method->getName() . '($' . $parameter->getName() . ')');
            }
            $topic = $method->invokeArgs(null, array_fill(0, $method->getNumberOfParameters(), 7));
            self::assertIsString($topic);
            $topics[$method->getName()] = $topic;
        }

        self::assertGreaterThan(8, count($topics));
        self::assertSame([], array_filter($topics, static fn(string $topic): bool => strpbrk($topic, '{}') !== false));
    }

    /** Every subscribe URL in `src/` names its topics as a list of MercureTopics calls. */
    public function testEverySubscribeListNamesOnlyCatalogTopics(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $calls = 0;
        $strays = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertNotFalse($source);
            if (!str_contains($source, 'subscribeUrl(')) {
                continue;
            }
            [$found, $stray] = self::subscribeLists($source);
            $calls += $found;
            foreach ($stray as $line) {
                $strays[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) . ':' . $line;
            }
        }

        self::assertGreaterThan(30, $calls);
        self::assertSame([], $strays);
    }

    public function testTheSubscribeListDetectorFlagsALiteralAndAVariable(): void
    {
        self::assertSame([4, [2, 3, 4]], self::subscribeLists(<<<'PHP'
            <?php
            $settings->subscribeUrl([\App\Realtime\Mercure\MercureTopics::tasks(), '/x/{id}']);
            $settings->subscribeUrl([$topic]);
            $settings->subscribeUrl($topics);
            $settings->subscribeUrl([\App\Realtime\Mercure\MercureTopics::mem()]);
            PHP));
    }

    /**
     * The number of subscribeUrl() calls in the source, and the line of each one whose
     * argument is not a list of MercureTopics calls.
     *
     * @return array{int, list<int>}
     */
    private static function subscribeLists(string $source): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        $calls = (new NodeFinder())->find($nodes, static fn(Node $node): bool => $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'subscribeUrl');

        $stray = [];
        foreach ($calls as $call) {
            \assert($call instanceof Node\Expr\MethodCall);
            $list = $call->getArgs()[0]->value ?? null;
            $catalogOnly = $list instanceof Node\Expr\Array_ && array_all(
                $list->items,
                static fn(Node\ArrayItem $item): bool => $item->value instanceof Node\Expr\StaticCall
                    && $item->value->class instanceof Node\Name
                    && $item->value->class->toString() === MercureTopics::class,
            );
            if (!$catalogOnly) {
                $stray[] = $call->getStartLine();
            }
        }

        return [count($calls), $stray];
    }
}
