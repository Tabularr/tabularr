<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What one run of {@see DirectoryWriteProbe} found out about one directory.
 *
 * {@see self::$detail} is the operating system's own reason, such as "Permission denied" or
 * "Read-only file system", taken from the failing call rather than composed here. It is what
 * makes a health row actionable, because "not writable" is the same sentence for a wrong uid,
 * a read-only mount and an SELinux label, and the three fixes are not.
 *
 * {@see self::$durationMs} is recorded for every status, including the failures, because how
 * long a refusal took is what tells a share that answered from a mount that made the caller
 * wait for it.
 *
 * {@see self::takesNewFiles()} says whether the folder let the probe create its file, which is
 * true for a folder that then failed a later step too. The tool path check asks it, because a
 * folder this account can add a file to is one it can change.
 */
final readonly class WriteProbeResult
{
    private function __construct(
        public WriteProbeStatus $status,
        public string           $detail,
        public int              $durationMs,
        private bool            $tookFile = false,
    ) {}

    public static function writable(int $durationMs): self
    {
        return new self(WriteProbeStatus::Writable, '', $durationMs, tookFile: true);
    }

    /** @param bool $tookFile Whether the folder let the probe create its file before the step that failed. */
    public static function notWritable(string $detail, int $durationMs, bool $tookFile = false): self
    {
        return new self(WriteProbeStatus::NotWritable, $detail, $durationMs, $tookFile);
    }

    public static function missing(string $detail, int $durationMs): self
    {
        return new self(WriteProbeStatus::Missing, $detail, $durationMs);
    }

    public static function notOwned(string $detail, int $durationMs): self
    {
        return new self(WriteProbeStatus::NotOwned, $detail, $durationMs, tookFile: true);
    }

    /** A probe the caller decided not to run, carrying the reason it was skipped. */
    public static function unknown(string $detail): self
    {
        return new self(WriteProbeStatus::Unknown, $detail, 0);
    }

    public function isWritable(): bool
    {
        return $this->status === WriteProbeStatus::Writable;
    }

    /** Whether the folder took the probe's file and refused its delete. */
    public function refusesDelete(): bool
    {
        return $this->status === WriteProbeStatus::NotWritable && $this->detail === DirectoryWriteProbe::UNDELETABLE_DETAIL;
    }

    /** Whether the folder let the probe create a file, whatever happened to the file after. */
    public function takesNewFiles(): bool
    {
        return $this->tookFile;
    }
}
