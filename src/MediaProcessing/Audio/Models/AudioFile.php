<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Models;

use App\Core\Files\FileExtension;

class AudioFile
{
    private bool $modified = false;

    public function __construct(
        private string $realPath,
    ) {}

    public function getRealPath(): string
    {
        return $this->realPath;
    }

    public function getBaseName(): string
    {
        return basename($this->realPath);
    }

    public function updateFilePath(string $newPath): void
    {
        $this->realPath = $newPath;
    }

    public function isModified(): bool
    {
        return $this->modified;
    }

    public function setModified(bool $modified): void
    {
        $this->modified = $modified;
    }

    public function getExtension(): string
    {
        return FileExtension::of($this->realPath);
    }
}
