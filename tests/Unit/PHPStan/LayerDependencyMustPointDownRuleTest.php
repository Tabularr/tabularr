<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\LayerDependencyMustPointDownRule;

/**
 * Pins the rule on a fixture with its own layers, and the real layer table against the tree.
 *
 * @extends RuleTestCase<LayerDependencyMustPointDownRule>
 */
final class LayerDependencyMustPointDownRuleTest extends RuleTestCase
{
    private const string APP_DIR = __DIR__ . '/../../../src';

    protected function getRule(): Rule
    {
        return new LayerDependencyMustPointDownRule(
            [
                ['name' => 'base', 'isolated' => false, 'namespaces' => ['App\Base', 'App\Plug\Registry']],
                ['name' => 'mid', 'isolated' => false, 'namespaces' => ['App\Mid', 'App\Other']],
                ['name' => 'edge', 'isolated' => true, 'namespaces' => ['App\EdgeA', 'App\EdgeB', 'App\Plug\*']],
                ['name' => 'top', 'isolated' => false, 'namespaces' => ['App\Top', 'App\Mid\Runner']],
            ],
            ['App\EdgeA\Vocab'],
            [['from' => 'App\Mid\Dispatcher', 'to' => 'App\EdgeA\Client', 'reason' => 'The fixture dispatches to one adapter.']],
        );
    }

