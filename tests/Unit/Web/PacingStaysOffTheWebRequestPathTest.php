<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\RequestPacer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * No web controller may reach the media-server notify path, because that path now sleeps.
 *
 * {@see RequestPacer} waits synchronously, and holds an exclusive lock while it does. That
 * is only acceptable in a task worker, where a job taking a few seconds longer is what a
 * job is. On a request thread the same code would park a FrankenPHP worker. Of which
 * there are two by default. Behind a media server's gap, and a page load would hang for a
 * reason nothing on the page could explain.
 *
 * Nothing structural stops it: the broadcaster is an ordinary container service, and
 * constructor-injecting it into a controller compiles, passes every other test and only
 * misbehaves under a burst. The comments on the pacer say "never on the web request path";
 * this is the part that checks.
 *
 * ## The walk is transitive, because the mistake would be
 *
 * Nobody injects a pacer into a controller. What actually happens is that a helper a
 * controller already takes grows a notify call. One constructor parameter, in a class the
 * controller's author never opens. And the pacer arrives on the request path through it.
 * A check that read only the controller's own signature would pass on the day that lands,
 * so this one follows every `App\` constructor parameter to the classes behind it.
 *
 * Interfaces end a branch: what stands behind one is decided by the container, not by the
 * signature, so reflection has nothing further to read. None of the interfaces reached
 * today is a notify class, and the notify classes are concrete. An interface between a
 * controller and the pacer would be a deliberate act, not the accident this guards.
 *
 * The three notify classes are named rather than the whole namespace: adding a fourth is
 * rare enough, and a list makes the failure message say which one arrived.
 */
final class PacingStaysOffTheWebRequestPathTest extends TestCase
{
    private const string CONTROLLER_DIRECTORY = __DIR__ . '/../../../src/Web/Controllers';

    private const string CONTROLLER_NAMESPACE = 'App\\Web\\Controllers\\';

    /** @var array<class-string, true> Every class this walk has already read. */
    private array $visited = [];

    /** @var list<string> Dependency chains that end at a notify class. */
    private array $offenders = [];

    /** @return list<class-string> */
    private static function forbidden(): array
    {
        return [
            LibraryChangeBroadcaster::class,
            MediaServerNotifier::class,
            RequestPacer::class,
        ];
    }

    public function testTheControllerDirectoryIsActuallyBeingRead(): void
    {
        self::assertNotEmpty(
            $this->controllers(),
            'No controllers found under ' . self::CONTROLLER_DIRECTORY
            . '. A test that scans nothing passes for the wrong reason.',
        );
    }

    /**
     * The other half of "scanned nothing": a walk that never recursed would read 43
     * signatures, find no notify class in any of them, and pass exactly as it does now.
     */
    public function testTheWalkReachesPastTheControllersThemselves(): void
    {
        $this->walkEveryController();

        self::assertGreaterThan(
            count($this->controllers()),
            count($this->visited),
            'The walk read only the controllers, so a notify class one constructor deeper '
            . 'would not have been seen.',
        );
    }

    public function testNoControllerConstructorTakesTheNotifyPath(): void
    {
        $this->walkEveryController();

        self::assertSame(
            [],
            $this->offenders,
            'A controller reached the media-server notify path, which sleeps under an '
            . 'exclusive lock. Launch a task instead: the broadcaster belongs to App\\Tasks. '
            . 'The chain above names every link, so cut whichever one does not belong.',
        );
    }

    private function walkEveryController(): void
    {
        $this->visited = [];
        $this->offenders = [];

        foreach ($this->controllers() as $controller) {
            $this->walk($controller, []);
        }
    }

    /**
     * @param class-string $class
     * @param list<string> $chain How this class was reached, controller first.
     */
    private function walk(string $class, array $chain): void
    {
        if (isset($this->visited[$class])) {
            return;
        }
        $this->visited[$class] = true;

        $constructor = (new ReflectionClass($class))->getConstructor();
        if ($constructor === null) {
            return;
        }

        $chain[] = $class;
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            // A union or intersection type is not one the container can autowire, so it
            // cannot be how a notify class arrives.
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();
            if (in_array($name, self::forbidden(), true)) {
                $this->offenders[] = implode(
                    ' -> ',
                    array_merge($chain, [$name . ' ($' . $parameter->getName() . ')']),
                );
                continue;
            }

            // Third-party classes cannot reach an App class of ours, and an interface's
            // implementation is a container binding rather than anything reflection can read.
            if (!str_starts_with($name, 'App\\') || interface_exists($name) || !class_exists($name)) {
                continue;
            }

            $this->walk($name, $chain);
        }
    }

    /** @return list<class-string> */
    private function controllers(): array
    {
        $classes = [];
        foreach (glob(self::CONTROLLER_DIRECTORY . '/*.php') ?: [] as $file) {
            $class = self::CONTROLLER_NAMESPACE . basename($file, '.php');
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
