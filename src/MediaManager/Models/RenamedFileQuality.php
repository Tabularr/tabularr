<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * The quality a renamed file is to be given in the Sonarr or Radarr that holds it, as
 * {@see \App\MediaManager\RenamedFileQualities::plan()} found it: settable, with the verified
 * selection to set it through, or refused, with the reason.
 */
final readonly class RenamedFileQuality
{
    /**
     * @param string $service the media manager's name, such as Sonarr
     * @param string $from the quality the media manager holds for the file now
     * @param string $to the quality the file's new name carries
     * @param string|null $refusal why the quality is not set, or null when it can be
     * @param string $connection the name the person gave the connection that holds the file, or ''
     *     when it is not known
     * @param string $nameKept for a quality the name keeps, the sentences for a file that keeps its
     *     whole name because of it, which say only what holds while the media manager does not read
     *     the file again, or '' to say `$refusal` there too
     */
    public function __construct(
        public int $mediaFileId,
        public string $service,
        public string $from,
        public string $to,
        public ?string $refusal,
        public ?MediaManagerReleaseSelection $selection,
        public string $connection = '',
        public string $nameKept = '',
    ) {}

    public function settable(): bool
    {
        return $this->refusal === null && $this->selection !== null;
    }
}
