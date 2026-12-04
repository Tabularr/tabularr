<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * Every task an example of `api/openapi.yaml` names is a task this app has, under its own name,
 * so a reader who copies an example calls a task that exists. A task key and its name are read
 * wherever an example object holds them side by side.
 */
final class OpenApiExamplesAreRealTest extends TestCase
{
    public function testEveryTaskAnExampleNamesExistsUnderItsName(): void
    {
        $registry = new TaskRegistry();
        $wrong = [];
        $seen = 0;
        foreach (self::objects(OpenApiResponseValidator::rawDocument(), '') as [$pointer, $object]) {
            $key = $object->taskKey ?? $object->key ?? null;
            if (!is_string($key) || preg_match('/^[0-9a-f]{8}$/', $key) !== 1 || !str_contains($pointer, '/example')) {
                continue;
            }
            $definition = $registry->get($key);
            $name = $object->taskName ?? (isset($object->handle) ? ($object->name ?? null) : null);
            $seen++;
            if ($definition === null) {
                $wrong[] = $pointer . ' names the task ' . $key . ', which does not exist.';
            } elseif (is_string($name) && $name !== $definition->getLabel()) {
                $wrong[] = $pointer . ' calls ' . $key . ' "' . $name . '", which is "' . $definition->getLabel() . '".';
            }
        }

        self::assertSame([], $wrong);
        self::assertGreaterThan(10, $seen, 'The walk lost the examples.');
    }

    /**
     * Every object of the document with the JSON Pointer that leads to it.
     *
     * @return iterable<array{string, object}>
     */
    private static function objects(mixed $node, string $pointer): iterable
    {
        if (is_object($node)) {
            yield [$pointer, $node];
            foreach (get_object_vars($node) as $name => $child) {
                yield from self::objects($child, $pointer . '/' . $name);
            }
        } elseif (is_array($node)) {
            foreach ($node as $index => $child) {
                yield from self::objects($child, $pointer . '/' . $index);
            }
        }
    }
}
