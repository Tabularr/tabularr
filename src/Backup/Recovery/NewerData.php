<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

/**
 * Which of the two files a newer version of Tabularr wrote in a shape this version does not read,
 * with the schema each one is at. A schema of 0 says that file is one this version reads.
 */
final readonly class NewerData
{
    public function __construct(
        /** The schema of `tabularr.db` when it is newer than this version reads, else 0. */
        public int $databaseSchema,
        /** The schema of `config.json` when it is newer than this version reads, else 0. */
        public int $configSchema,
    ) {}

    /** Whether either file is newer than this version reads. */
    public function any(): bool
    {
        return $this->databaseSchema > 0 || $this->configSchema > 0;
    }
}
