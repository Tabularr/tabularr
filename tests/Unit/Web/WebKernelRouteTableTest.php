<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Web\Routing\RouteTable;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The kernel hands the route table its controllers by position, so each one it resolves is the class the
 * table's parameter at that position takes. A controller added to one and not the other fails the first
 * request of every page, which no test that builds its own routes sees.
 */
final class WebKernelRouteTableTest extends TestCase
{
    public function testTheKernelResolvesEachParameterOfTheRouteTableInOrder(): void
    {
        $kernel = (string) file_get_contents(__DIR__ . '/../../../src/Web/WebKernel.php');
        $start = strpos($kernel, 'RouteTable::register(');
        self::assertNotFalse($start, 'The kernel no longer registers the routes this way.');
        $end = strpos($kernel, ');', $start);
        self::assertNotFalse($end);
        preg_match_all('~\$this->resolve\(\$container,\s*\\\\?([\w\\\\]+)::class\)~', substr($kernel, $start, $end - $start), $resolved);
        $short = static fn(string $class): string => substr($class, (int) strrpos('\\' . $class, '\\'));

        $parameters = array_slice((new ReflectionMethod(RouteTable::class, 'register'))->getParameters(), 1);
        $wanted = array_map(static function (\ReflectionParameter $parameter): string {
            $type = $parameter->getType();

            return $type instanceof ReflectionNamedType ? $type->getName() : '';
        }, $parameters);

        self::assertSame(array_map($short, $wanted), array_map($short, $resolved[1]));
    }
}
