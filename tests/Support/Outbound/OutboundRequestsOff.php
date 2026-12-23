<?php

declare(strict_types=1);

namespace Tests\Support\Outbound;

use App\Core\Http\StandInServices;
use App\Core\Process\ProcessSwitch;

/**
 * Keeps {@see ProcessSwitch::OutboundRequests} set in the environment of the test process, so
 * no test and no child process a test starts sends a request off this machine.
 *
 * A child process inherits the environment block of the process that starts it, which is why
 * the switch lives there: a scan's parallel lanes, a worker, or a `bin/` script that a test
 * starts boots its own HTTP client, which no stand-in transport inside the test reaches, and the
 * client refuses every request while the switch is set.
 *
 * `tests/bootstrap.php` sets the switch once, and {@see NoOutboundRequestsExtension} sets it
 * again and empties the stand-in list before every test class and every test, so what one test
 * changes ends with it. A test whose child process delivers to a receiver the test runs lists
 * the receiver with {@see allowStandIn()}, and a test of the HTTP client itself, which sends
 * only to listeners it opens on this machine, uses {@see SendsRequestsOnlyToItsOwnListeners}.
 */
final class OutboundRequestsOff
{
    private function __construct() {}

    /** Puts the switch into this process's environment, which every child it starts inherits, and lists no stand-in. */
    public static function apply(): void
    {
        putenv(ProcessSwitch::OutboundRequests->value . '=1');
        putenv(StandInServices::ENV_VAR);
    }

    /** Lets this test and its children reach a receiver the test runs on this machine at this port. */
    public static function allowStandIn(int $port): void
    {
        $listed = (string) getenv(StandInServices::ENV_VAR);
        putenv(StandInServices::ENV_VAR . '=' . ($listed === '' ? '' : $listed . ',') . '127.0.0.1:' . $port);
    }

    /**
     * Takes the switch out while a request runs that never leaves the process, and puts it back.
     *
     * @template T
     * @param \Closure(): T $request
     * @return T
     */
    public static function liftedFor(\Closure $request): mixed
    {
        $was = getenv(ProcessSwitch::OutboundRequests->value);
        putenv(ProcessSwitch::OutboundRequests->value);
        try {
            return $request();
        } finally {
            if ($was !== false) {
                putenv(ProcessSwitch::OutboundRequests->value . '=' . $was);
            }
        }
    }

    /** Takes the switch out for this test, whose requests go only to listeners it opened itself. */
    public static function liftForThisTest(): void
    {
        putenv(ProcessSwitch::OutboundRequests->value);
    }
}
