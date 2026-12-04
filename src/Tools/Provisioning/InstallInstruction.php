<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * What a user runs to install something on this host, ready for a page or a log line.
 *
 * A host with commands reads the lead and the commands in order. A host without them reads
 * the sentence in `otherwise`. Notes follow either one, as sentences of their own.
 */
final readonly class InstallInstruction
{
    /**
     * @param string       $lead      The words before the commands, such as "Install it with".
     * @param list<string> $commands  The commands in the order they run, each as typed.
     * @param string       $otherwise The sentence a host with no commands reads instead.
     * @param list<string> $notes     Sentences that follow, such as the key dnf asks about.
     */
    public function __construct(
        public string $lead,
        public array $commands,
        public string $otherwise,
        public array $notes = [],
    ) {}

    /** The instruction as one sentence without its closing period, for plain text. */
    public function sentence(): string
    {
        if ($this->commands === []) {
            return $this->otherwise;
        }

        return $this->lead . ' ' . implode(', then ', $this->commands);
    }
}
