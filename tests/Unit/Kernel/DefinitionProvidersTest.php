<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use App\Kernel\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Parity + collision guard for the DI definition providers.
 *
 * This is the behavior-preservation instrument for the Bootstrap DI
 * decomposition (docs/CODING_STANDARDS.md "Dependency Injection"). It anchors
 * two invariants that {@see \Tests\Integration\Kernel\ContainerDefinitionsResolveTest}
 * cannot see on its own:
 *
 *  1. The full set of registered definition keys never drifts during a pure move
 *     (a lost or renamed key fails against the committed fixture).
 *  2. No class is defined by two sources. {@see array_merge()} would silently let
 *     the later source win, and the flat, deduped {@see Bootstrap::definitionKeys()}
 *     list cannot reveal that.
 *
 * When a definition is *deliberately* added, removed, or renamed, update
 * tests/Unit/Kernel/fixtures/definition-keys.txt in the same commit.
 */
final class DefinitionProvidersTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/fixtures/definition-keys.txt';

    public function testDefinitionKeysMatchCommittedFixture(): void
    {
        $bootstrap = new Bootstrap();

        self::assertSame(
            $this->expectedKeys(),
            $bootstrap->definitionKeys(),
            "Registered DI definition keys drifted from the committed fixture "
            . "(tests/Unit/Kernel/fixtures/definition-keys.txt).\n"
            . "If this change is intentional (a definition added/removed/renamed), "
            . "regenerate the fixture in the same commit.",
        );
    }

    public function testNoDefinitionKeyIsDefinedByTwoSources(): void
    {
        $bootstrap = new Bootstrap();

        /** @var array<string, string> $seen key => owning source label */
        $seen = [];
        $collisions = [];
        foreach ($bootstrap->definitionSources() as $label => $definitions) {
            foreach (array_keys($definitions) as $key) {
                if (isset($seen[$key])) {
                    $collisions[] = sprintf(
                        '%s is defined by both "%s" and "%s"',
                        $key,
                        $seen[$key],
                        $label,
                    );
                    continue;
                }
                $seen[$key] = $label;
            }
        }

        self::assertSame(
            [],
            $collisions,
            "A DI definition key is defined by more than one provider; array_merge() "
            . "would silently keep only the last one:\n  " . implode("\n  ", $collisions),
        );
    }

    /**
     * @return string[] sorted, matching Bootstrap::definitionKeys()
     */
    private function expectedKeys(): array
    {
        $raw = file_get_contents(self::FIXTURE);
        self::assertNotFalse($raw, 'Could not read the definition-keys fixture.');

        $keys = array_values(array_filter(
            array_map('trim', explode("\n", $raw)),
            static fn(string $line): bool => $line !== '',
        ));
        sort($keys);

        return $keys;
    }
}