    public function testFlagsEveryNameThatPointsUpAndLeavesTheRestAlone(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/layer-dependency-must-point-down.php'],
            [
                [$this->upward('App\Base\Service', 'App\Mid\Thing', 'base', 'App\Base', 'mid', 'App\Mid'), 16],
                [$this->upward('App\Base\Service', 'App\Top\Helper', 'base', 'App\Base', 'top', 'App\Top'), 23],
                [$this->sideways('App\Mid\Dispatcher', 'App\EdgeA\Other', 'App\Mid', 'App\EdgeA'), 58],
                [$this->upward('App\Mid\UsesRunner', 'App\Mid\Runner\Job', 'mid', 'App\Mid', 'top', 'App\Mid\Runner'), 78],
                [$this->isolated('App\EdgeA\Client', 'App\EdgeB\Thing'), 103],
                [$this->isolated('App\EdgeA\Client', 'App\EdgeB\Failure'), 104],
                ['App\EdgeA\Vocab is a layer vocabulary type, so it may not name App\Base\Service. Any layer may name it only because it imports nothing from App.', 122],
                ['App\Nowhere is in no layer. Add its namespace to LayerDependencyMustPointDownRule::LAYERS and to CODING_STANDARDS.md "Layers".', 134],
                [$this->upward('App\Plug\Registry\Port', 'App\Plug\Alpha\Client', 'base', 'App\Plug\Registry', 'edge', 'App\Plug\Alpha'), 146],
                ['App\Plug\Alpha\Client references App\Plug\Beta\Thing, but App\Plug\Alpha and App\Plug\Beta are edge namespaces, which do not depend on each other. Move the shared piece to a lower layer.', 158],
                ['App\Plug\Loose is in no layer. Add its namespace to LayerDependencyMustPointDownRule::LAYERS and to CODING_STANDARDS.md "Layers".', 170],
            ],
        );
    }

    /**
     * A new top-level namespace fails until it has a layer, so the table stays complete. A
     * wildcard row such as `App\Connections\*` covers its parent's directory.
     */
    public function testEveryNamespaceUnderAppHasALayer(): void
    {
        $configured = array_map(self::wildcardParent(...), $this->configuredNamespaces());
        foreach ((array) glob(self::APP_DIR . '/*', GLOB_ONLYDIR) as $dir) {
            $namespace = 'App\\' . basename((string) $dir);
            self::assertContains($namespace, $configured, $namespace . ' has no layer in LayerDependencyMustPointDownRule::LAYERS.');
        }
    }

    /** A wildcard row names a parent directory that exists, and an explicit row its own. */
    public function testEveryConfiguredNamespaceExists(): void
    {
        foreach ($this->configuredNamespaces() as $namespace) {
            $directory = self::wildcardParent($namespace);
            self::assertDirectoryExists(self::APP_DIR . '/' . str_replace('\\', '/', substr($directory, 4)), $namespace . ' is in the layer table but not in src/.');
        }
    }

    /** The connection registry is Foundation, and every other child of `App\Connections` is its own adapter. */
    public function testTheConnectionsWildcardMakesEachAdapterItsOwnUnitBesideAFoundationRegistry(): void
    {
        $namespaces = array_column(LayerDependencyMustPointDownRule::LAYERS, 'namespaces', 'name');
        $isolated = array_column(LayerDependencyMustPointDownRule::LAYERS, 'isolated', 'name');

        self::assertContains('App\Connections\Registry', $namespaces['foundation']);
        self::assertContains('App\Connections\*', $namespaces['adapter']);
        self::assertTrue($isolated['adapter'], 'Each adapter under App\Connections is isolated from the others.');
    }

    /** The namespace a wildcard row's children sit under, or the row itself when it is explicit. */
    private static function wildcardParent(string $namespace): string
    {
        return str_ends_with($namespace, '\*') ? substr($namespace, 0, -2) : $namespace;
    }

    /** An allowed edge names two real classes, gives its reason, and is still used, so none outlives its code. */
    public function testEveryAllowedEdgeIsExplainedAndStillUsed(): void
    {
        foreach (LayerDependencyMustPointDownRule::ALLOWED_EDGES as $edge) {
            $label = $edge['from'] . ' to ' . $edge['to'];
            self::assertTrue($this->typeExists($edge['from']), $label . ': the source class does not exist.');
            self::assertTrue($this->typeExists($edge['to']), $label . ': the target class does not exist.');
            self::assertMatchesRegularExpression('/^[A-Z].+\.$/', $edge['reason'], $label . ': the reason is one sentence.');

            $file = (string) (new \ReflectionClass($edge['from']))->getFileName();
            $short = substr($edge['to'], (int) strrpos($edge['to'], '\\') + 1);
            self::assertMatchesRegularExpression(
                '/\b' . preg_quote($short, '/') . '\b/',
                (string) preg_replace('/^use [^;]+;$/m', '', (string) file_get_contents($file)),
                $label . ': the source no longer names the target, so the edge is stale.',
            );
        }
    }

    /**
     * No type is vocabulary. A lower layer reads a connection type's facts from
     * ConnectionTypes, so a type any layer may name is a new decision, which CODING_STANDARDS
     * "Layers" and this test both record.
     */
    public function testNoTypeIsVocabulary(): void
    {
        self::assertSame([], LayerDependencyMustPointDownRule::VOCABULARY);
    }

    /** @return list<string> */
    private function configuredNamespaces(): array
    {
        $namespaces = [];
        foreach (LayerDependencyMustPointDownRule::LAYERS as $layer) {
            foreach ($layer['namespaces'] as $namespace) {
                $namespaces[] = $namespace;
            }
        }

        return $namespaces;
    }

    private function typeExists(string $type): bool
    {
        return class_exists($type) || interface_exists($type) || enum_exists($type) || trait_exists($type);
    }

    private function upward(string $class, string $referenced, string $from, string $fromUnit, string $to, string $toUnit): string
    {
        return \sprintf(
            '%s references %s, but the %s layer (%s) may not depend on the %s layer (%s). Move the shared piece down, or declare a port in %s that %s implements. See CODING_STANDARDS.md "Layers".',
            $class,
            $referenced,
            $from,
            $fromUnit,
            $to,
            $toUnit,
            $fromUnit,
            $toUnit,
        );
    }

    private function sideways(string $class, string $referenced, string $fromUnit, string $toUnit): string
    {
        return $this->upward($class, $referenced, 'mid', $fromUnit, 'edge', $toUnit);
    }

    private function isolated(string $class, string $referenced): string
    {
        return \sprintf(
            '%s references %s, but App\EdgeA and App\EdgeB are edge namespaces, which do not depend on each other. Move the shared piece to a lower layer.',
            $class,
            $referenced,
        );
    }
}
