<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * A running host firewall that turns other computers away from the app's port, and the
 * commands that open it.
 *
 * {@see HostFirewall} finds it and the install report prints it. The commands carry `sudo`,
 * because the report is read by the person who installed the package and runs them at their
 * own prompt. A gap with no command is a rule that turns those computers away on purpose.
 */
final readonly class FirewallGap
{
    /**
     * @param string       $reason   Why other computers cannot reach the port, as a clause, such
     *                               as "firewalld's public zone does not allow port 7676".
     * @param list<string> $commands The commands that open the port, in the order they run, or
     *                               none when only overriding a rule would open it.
     */
    public function __construct(
        public string $reason,
        public array $commands,
    ) {}
}
