<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeFeed;
use App\Library\RecentChanges\ConnectionChangePage;
use App\Library\RecentChanges\ConnectionChangeQuery;
use App\Library\RecentChanges\SavedLibraries;

/**
 * The change feed of Jellyfin and Emby, read from the movies, episodes and tracks the server
 * saved since a moment, across every library in one request.
 *
 * Each item is a change keyed by its id and etag, so an item saved again counts again. The
 * answer covers through the server's own clock, read from its `Date` header. Jellyfin is read as
 * its full-access user, which is kept in the cursor state, so a quiet server costs one request.
 * Emby is read with no user, because a request that names one shows only one of the items that
 * share a `PresentationUniqueKey`, so when two of them were saved since the moment, as when Emby
 * refreshes a show or a movie, the read was given one and the other waited for a full walk.
 *
 * A server that saved most of its library again, as Jellyfin does after its own scan, answers
 * with every item, and on 2026-11-27 each run read such a library page after page until it was
 * stopped, so it never saved where it was. The read therefore stops when the query says so and
 * keeps where it stopped, and the next read goes on from there, with the moment its first page
 * answered at, so no item saved while the read went on is missed.
 *
 * The items come in the order {@see JellyfinFamilyApiClient::SAVED_ITEMS_ORDER} names, so the
 * changes of one series come together in one part. An item saved again keeps its place in that
 * order, but an item the server deletes moves every later item one place earlier, and an item
 * saved for the first time since the moment moves them one place later. Each page after the
 * first therefore starts {@see SettingsRegistry::RECENT_CHANGES_RESUME_MARGIN} items before the
 * place where the page before it ended and skips the items that page gave, and a read that goes
 * on in a later part does the same with the ids the part before kept in the cursor. No item that
 * stays listed for the whole read is passed over while fewer items than that margin are deleted
 * between two pages, and an item listed for the first time is read by the next read at the
 * latest, because it was saved after the moment the read covers. When the server deleted that
 * many items or more, as it does when a whole show is removed between two runs, the page holds
 * none of the items the read was given last, and the read starts again at the first item of the
 * same moment, which gives the items of the earlier parts once more and passes over none.
 *
 * A server that saved more than half of what it holds again is not read change by change. The
 * first page of a read that starts afresh says how many items were saved, and when that is more
 * than one page, one request more says how many the server holds. Past half of them, one request
 * per library says which libraries hold the saved items, and the answer names those libraries
 * with no change, covering through the moment of the first page, so the run reads each of them
 * once and the next read asks only for what was saved after it. That moment stays in the state,
 * and a read asks from no earlier than it, because every read reaches
 * {@see SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS} before the cursor, which would hold the
 * whole resave again, while the libraries' read covers everything saved before it began.
 */
final class JellyfinFamilyChangeFeed implements ConnectionChangeFeed
{
    private const string USER_STATE = 'user';

    /** Where a read that stopped goes on, as the index of the next item. */
    private const string RESUME_START_STATE = 'resume_start';

    /** The server's moment at the first page of the read that stopped, which the whole read covers. */
    private const string RESUME_THROUGH_STATE = 'resume_through';

    /** The ids of the last items the read that stopped gave, which the next part skips. */
    private const string RESUME_SEEN_STATE = 'resume_seen';

    /**
     * The order the kept place counts in. A place that a read in another order kept says
     * nothing about this order, so such a read starts again from the first item of the same
     * moment.
     */
    private const string ORDER_STATE = 'order';

    private const string ORDER = 'series';

    /** The moment a read of whole libraries covered through, from which a later read asks at the earliest. */
    private const string LIBRARIES_THROUGH_STATE = 'libraries_through';

    /** The connection type of Emby, whose feed is ordered by the item id last. */
    private const string EMBY_TYPE = 'emby';

    public function __construct(
        private readonly JellyfinFamilyApiClient $client,
        private readonly ConnectionRegistry $connectionRegistry,
    ) {}

