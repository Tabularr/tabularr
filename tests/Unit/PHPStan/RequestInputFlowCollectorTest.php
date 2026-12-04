<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Collectors\RequestInputFlowCollector;

/**
 * Pins what {@see RequestInputFlowCollector} hands PHPStan to keep in its result cache, which PHP
 * compiles whole at the start of every run over the whole tree: one line of text per node, which
 * reads back as the facts with every key and the file PHPStan keyed it by.
 *
 * @extends RuleTestCase<Rule<CollectedDataNode>>
 */
final class RequestInputFlowCollectorTest extends RuleTestCase
{
    /** @var list<array{string, mixed}> what the collector kept, by the file PHPStan keyed it by */
    private static array $kept = [];

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/request-json.neon'];
    }

    protected function getRule(): Rule
    {
        return new /** @implements Rule<CollectedDataNode> */ class implements Rule {
            public function getNodeType(): string
            {
                return CollectedDataNode::class;
            }

            /** @param CollectedDataNode $node */
            public function processNode(Node $node, Scope $scope): array
            {
                foreach ($node->get(RequestInputFlowCollector::class) as $file => $values) {
                    foreach ($values as $value) {
                        RequestInputFlowCollectorTest::keep((string) $file, $value);
                    }
                }

                return [];
            }
        };
    }

    protected function getCollectors(): array
    {
        return [new RequestInputFlowCollector(self::getContainer()->getByType(ReflectionProvider::class), sourceOnly: false)];
    }

    public static function keep(string $file, mixed $value): void
    {
        self::$kept[] = [$file, $value];
    }

    /** @return list<array{string, mixed}> */
    private static function kept(): array
    {
        return self::$kept;
    }

    public function testEachNodesFactsAreKeptAsOneLineThatReadsBackWithEveryKey(): void
    {
        self::$kept = [];
        $fixture = __DIR__ . '/../../PHPStan/data/request-json/flagged.php';

        $this->analyse([$fixture], []);

        $kept = self::kept();
        self::assertNotSame([], $kept);
        $kinds = [];
        foreach ($kept as [$file, $value]) {
            self::assertIsString($value);
            self::assertStringNotContainsString("\n", $value);
            // The file is the key, so no fact names it again.
            self::assertStringNotContainsString(basename($fixture), $value);
            $facts = RequestInputFlowCollector::facts($value, $file);
            self::assertNotSame([], $facts);
            foreach ($facts as $fact) {
                self::assertSame(['kind', 'fn', 'file', 'line', 'to', 'vars', 'direct', 'callee', 'arg', 'params', 'as', 'whole'], array_keys($fact));
                self::assertSame(in_array($fact['kind'], ['sink', 'call'], true) ? $file : '', $fact['file']);
                $kinds[$fact['kind']] = true;
            }
        }
        // The fixture gives every kind, so each is read back.
        self::assertEqualsCanonicalizing(['params', 'flow', 'sink', 'call', 'propset', 'return', 'retarg'], array_keys($kinds));
    }
}
