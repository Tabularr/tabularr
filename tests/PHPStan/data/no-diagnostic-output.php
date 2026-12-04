<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\DiagnosticOutput;

use App\Core\Logging\LoggerInterface;

/**
 * Flagged: five ways of emitting a message that route around the injected Logger. So
 * none of them reach `logs/`, obey `minimum_log_level` / `--silent`, or follow the
 * per-task log redirect.
 */
final class ServiceShoutingIntoTheVoid
{
    public function report(string $path, object $payload): void
    {
        error_log('could not read ' . $path);
        trigger_error('could not read ' . $path, E_USER_WARNING);
        user_error('could not read ' . $path);
        var_dump($payload);
        debug_print_backtrace();
    }
}

/**
 * Flagged: the return-mode pair called in OUTPUT mode. `print_r($x)` and
 * `var_export($x)` print, they do not return.
 */
final class ServicePrintingAValue
{
    public function report(object $payload): void
    {
        print_r($payload);
        var_export($payload);
        print_r($payload, false);
    }
}

/**
 * An allowlisted class, exempt for `trigger_error` and nothing else. Standing in for
 * `Result`'s documented getValue()-on-a-failure tripwire and for the stream wrapper that
 * reproduces the Drive filesystem's warning-on-failed-read: both need to raise an
 * `E_USER_WARNING`, and neither has any business writing to the SAPI error log.
 */
final class ClassAllowlistedForOneFunction
{
    public function tripwire(object $payload): void
    {
        // NOT flagged: this is the exemption.
        trigger_error('getValue() on a failure', E_USER_WARNING);

        // Flagged: the exemption is per function, so the rest of the family still applies.
        error_log('but not this');
        var_dump($payload);
    }
}

/**
 * NOT flagged: the same two functions used the way a log message is built. Rendering a
 * value into a string that is then handed to the Logger.
 */
final class ServiceLoggingProperly
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function report(string $path, object $payload): void
    {
        $this->logger->warning(
            'could not read ' . $path . ': ' . print_r($payload, true) . ' ' . var_export($path, true),
            'ServiceLoggingProperly',
        );
    }
}
