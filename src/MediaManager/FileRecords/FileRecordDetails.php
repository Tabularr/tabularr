<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Utils\Cast;

/**
 * What a media manager's record says of a file beside the episode, the movie, or the tracks it is for:
 * the quality with its revision, the languages, the release group, the edition, and the rest of what a
 * person or an import gave it.
 *
 * The quality and the languages are held as the media manager answers them, because the same objects go
 * back to it in a write.
 */
final readonly class FileRecordDetails
{
    /**
     * @param array<string, mixed> $quality `quality` and `revision`, or [] for a record without them.
     * @param list<array<string, mixed>> $languages `id` and `name` of each.
     */
    public function __construct(
        public array $quality = [],
        public array $languages = [],
        public string $releaseGroup = '',
        public string $edition = '',
        public int $indexerFlags = 0,
        public string $releaseType = '',
        public string $sceneName = '',
    ) {}

    /** @param array<array-key, mixed> $data A file as Sonarr, Radarr, or Lidarr answers it, or what {@see stored()} gave. */
    public static function from(array $data): self
    {
        $languages = [];
        foreach (is_array($data['languages'] ?? null) ? $data['languages'] : [] as $language) {
            if (is_array($language)) {
                $languages[] = Cast::toStringKeyedArray($language);
            }
        }

        return new self(
            is_array($data['quality'] ?? null) ? Cast::toStringKeyedArray($data['quality']) : [],
            $languages,
            Cast::toString($data['releaseGroup'] ?? ''),
            Cast::toString($data['edition'] ?? ''),
            Cast::toInt($data['indexerFlags'] ?? 0),
            Cast::toString($data['releaseType'] ?? ''),
            Cast::toString($data['sceneName'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function stored(): array
    {
        return [
            'quality'      => $this->quality,
            'languages'    => $this->languages,
            'releaseGroup' => $this->releaseGroup,
            'edition'      => $this->edition,
            'indexerFlags' => $this->indexerFlags,
            'releaseType'  => $this->releaseType,
            'sceneName'    => $this->sceneName,
        ];
    }

    /** @param array<string, mixed> $changed The properties that differ, by their names. */
    public function with(array $changed): self
    {
        return self::from($changed + $this->stored());
    }

    /** @return array<string, mixed> The quality itself, such as WEBDL-1080p, with its ID, source, and resolution. */
    public function qualityItself(): array
    {
        return Cast::toStringKeyedArray($this->quality['quality'] ?? null);
    }

    public function qualityId(): int
    {
        return Cast::toInt($this->qualityItself()['id'] ?? 0);
    }

    /** @return array<string, mixed> Which release of the same quality the file is, as a proper or a repack is the second one. */
    public function revision(): array
    {
        return Cast::toStringKeyedArray($this->quality['revision'] ?? null) + ['version' => 1, 'real' => 0, 'isRepack' => false];
    }

    /** Whether the revision says more than that this is the first release. */
    public function hasRevision(): bool
    {
        $revision = $this->revision();

        return Cast::toInt($revision['version']) > 1 || Cast::toInt($revision['real']) > 0 || Cast::toBool($revision['isRepack']);
    }

    /** @return list<int> */
    public function languageIds(): array
    {
        $ids = array_values(array_unique(array_map(static fn(array $language): int => Cast::toInt($language['id'] ?? 0), $this->languages)));
        sort($ids);

        return $ids;
    }

    public function isSameAs(self $other): bool
    {
        return $this->qualityId() === $other->qualityId()
            && $this->revisionParts() === $other->revisionParts()
            && $this->languageIds() === $other->languageIds()
            && $this->releaseGroup === $other->releaseGroup
            && $this->edition === $other->edition
            && $this->indexerFlags === $other->indexerFlags
            && $this->sceneName === $other->sceneName;
    }

    /** @return array{int, int, bool} */
    private function revisionParts(): array
    {
        $revision = $this->revision();

        return [Cast::toInt($revision['version']), Cast::toInt($revision['real']), Cast::toBool($revision['isRepack'])];
    }
}
