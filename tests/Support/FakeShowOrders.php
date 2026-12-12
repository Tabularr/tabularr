<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use Override;

/** A media server whose one show has orders, in memory. */
final class FakeShowOrders implements MediaServerShowOrders
{
    /** @var array<array-key, string> library id by remote id of the show */
    public array $items = ['900' => '1'];

    /** The remote id of a second show, which has the library's order until one is set. */
    public const string SECOND = '950';

    /** The order the show follows, '' for the library's. */
    public string $order = '';

    /** @var list<ShowOrder> */
    public array $offered;

    /** @var array<array-key, string> the order of each library */
    public array $libraryOrders = ['1' => 'tmdbAiring', '2' => 'tmdbAiring'];

    /** @var array<string, array<string, string>> GUID by number, by order */
    public array $lists = [];

    /** @var array<array-key, list<ServerEpisode>> by remote id of the show */
    public array $shown = [];

    /**
     * The title of each episode the listings name, by its guid, 'Title of' the guid where none is set.
     *
     * @var array<string, string>
     */
    public array $titles = [];

    /**
     * The date and the provider ids of each episode the listings name, by its guid, which the listing
     * gives and a file takes once the order is set, as Plex gives them. An episode with none set has none.
     *
     * @var array<string, array{date: string, ids: array<string, list<string>>}>
     */
    public array $listed = [];

    /** @var list<string> what was asked, as "set 900 tvdbDvd" and "refresh 901" */
    public array $asked = [];

    public bool $refuses = false;

    /** Whether a refused order is set all the same, as a request that timed out may be. */
    public bool $setsAnyway = false;

    public string $guid = 'plex://show/5d9c0874705e7a001e6ddd35';

    /** @var array<string, string> the IDs of TMDB and TheTVDB the server holds for the show, by scheme */
    public array $ids = [];

    /** @var null|\Closure(): void called after an order is set */
    public ?\Closure $onSet = null;

    /** Whether the server numbers each episode by its file, as Jellyfin and Emby do. */
    public bool $numbersByFile = false;

    /** Whether the server answers nothing. */
    public bool $away = false;

    /** The kind of failure a server that answers nothing carries, as the real clients' failures do, or null for none. */
    public ?ConnectionFailure $awayAs = null;

    /** Whether a read of a show's episodes gets no answer, as when Plex goes away right after it took an order. */
    public bool $episodesAway = false;

    /** Whether the server takes an order but shows the episodes as before until {@see catchUp()}. */
    public bool $lags = false;

    /** Whether each read of a show's episodes answers another GUID, as a server that never settles would. */
    public bool $restless = false;

    private int $restlessReads = 0;

    /** The server's own id, which another server at the address does not share. */
    public string $id = 'server-a';

    /** When the server last fetched the show's metadata, which a refresh moves and the fingerprint holds. */
    public int $refreshedAt = 1_700_000_000;

    /** What the server answers cheaply for an item: its id, when it was refreshed, its order, and its orders. */
    public function fingerprintOf(string $remoteId): string
    {
        return implode('|', [$remoteId, $this->refreshedAt, $this->order, implode(',', array_map(static fn(ShowOrder $order): string => $order->id, $this->offered))]);
    }

