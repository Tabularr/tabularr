<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel\Definitions;

use DI\Definition\Helper\AutowireDefinitionHelper;
use DI\Definition\Helper\CreateDefinitionHelper;
use DI\Definition\ObjectDefinition;
use PHPUnit\Framework\TestCase;

/**
 * A service that a class takes as an optional constructor parameter, so the tests that need none can leave it
 * out, is passed by the container, because the container builds the class with null otherwise and nothing
 * fails: the class only stops doing what the service was for. Each such parameter says so in its docblock, with
 * "the container names it", and this test holds that its class's definition names it.
 */
final class ContainerNamesTheOptionalServicesTest extends TestCase
{
    private const string MARK = 'container names it';

    public function testEveryOptionalServiceTheContainerNamesIsNamedByItsDefinition(): void
    {
        $definitions = [];
        foreach (glob(dirname(__DIR__, 4) . '/src/Kernel/Definitions/*Definitions.php') ?: [] as $file) {
            $provider = 'App\\Kernel\\Definitions\\' . basename($file, '.php');
            $listed = method_exists($provider, 'definitions') ? $provider::definitions() : [];
            if (is_array($listed)) {
                $definitions += $listed;
            }
        }

        $checked = [];
        foreach (self::markedParameters() as [$class, $position, $name]) {
            $definition = $definitions[$class] ?? null;
            self::assertTrue(
                $definition instanceof AutowireDefinitionHelper || $definition instanceof CreateDefinitionHelper,
                "$class takes \$$name from the container, so the container defines $class with autowire() or create().",
            );
            $object = $definition->getDefinition($class);
            self::assertInstanceOf(ObjectDefinition::class, $object);
            self::assertArrayHasKey(
                $position,
                $object->getConstructorInjection()?->getParameters() ?? [],
                "The definition of $class names its \$$name with ->constructorParameter('$name', ...), or the container builds it with null.",
            );
            $checked[] = "$class::\$$name";
        }

        self::assertGreaterThanOrEqual(20, count($checked), 'The test finds the parameters it holds.');
    }

    /** @return list<array{class-string, int, string}> */
    private static function markedParameters(): array
    {
        $found = [];
        $source = dirname(__DIR__, 4) . '/src';
        /** @var iterable<\SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $code = (string) file_get_contents($path);
            if (!str_contains($code, self::MARK)
                || preg_match('/^namespace ([^;]+);/m', $code, $namespace) !== 1
                || preg_match('/^(?:final |abstract |readonly )*class (\w+)/m', $code, $declared) !== 1) {
                continue;
            }
            $class = $namespace[1] . '\\' . $declared[1];
            self::assertTrue(class_exists($class), $class);
            $constructor = (new \ReflectionClass($class))->getConstructor();
            $own = (string) ($constructor?->getDocComment() ?: '');
            foreach ($constructor?->getParameters() ?? [] as $position => $parameter) {
                $name = $parameter->getName();
                $doc = $parameter->isPromoted() ? (string) ((new \ReflectionProperty($class, $name))->getDocComment() ?: '') : '';
                $saysSo = str_contains($doc, self::MARK)
                    || preg_match('/@param[^\n]*\$' . preg_quote($name, '/') . '\b[^\n]*' . preg_quote(self::MARK, '/') . '/', $own) === 1;
                if ($saysSo) {
                    $found[] = [$class, $position, $name];
                }
            }
        }

        return $found;
    }
}
