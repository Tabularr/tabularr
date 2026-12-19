<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\WatchHistory;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchLibrary;
use App\MediaServer\WatchHistory\WatchState;
use Override;

/**
 * What every user of a Jellyfin or Emby server has watched, through the connection's API key.
 *
 * Both keep a state per user and take all of it in one request, the time of the last play included.
 */
final class JellyfinFamilyWatchHistory implements MediaServerWatchHistory
{
    /** Both servers count a position in ticks of 100 ns. */
    private const int TICKS_PER_MS = 10_000;

    /** What lists the items a user has played, stopped in, or rated. */
    private const array MARKED = ['IsPlayed', 'IsResumable', 'Likes', 'Dislikes'];

    /** Emby keeps no rating and ignores the two filters of it, which would list everything. */
    private const array MARKED_IN_EMBY = ['IsPlayed', 'IsResumable'];

    /** The Jellyfin that keeps a state of its own for each item. */
    private const string OWN_STATE_SINCE = '10.11';

    /** The kinds of library that hold no movie and no episode. */
    private const array OTHER_LIBRARIES = ['music', 'musicvideos', 'books', 'audiobooks', 'photos', 'boxsets', 'playlists', 'livetv'];

    public function __construct(private readonly JellyfinFamilyApiClient $client) {}

    #[Override]
    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    #[Override]
    public function keepsDates(): bool
    {
        return true;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $id = $this->client->getServerId($baseUrl, $connection->apiKey);

        return $id->isFailure() ? self::translate($connection, $id) : $id;
    }

    #[Override]
    public function serverTime(Connection $connection, string $baseUrl): Result
    {
        $time = $this->client->getServerTime($baseUrl, $connection->apiKey);

        return $time->isFailure() ? self::translate($connection, $time) : $time;
    }

    #[Override]
    public function accounts(Connection $connection, string $baseUrl): Result
    {
        $users = $this->client->getUsers($baseUrl, $connection->apiKey);
        if ($users->isFailure()) {
            return self::translate($connection, $users);
        }
        $accounts = [];
        $unread = [];
        foreach ($users->getValue() as $user) {
            if ($user['disabled']) {
                $unread[] = new UnreadWatchAccount($user['name'], 'The account is disabled on the server.');
                continue;
            }
            $accounts[] = new WatchAccount($user['id'], $user['name'], WatchAccountKind::User, $connection->apiKey);
        }

        return Result::successWithObject(new WatchAccounts($accounts, $unread), '', LogLevel::Debug);
    }

    #[Override]
    public function libraries(Connection $connection, string $baseUrl, WatchAccount $account): Result
    {
        $views = $this->client->getUserViews($baseUrl, $account->access(), $connection->type === 'emby', $account->id);
        if ($views->isFailure()) {
            return self::translate($connection, $views);
        }

        return Result::successWithArray(array_map(
            static fn(array $view): WatchLibrary => new WatchLibrary($view['id'], $view['name']),
            array_values(array_filter($views->getValue(), static fn(array $view): bool => !in_array(strtolower($view['kind']), self::OTHER_LIBRARIES, true))),
        ), '', LogLevel::Debug);
    }

    /**
     * An item that was started and left at once has a count and nothing else, which no filter
     * lists. The walk by date reaches it, and ends where a page has no date left.
     */
    #[Override]
    public function readMarked(Connection $connection, string $baseUrl, WatchAccount $account, WatchLibrary $library, callable $each): Result
    {
        $seen = [];
        $take = static function (WatchItem $item) use (&$seen, $each): bool {
            if (!isset($seen[$item->remoteId]) && !$item->state->isEmpty()) {
                $seen[$item->remoteId] = true;
                $each($item);
            }

            return $item->state->lastPlayedAt !== null;
        };
        $within = ['ParentId' => $library->id, 'IncludeItemTypes' => 'Movie,Episode'];
        foreach ($connection->type === 'emby' ? self::MARKED_IN_EMBY : self::MARKED as $filter) {
            $read = $this->pages($connection, $baseUrl, $account, $within + ['Filters' => $filter], static function (WatchItem $item) use ($take): void {
                $take($item);
            }, $library->id);
            if ($read->isFailure()) {
                return $read;
            }
        }

        $dated = false;

        return $this->pages($connection, $baseUrl, $account, $within + ['SortBy' => 'DatePlayed', 'SortOrder' => 'Descending'], static function (WatchItem $item) use ($take, &$dated): void {
            $dated = $take($item) || $dated;
        }, $library->id, static function () use (&$dated): bool {
            [$more, $dated] = [$dated, false];

            return $more;
        });
    }

