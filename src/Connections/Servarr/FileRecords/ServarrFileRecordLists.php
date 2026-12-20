<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * The qualities and languages one Sonarr or Radarr has, read only when a file needs one that its record does
 * not hold, and once for all the files of a title.
 */
class ServarrFileRecordLists
{
    /** @var array<string, list<array<string, mixed>>> By the connection's key. */
    private array $qualityLists = [];

    /** @var array<string, array<int, string>> By the connection's key. */
    private array $languageLists = [];

    public function __construct(
        private readonly ServarrQualityDefinitionClient $qualities,
        private readonly ServarrLanguageClient $languages,
        private readonly ServarrLanguageMapper $mapper,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Forgets what was read, at the start of each title, because the media manager can be another version by then. */
    public function forget(): void
    {
        $this->qualityLists = [];
        $this->languageLists = [];
    }

    /** @return array<string, mixed>|null The quality of the source and the resolution, such as WEBDL-1080p. */
    public function qualityOf(ServarrContext $context, string $source, int $resolution): ?array
    {
        return array_find($this->qualitiesOf($context), static fn(array $quality): bool => Cast::toString($quality['source'] ?? '') === $source
            && Cast::toInt($quality['resolution'] ?? 0) === $resolution && in_array($quality['modifier'] ?? 'none', ['none', ''], true));
    }

    /** @return array<string, mixed>|null */
    public function qualityNamed(ServarrContext $context, string $name): ?array
    {
        return $name === '' ? null : array_find($this->qualitiesOf($context), static fn(array $quality): bool => strcasecmp(Cast::toString($quality['name'] ?? ''), $name) === 0);
    }

    /**
     * @param list<string> $names
     * @return list<array{id: int, name: string}>
     */
    public function languagesNamed(ServarrContext $context, array $names): array
    {
        $found = $names === [] ? [] : array_filter($this->languagesOf($context), static fn(string $name): bool => in_array($name, $names, true));

        return array_map(static fn(int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($found), array_values($found));
    }

    /**
     * The languages of the audio tracks, which the record lists as "eng/jpn".
     *
     * @return list<array{id: int, name: string}>
     */
    public function languagesSpoken(ServarrContext $context, string $audio): array
    {
        $codes = array_values(array_filter(array_map(trim(...), explode('/', $audio)), static fn(string $code): bool => $code !== ''));

        return $codes === [] ? [] : $this->mapper->buildEditorLanguagesPayload($this->languagesOf($context), $codes, []);
    }

    /** @return list<array<string, mixed>> */
    private function qualitiesOf(ServarrContext $context): array
    {
        $key = $context->getConnectionKey();
        if (!isset($this->qualityLists[$key])) {
            $read = $this->qualities->choices($context)->log($this->resultHandler, __METHOD__);
            $this->qualityLists[$key] = $read->isSuccess() ? array_values(array_map(static fn(ServarrQualityChoice $choice): array => $choice->quality, $read->getValue())) : [];
        }

        return $this->qualityLists[$key];
    }

    /** @return array<int, string> */
    private function languagesOf(ServarrContext $context): array
    {
        $key = $context->getConnectionKey();
        if (!isset($this->languageLists[$key])) {
            $read = $this->languages->listLanguageNames($context)->log($this->resultHandler, __METHOD__);
            $this->languageLists[$key] = $read->isSuccess() ? $read->getValue() : [];
        }

        return $this->languageLists[$key];
    }
}
