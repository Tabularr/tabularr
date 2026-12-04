<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/** One staged subtitle and the video whose folder will receive it. */
final readonly class UploadSubtitleEntry implements PlanEntryInterface
{
    public function __construct(
        public string $receivedId,
        public string $sessionKey,
        public string $sourceName,
        public int $sourceSize,
        public string $sourceSha256,
        public int $videoId,
        public string $videoPath,
        public string $targetName,
        public bool $convertToSrt,
        public string $onConflict,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return dirname($this->videoPath) . '/' . $this->targetName;
    }
}
