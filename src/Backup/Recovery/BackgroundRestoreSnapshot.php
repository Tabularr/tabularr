<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/**
 * What {@see BackgroundRestore} recorded about the restore that runs in the background, or that
 * ran and failed.
 */
final readonly class BackgroundRestoreSnapshot
{
    /**
     * @param string $backup          The file name of the backup being restored.
     * @param int    $bytes           The size of the backup file.
     * @param string $stagingPath     Where the copy of the backup is made, whose size tells how far the copy is.
     * @param string $error           Why the restore failed, or '' while it runs.
     * @param bool   $errorNamesFolders Whether the reason can name folders, which only a browser on this computer reads.
     */
    public function __construct(
        public BackgroundRestoreKind $kind,
        public string $backup,
        public RestoreStep $step,
        public int $startedAt,
        public int $bytes,
        public string $stagingPath,
        public string $error = '',
        public bool $errorNamesFolders = false,
    ) {}

    public function failed(): bool
    {
        return $this->error !== '';
    }

    /**
     * How far the copy of the backup is, from 0 to 100, or null when it cannot be told: for a
     * compressed backup, whose copy grows past the size of its file, and after the copy.
     */
    public function copiedPercent(): ?float
    {
        if ($this->step !== RestoreStep::Copy || $this->bytes <= 0 || str_ends_with(strtolower($this->backup), '.gz')) {
            return null;
        }
        clearstatcache(true, $this->stagingPath);
        $copied = @filesize($this->stagingPath);

        return $copied === false ? 0.0 : min(100.0, 100.0 * $copied / $this->bytes);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind'              => $this->kind->value,
            'backup'            => $this->backup,
            'step'              => $this->step->value,
            'startedAt'         => $this->startedAt,
            'bytes'             => $this->bytes,
            'stagingPath'       => $this->stagingPath,
            'error'             => $this->error,
            'errorNamesFolders' => $this->errorNamesFolders,
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $kind = BackgroundRestoreKind::tryFrom(is_string($data['kind'] ?? null) ? $data['kind'] : '');
        $step = RestoreStep::tryFrom(is_string($data['step'] ?? null) ? $data['step'] : '');
        if ($kind === null || $step === null || !is_string($data['backup'] ?? null)) {
            return null;
        }

        return new self(
            $kind,
            $data['backup'],
            $step,
            is_int($data['startedAt'] ?? null) ? $data['startedAt'] : 0,
            is_int($data['bytes'] ?? null) ? $data['bytes'] : 0,
            is_string($data['stagingPath'] ?? null) ? $data['stagingPath'] : '',
            is_string($data['error'] ?? null) ? $data['error'] : '',
            ($data['errorNamesFolders'] ?? false) === true,
        );
    }
}
