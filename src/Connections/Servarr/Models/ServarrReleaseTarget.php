<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerQualityChoice;
use App\MediaManager\Models\MediaManagerReleaseTarget;

/** A selected file verified against its current remote record. */
final readonly class ServarrReleaseTarget implements MediaManagerReleaseTarget
{
    /** @var array<string, MediaManagerQualityChoice> */
    private array $releaseChoices;

    /** @param array<string, ServarrQualityChoice> $choices the connection's qualities by key, which a write sends back */
    public function __construct(
        public int $mediaFileId,
        public ServarrContext $context,
        public ServarrApiFile $file,
        public array $choices,
    ) {
        $this->releaseChoices = array_map(static fn(ServarrQualityChoice $choice): MediaManagerQualityChoice => $choice->toChoice(), $choices);
    }

    public function type(): string
    {
        return $this->context->getType();
    }

    public function connectionName(): string
    {
        return $this->context->getConnectionName();
    }

    public function choices(): array
    {
        return $this->releaseChoices;
    }

    public function qualityKey(string $qualityName): string
    {
        return ServarrQualityChoice::keyForName($qualityName);
    }

    public function facts(): ReleaseFacts
    {
        $quality = $this->file->quality['quality'] ?? [];
        $quality = is_array($quality) ? $quality : [];
        /** @var array<string, mixed> $quality */
        $choice = new ServarrQualityChoice('', $quality);
        $patch = $choice->releasePatch();
        $revision = $this->file->quality['revision'] ?? [];
        $revision = is_array($revision) ? $revision : [];
        $version = Cast::toInt($revision['version'] ?? 1);
        $repack = Cast::toBool($revision['isRepack'] ?? false);
        return new ReleaseFacts(
            $patch['source'],
            $patch['resolution'],
            $patch['quality_name'],
            null,
            $this->file->releaseGroup === '' ? null : $this->file->releaseGroup,
            $this->file->edition === '' ? null : $this->file->edition,
            $version > 1 && !$repack,
            $repack,
            $version > 1 ? 'v' . $version : null,
            revisionReal: Cast::toInt($revision['real'] ?? 0),
        );
    }

    /** @return list<string> */
    public function fields(): array
    {
        return ['quality_name', 'source', 'resolution', 'proper', 'repack', 'version', 'revision_real', 'release_group', ...($this->context->isRadarr() ? ['edition'] : [])];
    }
}
