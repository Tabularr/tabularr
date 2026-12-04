<?php

declare(strict_types=1);

namespace Site\View;

/**
 * The addresses of one website on three hosts, as a page on any of them links to the others.
 *
 * A link to the host the page is on is a path, and a link to another is a whole address. A
 * preview on this machine serves each host on a port of its own, so its links stay on this machine.
 */
final readonly class SiteUrls
{
    public const string MAIN = 'https://tabularr.com';

    public const string PRESETS = 'https://presets.tabularr.com';

    public const string FEEDBACK = 'https://feedback.tabularr.com';

    /**
     * Tabularr's repository on GitHub, which every link to the code, the issues, or the private
     * reporting of a security problem starts from.
     */
    public const string GITHUB = 'https://github.com/tabularr/tabularr';

    /** @var array<string, int> The port each host's local preview listens on. */
    public const array LOCAL_PORTS = [self::MAIN => 8861, self::PRESETS => 8862, self::FEEDBACK => 8871];

    /** @var array<string, string> Each host's address as this page links to it, empty for its own. */
    private array $bases;

    /**
     * @param string $here    The host the page is on, such as `MAIN`.
     * @param string $machine The name a local preview was opened by, such as `127.0.0.1`, or the
     *                        empty string on the real hosts.
     */
    public function __construct(
        public string $here,
        string $machine = '',
    ) {
        $bases = [];
        foreach (self::LOCAL_PORTS as $host => $port) {
            $bases[$host] = match (true) {
                $host === $here  => '',
                $machine === ''  => $host,
                default          => 'http://' . $machine . ':' . $port,
            };
        }
        $this->bases = $bases;
    }

    /** The address of a path on tabularr.com. */
    public function main(string $path): string
    {
        return $this->bases[self::MAIN] . $path;
    }

    /** The address of a path on presets.tabularr.com. */
    public function presets(string $path = '/'): string
    {
        return $this->bases[self::PRESETS] . $path;
    }

    /** The address of a path on feedback.tabularr.com. */
    public function feedback(string $path = '/'): string
    {
        return $this->bases[self::FEEDBACK] . $path;
    }
}
