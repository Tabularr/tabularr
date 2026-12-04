<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * Builds the {@see PortListenerTable} that can answer for the host this is running on.
 *
 * It is a factory rather than a constructor branch, so the two implementations stay
 * independently testable from captured output, which neither box can produce for the other.
 */
final class PortListenerTableFactory
{
    public function forThisHost(): PortListenerTable
    {
        return $this->forHost(HostPlatform::current());
    }

    /**
     * The table `bin/check-port.php` asks whether the server can bind, which also reports a
     * socket bound to the port and not listening.
     *
     * On Windows that costs two `netstat` reads whenever iphlpapi finds the port free, which a
     * check run once at install and start-up can pay. A caller that reads the
     * table for a listener's pid uses {@see forThisHost()} and pays nothing.
     */
    public function forPortCheck(): PortListenerTable
    {
        return $this->forHost(HostPlatform::current(), true);
    }

    /**
     * The dispatch, with the host's identity passed in rather than read.
     *
     * It is split out for the reason {@see CommandOutputReader} is not final. The two
     * implementations parse output neither box can produce for the other, and a choice made
     * from {@see HostPlatform::current()} inline can be exercised one way per machine, so
     * swapping the arms produces no failure on either. Here both arms are assertable
     * everywhere. Production does not call this directly. `$asksForBoundSockets` matters on
     * Windows only, because neither `ss -l` nor macOS `lsof` reports a bound socket as listening.
     */
    public function forHost(HostPlatform $platform, bool $asksForBoundSockets = false): PortListenerTable
    {
        $reader = new CommandOutputReader();

        return match ($platform) {
            HostPlatform::Windows => new WindowsPortListenerTable($reader, new IpHelperTcpListeners(), $asksForBoundSockets),
            HostPlatform::MacOs => new MacOsPortListenerTable($reader),
            HostPlatform::Linux, HostPlatform::Other => new PosixPortListenerTable($reader),
        };
    }
}
