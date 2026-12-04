<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What one {@see FileTransfer} operation actually did.
 *
 * It is the value inside a successful transfer `Result`, and it is the only place the slow
 * path announces itself. A `method` of `StreamCopy` on an install means the install writes
 * every byte twice, which is a property of how the machine is laid out rather than of the
 * task that happened to run.
 */
final readonly class TransferReport
{
    /**
     * @param TransferMethod       $method       Rename or streamed copy.
     * @param int                  $bytes        Bytes the engine moved. Zero for a rename.
     * @param int                  $attempts     1 when the first attempt worked.
     * @param TransferVerification $verification What was checked afterwards.
     * @param int                  $durationMs   Wall clock for the whole operation, retries included.
     * @param bool|null            $sameDevice   Null when the device could not be determined.
     * @param string               $label        The caller's label, echoed back for the log line.
     * @param string               $permissions  What {@see InheritedPermissions} could not set on the
     *                                           destination, or '' when everything took.
     */
    public function __construct(
        public TransferMethod $method,
        public int $bytes,
        public int $attempts,
        public TransferVerification $verification,
        public int $durationMs,
        public ?bool $sameDevice,
        public string $label,
        public string $permissions = '',
    ) {}

    /**
     * One line for the log: what happened, to how much, how hard, and how it was verified,
     * followed by any permission that could not be set.
     */
    public function describe(string $source, string $destination): string
    {
        return sprintf(
            '%s: %s %s to %s (%d bytes, attempt %d, verified %s, %d ms, same device: %s).%s',
            $this->label,
            $this->method->value,
            $source,
            $destination,
            $this->bytes,
            $this->attempts,
            $this->verification->value,
            $this->durationMs,
            $this->sameDevice === null ? 'undetermined' : ($this->sameDevice ? 'yes' : 'no'),
            $this->permissions === '' ? '' : ' ' . $this->permissions,
        );
    }
}
