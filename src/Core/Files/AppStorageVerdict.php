<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Whether this process's boot found the data root's critical directories usable, which is what
 * `/api/health` reports as `storage`.
 *
 * It is the boot probe's answer held in memory. The health route may read nothing but files
 * while the migration gate is closed, and the probe already paid for the answer, so the
 * composition root sets this once per process from {@see DirectoryWriteProbe}'s verdicts. A
 * database or runtime directory the app cannot write, or one that gives its files to another
 * account, fails it.
 */
final readonly class AppStorageVerdict
{
    /** @param list<string> $failedLabels The {@see AppDirectories} labels that failed. */
    private function __construct(
        public array $failedLabels,
    ) {}

    /** @param array<string, WriteProbeResult> $probes The boot's verdicts keyed by label. */
    public static function fromBootProbes(array $probes): self
    {
        $failed = [];
        foreach ($probes as $label => $probe) {
            if (AppDirectories::isCritical($label)
                && ($probe->status === WriteProbeStatus::NotWritable || $probe->status === WriteProbeStatus::NotOwned)) {
                $failed[] = $label;
            }
        }

        return new self($failed);
    }

    /** `ok`, or `failed` when a critical directory failed its boot probe. */
    public function status(): string
    {
        return $this->failedLabels === [] ? 'ok' : 'failed';
    }
}
