<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What stands at an NFO file's path. */
final readonly class NfoFound
{
    /**
     * @param string|null $bytes The file's bytes, or null without a file.
     * @param bool $notAFile Whether a link, a folder, or a file too large to be an NFO file is there.
     * @param string $installation The installation that reads it, see {@see \App\Config\InstallationId}.
     * @param string $place Its home, see {@see \App\Config\InstallationId::place()}.
     */
    public function __construct(public ?string $bytes = null, public bool $notAFile = false, public string $installation = '', public string $place = '') {}

    /** The binary hash of the bytes, as the reader computes it, or null without a file. */
    public function hash(): ?string
    {
        return $this->bytes === null ? null : hash('xxh128', $this->bytes, true);
    }

    /** Whether the file is one this installation, or an earlier one of its home, wrote that nobody changed since. */
    public function byTabularr(): bool
    {
        return $this->bytes !== null && NfoMark::holds($this->bytes, $this->installation, $this->place);
    }

    /** Whether another Tabularr installation wrote the file and nobody changed it since. */
    public function byAnotherInstallation(): bool
    {
        return $this->bytes !== null && NfoMark::writer($this->bytes) !== null && !$this->byTabularr();
    }
}