    #[Override]
    public function holdsSeries(Connection $connection, string $baseUrl, WatchAccount $account, string $seriesId): Result
    {
        $library = $this->client->getLibraryIdOf($baseUrl, $account->access(), $account->id, $seriesId);
        if ($library->isFailure() && !$this->isHidden($connection, $baseUrl, $account, $seriesId, $library)) {
            return self::translate($connection, $library);
        }

        return Result::successWithBool($library->isSuccess(), '', LogLevel::Debug);
    }

    /**
     * Read from the list of every series the account sees, because Jellyfin 10.11.11 answers every
     * series for a query by path, while the list took one request of 0.03 seconds for 163 series on
     * Jellyfin and 0.01 seconds for 165 on Emby 4.9.5. Folders compare without a trailing slash.
     */
    #[Override]
    public function seriesAt(Connection $connection, string $baseUrl, WatchAccount $account, array $folders): Result
    {
        $wanted = array_flip(array_map(static fn(string $folder): string => rtrim($folder, '/\\'), $folders));
        $found = [];
        $start = 0;
        do {
            $read = $this->client->getUserItems($baseUrl, $account->access(), $account->id, ['IncludeItemTypes' => 'Series'], $start, SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE);
            if ($read->isFailure()) {
                return self::translate($connection, $read);
            }
            $answer = $read->getValue();
            foreach ($answer['items'] as $raw) {
                $id = Cast::toString($raw['Id'] ?? '');
                if ($id !== '' && isset($wanted[rtrim(Cast::toString($raw['Path'] ?? ''), '/\\')])) {
                    $found[] = $id;
                }
            }
            $start += count($answer['items']);
        } while ($answer['items'] !== [] && $start < $answer['total']);

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /** A series the account cannot see, or that is gone, has nothing to read. */
    #[Override]
    public function readSeries(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result
    {
        $items = [];
        foreach ($seriesIds as $seriesId) {
            $library = $this->client->getLibraryIdOf($baseUrl, $account->access(), $account->id, $seriesId);
            if ($library->isFailure() && $this->isHidden($connection, $baseUrl, $account, $seriesId, $library)) {
                continue;
            }
            if ($library->isFailure()) {
                return self::translate($connection, $library);
            }
            $read = $this->pages($connection, $baseUrl, $account, ['ParentId' => $seriesId, 'IncludeItemTypes' => 'Episode'], static function (WatchItem $item) use (&$items): void {
                $items[] = $item;
            }, $library->getValue());
            if ($read->isFailure()) {
                return $read;
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /** Jellyfin and Emby are asked one account after another, as {@see readSeries()} asks them. */
    #[Override]
    public function readSeriesOfEach(Connection $connection, string $baseUrl, array $accounts, array $seriesIds): array
    {
        return array_map(function (WatchAccount $account) use ($connection, $baseUrl, $seriesIds): Result {
            $bySeries = [];
            foreach ($seriesIds as $seriesId) {
                $read = $this->readSeries($connection, $baseUrl, $account, [$seriesId]);
                if ($read->isFailure()) {
                    return $read;
                }
                $bySeries[$seriesId] = $read->getValue();
            }

            return Result::successWithArray($bySeries, '', LogLevel::Debug);
        }, $accounts);
    }

    /**
     * Whether the server has no such item for the account. Emby's failure says nothing of it, so
     * the account's own listing is asked for the item.
     *
     * @param Result<string> $failure What asking for the item's library answered.
     */
    private function isHidden(Connection $connection, string $baseUrl, WatchAccount $account, string $itemId, Result $failure): bool
    {
        if ($connection->type !== 'emby') {
            return $failure->isFileNotFoundFailure();
        }
        $listed = $this->client->getUserItems($baseUrl, $account->access(), $account->id, ['Ids' => $itemId], 0, 1);

        return $listed->isSuccess() && $listed->getValue()['total'] === 0;
    }

    #[Override]
    public function readItems(Connection $connection, string $baseUrl, WatchAccount $account, array $remoteIds): Result
    {
        $items = [];
        foreach (array_chunk($remoteIds, SettingsRegistry::JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE) as $chunk) {
            $read = $this->pages($connection, $baseUrl, $account, ['Ids' => implode(',', $chunk), 'IncludeItemTypes' => 'Movie,Episode'], static function (WatchItem $item) use (&$items): void {
                $items[] = $item;
            });
            if ($read->isFailure()) {
                return $read;
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /**
     * Emby 4.9 keeps one state for a title that is in two libraries, and Jellyfin one for each item
     * since 10.11. An older Jellyfin may share one, and says so by a key that is not the item's own.
     * A newer one answers such a key too, for an item it added in place of another.
     */
    #[Override]
    public function staysWithin(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $item, array $libraryIds): Result
    {
        if ($connection->type === 'emby') {
            return $this->titlesStayWithin($connection, $baseUrl, $account, $item, $libraryIds);
        }
        if ($item->stateKey !== $item->remoteId) {
            $version = $this->client->getServerVersion($baseUrl, $connection->apiKey);
            if ($version->isFailure()) {
                return self::translate($connection, $version);
            }
            if (version_compare($version->getValue(), self::OWN_STATE_SINCE, '<')) {
                return Result::successWithBool(false, '', LogLevel::Debug);
            }
        }
        if ($item->libraryId !== '') {
            return Result::successWithBool(in_array($item->libraryId, $libraryIds, true), '', LogLevel::Debug);
        }
        $library = $this->client->getLibraryIdOf($baseUrl, $account->access(), $account->id, $item->remoteId);

        return $library->isFailure() ? self::translate($connection, $library) : Result::successWithBool(in_array($library->getValue(), $libraryIds, true), '', LogLevel::Debug);
    }

    /**
     * @param list<string> $libraryIds
     * @return Result<bool>
     */
    private function titlesStayWithin(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $item, array $libraryIds): Result
    {
        $titles = $this->client->getTitlesSharingState($baseUrl, $account->access(), $account->id, $item->remoteId);
        if ($titles->isFailure()) {
            return self::translate($connection, $titles);
        }
        foreach ($titles->getValue() as $title) {
            $library = $this->client->getLibraryIdOf($baseUrl, $account->access(), $account->id, $title);
            if ($library->isFailure()) {
                return self::translate($connection, $library);
            }
            if (!in_array($library->getValue(), $libraryIds, true)) {
                return Result::successWithBool(false, '', LogLevel::Debug);
            }
        }

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    /** A date and a rating go by requests of their own, because a null leaves what is there. */
    #[Override]
    public function write(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $now, WatchState $want): Result
    {
        $emby = $connection->type === 'emby';
        if ($want->lastPlayedAt === null && $now->state->lastPlayedAt !== null) {
            $cleared = $this->client->clearPlayed($baseUrl, $account->access(), $emby, $account->id, $now->remoteId);
            if ($cleared->isFailure()) {
                return self::translate($connection, $cleared);
            }
        }
        if ($want->rating === null && $now->state->rating !== null) {
            $cleared = $this->client->clearRating($baseUrl, $account->access(), $emby, $account->id, $now->remoteId);
            if ($cleared->isFailure()) {
                return self::translate($connection, $cleared);
            }
        }

        $written = $this->client->updateUserData($baseUrl, $account->access(), $emby, $account->id, $now->remoteId, [
            'Played'                => $want->watched,
            'PlayCount'             => $want->plays,
            'PlaybackPositionTicks' => $want->positionMs * self::TICKS_PER_MS,
            'LastPlayedDate'        => $want->lastPlayedAt === null ? null : gmdate('Y-m-d\TH:i:s.0000000\Z', $want->lastPlayedAt),
            'Rating'                => $want->rating,
        ]);

        return $written->isFailure() ? self::translate($connection, $written) : $written;
    }

    /**
     * @param array<string, string> $query
     * @param callable(WatchItem): void $each
     * @param null|callable(): bool $more Whether the page just read is followed by another.
     * @return Result<null>
     */
    private function pages(Connection $connection, string $baseUrl, WatchAccount $account, array $query, callable $each, string $libraryId = '', ?callable $more = null): Result
    {
        $start = 0;
        $total = null;
        do {
            $read = $this->client->getUserItems($baseUrl, $account->access(), $account->id, $query, $start, SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE);
            if ($read->isFailure()) {
                return self::translate($connection, $read);
            }
            $answer = $read->getValue();
            // Paging is by offset, so an item that leaves or joins the list between two pages
            // moves the others, and one of them is never listed. A save without it would have
            // an exact restore clear it.
            $total ??= $answer['total'];
            if ($answer['total'] !== $total) {
                return Result::dependencyFailure(sprintf('The list %s sent changed while it was read, so it is read again by the next save.', self::nameOf($connection)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($answer['items'] as $raw) {
                $item = self::item($raw, $libraryId);
                if ($item !== null) {
                    $each($item);
                }
            }
            $start += count($answer['items']);
            if ($answer['items'] === [] && $start < $answer['total']) {
                return Result::dependencyFailure(sprintf('%s stopped in the middle of a list.', self::nameOf($connection)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        } while ($start < $answer['total'] && ($more === null || $more()));

        return Result::success('', LogLevel::Debug);
    }

    /** @param array<array-key, mixed> $raw */
    private static function item(array $raw, string $libraryId): ?WatchItem
    {
        $type = Cast::toString($raw['Type'] ?? '');
        $remoteId = Cast::toString($raw['Id'] ?? '');
        if ($remoteId === '' || ($type !== 'Episode' && $type !== 'Movie')) {
            return null;
        }
        $paths = [Cast::toString($raw['Path'] ?? '')];
        foreach (Cast::toList($raw['MediaSources'] ?? null) as $source) {
            $paths[] = Cast::toString(Cast::toStringKeyedArray($source)['Path'] ?? '');
        }
        $data = Cast::toStringKeyedArray($raw['UserData'] ?? null);
        $played = Cast::toString($data['LastPlayedDate'] ?? '');
        $lastPlayedAt = $played === '' ? false : strtotime($played);
        $isEpisode = $type === 'Episode';
        $state = new WatchState(
            Cast::toBool($data['Played'] ?? false),
            max(0, Cast::toInt($data['PlayCount'] ?? 0)),
            $lastPlayedAt === false ? null : $lastPlayedAt,
            intdiv(max(0, Cast::toInt($data['PlaybackPositionTicks'] ?? 0)), self::TICKS_PER_MS),
            Cast::toFloatOrNull($data['Rating'] ?? null),
        );
        // Jellyfin 10.11 answers a title's key for an item nobody played and the item's own after.
        $key = str_replace('-', '', Cast::toString($data['Key'] ?? ''));

        return new WatchItem(
            $remoteId,
            $state->isEmpty() || $key === '' ? $remoteId : $key,
            Cast::toString($raw[$isEpisode ? 'SeriesName' : 'Name'] ?? ''),
            $isEpisode ? Cast::toString($raw['Name'] ?? '') : '',
            $isEpisode ? Cast::toIntOrNull($raw['ParentIndexNumber'] ?? null) : null,
            $isEpisode ? Cast::toIntOrNull($raw['IndexNumber'] ?? null) : null,
            array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== ''))),
            $state,
            $libraryId,
        );
    }

    /**
     * A failed read of the server, in words that name the connection, {@see ConnectionFailure::readFailure()}.
     *
     * @template T
     * @param Result<T> $result
     * @return Result<never>
     */
    private static function translate(Connection $connection, Result $result): Result
    {
        return ConnectionFailure::readFailure($connection, $result, LogCategory::forClass(self::class));
    }

    /** The name the person gave the connection, which every sentence of the reader names it by. */
    private static function nameOf(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }
}
