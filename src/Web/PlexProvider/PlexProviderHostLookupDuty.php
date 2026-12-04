<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\Config;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * Looks up the host names that Plex connections name, while the provider is on, and writes their
 * addresses to {@see PlexProviderHostAddresses}, which tells a request to the provider which
 * connection it came from without a lookup of its own.
 *
 * Every name is looked up again once a minute, so a changed address is learned within that minute,
 * and a name that no lookup has answered yet, such as the host of a connection saved a moment ago,
 * is looked up at the next pass, which comes within {@see CHECK_SECONDS}. A connection that names an
 * address, or a name of this machine, needs no lookup and is left out. A lookup waits for as long as
 * the system's resolver does, which holds the background runner for that long, as a connection
 * check does, and never holds a page.
 */
final class PlexProviderHostLookupDuty implements BackgroundDuty
{
    /** How long one lookup of a name is used before it is looked up again. */
    private const float LOOKUP_SECONDS = 60.0;

    /** How often the duty checks for a name that has not been looked up yet. */
    private const int CHECK_SECONDS = 5;

    private ?float $lastLookup = null;

    private ?float $lastCheck = null;

    /**
     * @param \Closure(string): list<string> $lookUp the addresses of a host name,
     *        {@see PlexProviderHostAddresses::lookUp()} outside tests
     */
    public function __construct(
        private readonly PlexProviderServers $servers,
        private readonly PlexProviderHostAddresses $addresses,
        private readonly ThisMachineNames $thisMachine,
        private readonly Config $config,
        private readonly MonotonicClock $clock,
        private readonly \Closure $lookUp,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'plex-provider-host-lookup';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastCheck === null ? 0
            : max(0, (int) ceil(self::CHECK_SECONDS - ($this->clock->now() - $this->lastCheck)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $now = $this->clock->now();
        $this->lastCheck = $now;
        if (!$this->config->fileSettingBool(PlexProviderGate::SETTING)) {
            return Result::noOp();
        }
        $names = $this->names();
        $known = $this->addresses->hosts();
        $due = $this->lastLookup === null || $now - $this->lastLookup >= self::LOOKUP_SECONDS || $now < $this->lastLookup;
        $new = array_diff($names, array_keys($known));
        $gone = array_diff(array_keys($known), $names);
        if (!$due && $new === [] && $gone === []) {
            return Result::noOp();
        }
        $hosts = [];
        foreach ($names as $name) {
            $hosts[$name] = $due || in_array($name, $new, true)
                ? array_values(array_unique(array_map(ThisMachineNames::canonical(...), ($this->lookUp)($name))))
                : $known[$name] ?? [];
        }
        if ($due) {
            $this->lastLookup = $now;
        }

        return $this->addresses->write($hosts)
            ? Result::success('', LogLevel::Debug)
            : Result::fileSystemFailure('The addresses of the Plex connections\' host names could not be written to ' . PlexProviderHostAddresses::FILE_NAME . '.');
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * The host names of the Plex connections that need a lookup, in canonical form.
     *
     * @return list<string>
     */
    private function names(): array
    {
        $names = [];
        foreach ($this->servers->all() as $connection) {
            $host = parse_url($this->servers->baseUrl($connection), PHP_URL_HOST);
            $host = is_string($host) ? ThisMachineNames::canonical($host) : '';
            if ($host !== '' && IpRange::normalize($host) === null && !$this->thisMachine->names($host) && !in_array($host, $names, true)) {
                $names[] = $host;
            }
        }

        return $names;
    }
}
