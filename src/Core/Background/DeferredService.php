<?php

declare(strict_types=1);

namespace App\Core\Background;

use Closure;
use ReflectionClass;
use Throwable;

/**
 * A service that is made when it is first used, for the services a duty of the background runner
 * needs only once it has something to do.
 *
 * The runner is always there, and it keeps the code of every class it loaded until it ends, so a
 * service that a duty uses now and then would cost every computer its memory all day. The duty
 * holds PHP's own lazy proxy of the service, which has the service's class, so the duty takes and
 * calls it as any other service, and the first call makes it with everything it needs.
 */
final class DeferredService
{
    /**
     * A stand-in of `$class` that `$make` makes at its first use. A failure to make it is thrown
     * as {@see DutyServiceNotMade}, and the next use tries again.
     *
     * @template T of object
     * @param class-string<T> $class The class `$make` returns an instance of.
     * @param Closure(): T $make
     * @return T
     */
    public static function of(string $class, Closure $make): object
    {
        return (new ReflectionClass($class))->newLazyProxy(static function () use ($make): object {
            try {
                return $make();
            } catch (Throwable $cause) {
                throw new DutyServiceNotMade($cause->getMessage(), 0, $cause);
            }
        });
    }

    /**
     * Makes the services that are still stand-ins. A duty calls it once it has something to do and
     * before it changes anything, where a service that failed only later would leave its work
     * done in part, or where a `catch` of its own would take the failure for one of the work's.
     */
    public static function make(object ...$services): void
    {
        foreach ($services as $service) {
            (new ReflectionClass($service))->initializeLazyObject($service);
        }
    }
}