    public function __construct()
    {
        $this->offered = [new ShowOrder('tmdbAiring', 'The Movie Database (Aired)'), new ShowOrder('tvdbAiring', 'TheTVDB (Aired)'), new ShowOrder('tvdbDvd', 'TheTVDB (DVD)')];
    }

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return $this->numbersByFile;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return $this->away ? $this->gone() : Result::successWithString($this->id);
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds, bool $counted = true): Result
    {
        if ($this->away) {
            return $this->gone();
        }
        if ($counted) {
            $this->reads[] = 'shows';
        }
        if (in_array(self::SECOND, $remoteIds, true)) {
            return Result::successWithArray([new ServerShow(self::SECOND, 'plex://show/ffff', 'Zebra', 2020, '1', 'Library 1', '', $this->offered, 'tmdbAiring', null, 1, $this->fingerprintOf(self::SECOND))]);
        }
        $shows = [];
        foreach ($this->items as $remoteId => $library) {
            $shows[] = new ServerShow((string) $remoteId, $this->guid, 'Some Show', 2019, $library, 'Library ' . $library, $this->order, $this->offered, $this->libraryOrders[$library], $this->refreshedAt, 4, $this->fingerprintOf((string) $remoteId), numbersByFile: $this->numbersByFile, ids: $this->ids);
        }

        return Result::successWithArray($shows);
    }

    /** @var list<string> what was read, as "shows", "fingerprints 900", "episodes 900", and "inOrder 900 tvdbDvd" */
    public array $reads = [];

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        if ($this->away) {
            return $this->gone();
        }
        $this->reads[] = 'fingerprints ' . implode(',', $remoteIds);
        $shows = $this->shows($connection, $baseUrl, $remoteIds, false);
        $found = [];
        foreach ($shows->isSuccess() ? $shows->getValue() : [] as $show) {
            if (in_array($show->remoteId, $remoteIds, true)) {
                $found[$show->remoteId] = $show->fingerprint;
            }
        }

        return Result::successWithArray($found);
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $this->reads[] = 'episodes ' . $show->remoteId;

        if ($this->episodesAway) {
            return Result::dependencyFailure('Plex did not answer.');
        }
        $shown = $this->shown[$show->remoteId] ?? [];
        if ($this->restless) {
            $read = ++$this->restlessReads;
            $shown = array_map(static fn(ServerEpisode $episode): ServerEpisode => new ServerEpisode($episode->remoteId, $episode->season, $episode->number, $episode->guid . '/' . $read, $episode->title, $episode->date, $episode->ids, $episode->paths), $shown);
        }

        return Result::successWithArray($shown);
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $this->reads[] = 'inOrder ' . $show->remoteId . ' ' . $orderId;
        $episodes = [];
        foreach ($this->lists[$orderId] ?? [] as $code => $guid) {
            [$season, $number] = sscanf($code, 'S%dE%d') ?? [0, 0];
            $episodes[] = new ServerEpisode('', (int) $season, (int) $number, $guid, $this->titles[$guid] ?? 'Title of ' . $guid, $this->listed[$guid]['date'] ?? null, $this->listed[$guid]['ids'] ?? []);
        }

        return $episodes === [] ? Result::dependencyFailure('Plex\'s metadata service lists no episodes of this series in the order.') : Result::successWithArray($episodes);
    }

    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $this->asked[] = trim('set ' . $show->remoteId . ' ' . $orderId);
        if (!$this->refuses || $this->setsAnyway) {
            $this->order = $orderId;
            if (!$this->lags) {
                $this->follow((string) $show->remoteId);
            }
        }
        if ($this->onSet !== null) {
            ($this->onSet)();
        }

        return $this->refuses ? Result::dependencyFailure('Plex did not answer.') : Result::success();
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $this->asked[] = 'refresh ' . $show->remoteId;
        $this->follow($show->remoteId);

        return Result::success();
    }

    /** Shows a lagging server's episodes in the order it took, as it does in its own time. */
    public function catchUp(string $remoteId = '900'): void
    {
        $this->follow($remoteId);
    }

    /** Shows the episodes of one library in the order the show follows. */
    private function follow(string $remoteId): void
    {
        $list = $this->lists[$this->order !== '' ? $this->order : $this->libraryOrders[$this->items[$remoteId] ?? '1']] ?? [];
        $listed = $this->listed;
        // An episode whose date and ids are set takes its title from the listing too, as Plex shows it.
        $titles = array_intersect_key($this->titles, $listed);
        $this->shown[$remoteId] = array_map(static fn(ServerEpisode $episode): ServerEpisode => new ServerEpisode(
            $episode->remoteId,
            $episode->season,
            $episode->number,
            $list[$episode->code()] ?? 'local://' . $episode->remoteId,
            isset($list[$episode->code()]) ? $titles[$list[$episode->code()]] ?? 'Title of ' . $list[$episode->code()] : 'Episode ' . $episode->number,
            $listed[$list[$episode->code()] ?? '']['date'] ?? $episode->date,
            $listed[$list[$episode->code()] ?? '']['ids'] ?? $episode->ids,
            $episode->paths,
        ), $this->shown[$remoteId] ?? []);
    }

    /** @return Result<never> what a server that answers nothing gives, with the kind of failure when one is set */
    private function gone(): Result
    {
        return $this->awayAs === null
            ? Result::dependencyFailure('Plex did not answer.')
            : Result::dependencyFailure('Plex did not answer.')->withFailureReason($this->awayAs);
    }
}