    public function types(): array
    {
        return array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, JellyfinModule::descriptors());
    }

    public function changesSince(Connection $connection, ConnectionChangeQuery $query): Result
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $token = trim($connection->apiKey);
        $server = $this->client->getServerId($baseUrl, $token);
        if ($server->isFailure()) {
            return $server;
        }
        $sameServer = ($query->state[self::SERVER_STATE] ?? $server->getValue()) === $server->getValue();
        // A read of another server starts at its first item, because the place belongs to the
        // other server, and so does a read whose place was counted in another order.
        $samePlace = $sameServer && ($query->state[self::ORDER_STATE] ?? '') === self::ORDER;
        $start = $samePlace ? max(0, Cast::toInt($query->state[self::RESUME_START_STATE] ?? 0)) : 0;
        $seen = $start > 0
            ? array_values(array_filter(explode(',', $query->state[self::RESUME_SEEN_STATE] ?? ''), static fn(string $id): bool => $id !== ''))
            : [];
        $kept = $sameServer ? Cast::toInt($query->state[self::RESUME_THROUGH_STATE] ?? 0) : 0;
        $through = $kept > 0 ? $kept : null;
        $floor = $sameServer ? Cast::toInt($query->state[self::LIBRARIES_THROUGH_STATE] ?? 0) : 0;
        $since = max($query->since, $floor);
        if (strtolower($connection->type) === self::EMBY_TYPE) {
            // Emby is read with no user, because a request that names one shows only one of the
            // items that share a key, and only Emby orders by the id, see
            // JellyfinFamilyApiClient::getItemsSavedSince().
            $userId = null;
            $read = $this->read($baseUrl, $token, null, $query, $since, $start, $through, $seen, true);
        } else {
            $userId = $sameServer ? $query->state[self::USER_STATE] ?? '' : '';
            $read = $userId === '' ? null : $this->read($baseUrl, $token, $userId, $query, $since, $start, $through, $seen, false);
            if ($read === null || $read->isFailure()) {
                // A kept user that is gone fails the read, so the user is resolved again once.
                $user = $this->client->getAdministratorUserId($baseUrl, $token);
                if ($user->isFailure()) {
                    return $user;
                }
                $userId = $user->getValue();
                if ($userId === null || $userId === '') {
                    return Result::commandFailure(LogText::name($connection->name) . ' has no full-access user to read saved items as.', LogLevel::Warning)
                        ->withCategory(LogCategory::forClass(self::class));
                }
                $read = $this->read($baseUrl, $token, $userId, $query, $since, $start, $through, $seen, false);
            }
        }
        if ($read->isFailure()) {
            return $read;
        }
        [$changes, $through, $next, $last, $savedAgain] = $read->getValue();
        $state = ($userId === null ? [] : [self::USER_STATE => $userId]) + [self::SERVER_STATE => $server->getValue(), self::ORDER_STATE => self::ORDER];
        // A part keeps the moment, so its place counts in the same listing, until the cursor passes it.
        if ($floor > $query->since) {
            $state[self::LIBRARIES_THROUGH_STATE] = (string) $floor;
        }
        if ($savedAgain !== null) {
            if ($through !== null) {
                $state[self::LIBRARIES_THROUGH_STATE] = (string) $through;
            }

            return Result::successWithObject(new ConnectionChangePage([], $through, $state, true, $savedAgain), LogText::name($connection->name) . ' saved most of what it holds again.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($next !== null) {
            $state[self::RESUME_START_STATE] = (string) $next;
            $state[self::RESUME_THROUGH_STATE] = (string) ($through ?? 0);
            $state[self::RESUME_SEEN_STATE] = implode(',', $last);

            return Result::successWithObject(new ConnectionChangePage($changes, null, $state, false), 'Part of the saved items read.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new ConnectionChangePage($changes, $through, $state), 'Saved items read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The changes from `$start` on, the moment the read covers, the place where it goes on, which
     * is null once every page was read, the ids of the last items it was given, and the libraries
     * of a server that saved most of what it holds again, which comes with no change. `$since` is
     * the moment the read asks from, and `$seen` holds the ids that the part before was given
     * last, which the first page skips.
     *
     * @param list<string> $seen
     * @return Result<array{0: list<ConnectionChange>, 1: int|null, 2: int|null, 3: list<string>, 4: SavedLibraries|null}>
     */
    private function read(string $baseUrl, #[\SensitiveParameter] string $token, ?string $userId, ConnectionChangeQuery $query, int $since, int $start, ?int $through, array $seen, bool $tieOnId): Result
    {
        $margin = SettingsRegistry::RECENT_CHANGES_RESUME_MARGIN;
        // Only a read that starts afresh asks whether the server saved most of what it holds,
        // because a read that goes on was already found to be changes worth reading one by one.
        $afresh = $start === 0 && $through === null;
        $changes = [];
        /** @var array<string, true> $taken */
        $taken = [];
        $given = $seen;
        $first = true;
        do {
            if (!$first && !$query->mayReadMore(count($changes))) {
                return Result::successWithArray([$changes, $through, $start, array_slice($given, -$margin), null], '', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $first = false;
            // A page that follows another starts a margin earlier, so an item that moved one
            // place earlier because the server deleted another is still on it.
            $ask = max(0, $start - $margin);
            $page = $this->client->getItemsSavedSince($baseUrl, $token, $userId, $since, $ask, SettingsRegistry::RECENT_CHANGES_PAGE_SIZE + $start - $ask, $tieOnId);
            if ($page->isFailure()) {
                return $page;
            }
            $through ??= $page->getValue()['server_time'];
            if ($afresh && $page->getValue()['total'] > SettingsRegistry::RECENT_CHANGES_PAGE_SIZE) {
                $afresh = false;
                $saved = $this->savedLibraries($baseUrl, $token, $userId, $since, $page->getValue()['total']);
                if ($saved->isFailure()) {
                    return $saved;
                }
                if ($saved->getValue() !== null) {
                    return Result::successWithArray([[], $through, null, [], $saved->getValue()], '', LogLevel::Debug)
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
            $items = $page->getValue()['items'];
            if ($ask > 0 && $given !== [] && !self::holdsOneOf($items, $given)) {
                // None of the items the read was given last is on the page that starts a margin
                // before its place, so the server deleted at least a margin of items before that
                // place, or every one of those items, and the items after them stand earlier than
                // the page begins. The read has lost its place and starts again at the first item.
                $start = 0;
                $ask = 0;
                $given = [];
                $page = $this->client->getItemsSavedSince($baseUrl, $token, $userId, $since, 0, SettingsRegistry::RECENT_CHANGES_PAGE_SIZE, $tieOnId);
                if ($page->isFailure()) {
                    return $page;
                }
                $items = $page->getValue()['items'];
            }
            $skip = array_fill_keys($given, true);
            $given = [];
            $fresh = [];
            foreach ($items as $item) {
                $id = Cast::toString($item['Id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $given[] = $id;
                if (isset($skip[$id]) || isset($taken[$id])) {
                    continue;
                }
                $taken[$id] = true;
                $path = Cast::toString($item['Path'] ?? '');
                $fresh[] = new ConnectionChange(self::changeKey($id, Cast::toString($item['Etag'] ?? '')), null, $path === '' ? [] : [$path], titleItemId: self::titleItemId($item, $id));
            }
            array_push($changes, ...$fresh);
            $query->took($fresh);
            $start = $ask + count($items);
            $total = $page->getValue()['total'];
            $query->tell(min($start, $total), $total);
        } while ($items !== [] && $start < $total);

        return Result::successWithArray([$changes, $through, null, [], null], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The key of the change an item makes, its id and its etag, which every save of the item
     * changes. A walk that serves Get Recent Changes from Managers and Servers keeps this key for
     * each item it read, see {@see \App\MediaServer\Support\MediaServerReadKeys}, so both spell it
     * here.
     */
    public static function changeKey(string $id, string $etag): string
    {
        return $id . ':' . $etag;
    }

    /**
     * The server's id of the title an item belongs to, which a read by id fetches: a movie's own
     * id and an episode's series id. A track gives none, because its album is no title a read by
     * id fetches, and neither does an episode the server names no series for.
     *
     * @param array<array-key, mixed> $item
     */
    private static function titleItemId(array $item, string $id): ?string
    {
        $titleId = match (Cast::toString($item['Type'] ?? '')) {
            'Movie' => $id,
            'Episode' => Cast::toString($item['SeriesId'] ?? ''),
            default => '',
        };

        return $titleId === '' ? null : $titleId;
    }

    /**
     * Whether a page holds one of the items with the ids `$ids`.
     *
     * @param list<array<array-key, mixed>> $items
     * @param list<string> $ids
     */
    private static function holdsOneOf(array $items, array $ids): bool
    {
        $wanted = array_fill_keys($ids, true);
        foreach ($items as $item) {
            if (isset($wanted[Cast::toString($item['Id'] ?? '')])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The libraries of a server whose `$saved` items saved since the moment are more than half of
     * what it holds, or null when they are not, with one request for what the server holds and
     * one for each library.
     *
     * @return Result<SavedLibraries|null>
     */
    private function savedLibraries(string $baseUrl, #[\SensitiveParameter] string $token, ?string $userId, int $since, int $saved): Result
    {
        $held = $this->client->countItemsSavedSince($baseUrl, $token, $userId);
        if ($held->isFailure()) {
            return $held;
        }
        if (!SavedLibraries::mostOf($saved, $held->getValue())) {
            return Result::successWithNullableObject(null, SavedLibraries::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $libraries = $this->client->getLibraries($baseUrl, $token);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $folders = [];
        foreach ($libraries->getValue() as $library) {
            $id = Cast::toString($library['ItemId'] ?? '');
            if ($id === '') {
                continue;
            }
            $count = $this->client->countItemsSavedSince($baseUrl, $token, $userId, $since, $id);
            if ($count->isFailure()) {
                return $count;
            }
            if ($count->getValue() > 0) {
                $locations = is_array($library['Locations'] ?? null) ? $library['Locations'] : [];
                $folders[Cast::toString($library['Name'] ?? $id)] = array_values(array_filter(array_map(Cast::toString(...), $locations), static fn(string $folder): bool => $folder !== ''));
            }
        }

        return Result::successWithNullableObject(new SavedLibraries($saved, $held->getValue(), $folders), SavedLibraries::class, '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
