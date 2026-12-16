<?php

declare(strict_types=1);

namespace App\Connections\Plex\Notify;

use App\Config\Model\PathMapper;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\NfoReads\MediaServerNfoReader;
use App\MediaServer\NfoReads\NfoReadAnswer;
use App\MediaServer\NfoReads\NfoReadTitle;
use App\MediaServer\Notify\MediaServerSender;
use Override;

/**
 * Has Plex read the NFO files of a title, in each library that holds it and reads NFO files: one whose
 * agent is Plex NFO Movie or Plex NFO Series, or a custom agent holding one of them.
 *
 * A refresh of the movie or the show reads its files, the show's with its episodes', where a scan does
 * not (Plex 1.43.3, 2026-11-23). Where Plex holds no item of the title in such a library, a forced scan of
 * the folder adds it and reads its files. A folder the title shares is scanned without force, because a
 * forced scan refreshes every item in it, and one at or above a library's own folder is not scanned, as
 * {@see PlexFolderRefresh} keeps every such request out.
 */
final class PlexNfoReader implements MediaServerNfoReader
{
    /** What the identifier of an agent or a provider that reads NFO files holds. */
    private const string NFO_AGENT = '.nfo.';

    /** How long the libraries that read NFO files are kept, in seconds. */
    private const int KEEP_SECONDS = 300;

    /** @var array<string, array{at: float, keys: list<string>}> by connection */
    private array $nfoLibraries = [];

    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly PlexSectionIndex $sectionIndex,
        private readonly PlexFolderRefresh $folderRefresh,
        private readonly PlexMetadataAgentClient $agents,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function read(Connection $connection, string $baseUrl, NfoReadTitle $title): Result
    {
        $folders = (new PathMapper($connection->pathMappings))->toRemoteCandidates($title->folder);
        $sections = $this->sectionIndex->sections($connection, $baseUrl, $folders);
        if ($sections === null) {
            return Result::dependencyFailure(LogText::name($connection->name) . ' did not list its libraries.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $reading = $this->nfoLibraries($connection, $baseUrl);
        if ($reading->isFailure()) {
            return $reading;
        }
        /** @var array<string, string> $holding the folder as each library that reads NFO files names it, by library */
        $holding = [];
        foreach ($folders as $folder) {
            foreach (array_intersect(PlexSectionIndex::matchingSectionKeys($folder, $sections), $reading->getValue()) as $key) {
                $holding[$key] ??= $folder;
            }
        }
        if ($holding === []) {
            return Result::successWithObject(NfoReadAnswer::NotRead, '', LogLevel::Debug);
        }
        foreach ($title->items as $item) {
            if (!isset($holding[$item['library']])) {
                continue;
            }
            $asked = $this->plex->refreshItem($baseUrl, $connection->apiKey, $item['id'])->log($this->resultHandler, __METHOD__);
            if ($asked->isFailure()) {
                return $asked;
            }
            if ($asked->getValue()) {
                unset($holding[$item['library']]);
            }
        }
        // A forced scan refreshes every item of the folder, so it is kept to a folder of the title's alone.
        $forced = [];
        foreach ($title->ownFolder ? $holding : [] as $key => $folder) {
            $forced[$key] = in_array((string) $key, PlexSectionIndex::sectionKeysAbove($folder, $sections), true);
        }
        foreach ($holding as $key => $folder) {
            $scanned = $this->folderRefresh->refresh($connection, $baseUrl, (string) $key, $folder, $forced[$key] ?? false, MediaServerSender::NfoRead)->log($this->resultHandler, __METHOD__);
            if ($scanned->isFailure()) {
                return $scanned;
            }
        }

        return Result::successWithObject(NfoReadAnswer::Asked, '', LogLevel::Debug);
    }

    /**
     * The keys of the libraries that read NFO files.
     *
     * @return Result<list<string>>
     */
    private function nfoLibraries(Connection $connection, string $baseUrl): Result
    {
        $kept = $this->nfoLibraries[$connection->id] ?? null;
        if ($kept !== null && $this->clock->now() - $kept['at'] < self::KEEP_SECONDS) {
            return Result::successWithArray($kept['keys'], '', LogLevel::Debug);
        }
        $libraries = $this->agents->libraries($baseUrl, $connection->apiKey);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $groups = null;
        $keys = [];
        foreach ($libraries->getValue() as $library) {
            if (str_contains($library['agent'], self::NFO_AGENT)) {
                $keys[] = $library['key'];
                continue;
            }
            if ($library['agent_id'] <= 0) {
                continue;
            }
            $groups ??= $this->nfoGroups($connection, $baseUrl);
            if ($groups->isFailure()) {
                return $groups;
            }
            if (in_array($library['agent_id'], $groups->getValue(), true)) {
                $keys[] = $library['key'];
            }
        }
        $this->nfoLibraries[$connection->id] = ['at' => $this->clock->now(), 'keys' => $keys];

        return Result::successWithArray($keys, '', LogLevel::Debug);
    }

    /**
     * The agents that hold an NFO provider.
     *
     * @return Result<list<int>>
     */
    private function nfoGroups(Connection $connection, string $baseUrl): Result
    {
        $providers = $this->agents->providers($baseUrl, $connection->apiKey);
        $agents = $providers->isFailure() ? $providers : $this->agents->agents($baseUrl, $connection->apiKey);
        if ($agents->isFailure()) {
            return $agents;
        }
        $nfo = [];
        foreach ($providers->getValue() as $provider) {
            if (str_contains($provider['identifier'], self::NFO_AGENT)) {
                $nfo[] = $provider['id'];
            }
        }
        $groups = [];
        foreach ($agents->getValue() as $agent) {
            if (str_contains($agent->primaryIdentifier, self::NFO_AGENT) || array_any($agent->items, static fn(array $item): bool => in_array($item['provider'], $nfo, true))) {
                $groups[] = $agent->id;
            }
        }

        return Result::successWithArray($groups, '', LogLevel::Debug);
    }
}
