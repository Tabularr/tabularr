<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The per-call knobs for one {@see FileTransfer} operation.
 *
 * Everything a caller has to decide lives here, so the engine's signatures never grow
 * a boolean tail. The defaults are the conservative ones: do not overwrite, do not
 * carry the mtime across, report nothing, and verify with the sampled windows rather
 * than a second full read of the destination.
 */
final readonly class TransferOptions
{
    /**
     * The label {@see FileTransfer::installNewVersion()} gives its output hop.
     *
     * The install hop's source is the processed output rather than the file the user has,
     * so the engine's failure sentence says nothing about the original here. Only
     * `installNewVersion()` knows where the original went.
     */
    public const string INSTALL_LABEL = 'install';

    /**
     * @param bool                                        $overwrite      Replace an existing destination.
     *                                                                    False makes an existing destination a failure.
     * @param bool                                        $preserveMtime  Stamp the source's mtime onto the destination
     *                                                                    after a stream copy (a rename keeps it for free).
     * @param (callable(int $bytesDone, int $bytesTotal): void)|null $progress
     *                                                                    Called from the copy loop, throttled by the
     *                                                                    engine (see {@see FileTransfer}).
     * @param bool|null                                   $verifyFullHash An explicit override of
     *                                                                    `transfer.verify_full_hash`. Null, the normal
     *                                                                    case, takes whatever the user set.
     * @param string                                      $label          What the log calls this transfer:
     *                                                                    `install`, `trash`, `move-task`, …
     * @param PermissionState|null                        $replacing      The file this one replaces when it is
     *                                                                    not at the destination any more, such
     *                                                                    as an original already in the trash.
     *                                                                    The destination takes its permissions.
     */
    public function __construct(
        public bool $overwrite = false,
        public bool $preserveMtime = false,
        public mixed $progress = null,
        public ?bool $verifyFullHash = null,
        public string $label = 'transfer',
        public ?PermissionState $replacing = null,
    ) {}

    /** True when this transfer's source is a processed output rather than the user's file. */
    public function isInstallHop(): bool
    {
        return $this->label === self::INSTALL_LABEL;
    }

    /** A named transfer with every other knob at its default. */
    public static function labeled(string $label): self
    {
        return new self(label: $label);
    }

    /** The same options with `$overwrite` forced on, for an install swap's replace-in-place hop. */
    public function overwriting(): self
    {
        return new self(
            overwrite: true,
            preserveMtime: $this->preserveMtime,
            progress: $this->progress,
            verifyFullHash: $this->verifyFullHash,
            label: $this->label,
            replacing: $this->replacing,
        );
    }

    /** The same options with `$preserveMtime` forced on, for a hop that relocates the file. */
    public function preservingMtime(): self
    {
        return new self(
            overwrite: $this->overwrite,
            preserveMtime: true,
            progress: $this->progress,
            verifyFullHash: $this->verifyFullHash,
            label: $this->label,
            replacing: $this->replacing,
        );
    }

    /** @return (callable(int, int): void)|null */
    public function progressCallback(): ?callable
    {
        return is_callable($this->progress) ? $this->progress : null;
    }
}
