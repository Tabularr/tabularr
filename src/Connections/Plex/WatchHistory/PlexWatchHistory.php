<?php

declare(strict_types=1);

namespace App\Connections\Plex\WatchHistory;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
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
 * What the server owner, every Home user, and every friend the server is shared with have watched.
 *
 * Plex keeps a state by GUID, so one show in two libraries has one. It takes no date, and a play
 * count goes up by one request a play. See docs/MEDIA_SERVERS.md "Watch history".
 */
final class PlexWatchHistory implements MediaServerWatchHistory
{
    /** The library types read, each with the item type that carries a state. */
    private const array TYPES = ['movie' => 1, 'show' => 4];

    /**
     * What lists the items an account holds something about. The first two alone gave every marked
     * item of Plex 1.43.3, and the others cost a request each.
     */
    private const array MARKED = ['lastViewedAt', 'userRating', 'viewCount', 'viewOffset'];

    /** The id of the account the connection signs in as, on every Plex server. */
    private const string OWNER_ID = '1';

    /** Why the account the connection signs in as takes no saved marks while plex.tv does not answer. */
    private const string UNCHECKED = 'plex.tv did not answer, so Tabularr cannot check that the connection\'s token still signs in as the person whose marks these are, and this account takes none of them. The restore of this account works again once plex.tv answers.';

    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly PlexAccountClient $accounts,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function keepsDates(): bool
    {
        return false;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $id = $this->plex->getIdentity($baseUrl, $connection->apiKey);

        return $id->isFailure() ? self::translate($connection, $id) : $id;
    }

    #[Override]
    public function serverTime(Connection $connection, string $baseUrl): Result
    {
        $time = $this->plex->getServerTime($baseUrl, $connection->apiKey);

        return $time->isFailure() ? self::translate($connection, $time) : $time;
    }

    #[Override]
    public function accounts(Connection $connection, string $baseUrl): Result
    {
        $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);
        if ($identity->isFailure()) {
            return self::translate($connection, $identity);
        }
        $machine = $identity->getValue();
        $home = $this->accounts->homeUsers($connection->apiKey, $machine);
        $shared = $home->isSuccess() ? $this->accounts->sharedUsers($connection->apiKey, $machine, $machine) : $home;
        $self = $this->accounts->accountId($connection->apiKey, $machine);
        $person = $self->isSuccess() ? $self->getValue() : '';
        // plex.tv refuses a token that is no account's, and asking again changes nothing. A plex.tv
        // that does not answer leaves open whose the token is, so no save of a person is put on it.
        $unchecked = $self->isFailure() && !$self->isInvalidArgumentFailure() ? self::UNCHECKED : '';
        $owner = $home->isSuccess() ? array_find($home->getValue(), static fn(array $user): bool => $user['owner']) : null;
        // The token of a Home user names the Home's owner too, and reads the user's own marks.
        if ($owner !== null && $person !== '' && $owner['id'] !== $person) {
            $owner = null;
        }
        $accounts = [new WatchAccount(
            self::OWNER_ID,
            $owner['name'] ?? $connection->name,
            $owner === null ? WatchAccountKind::User : WatchAccountKind::Owner,
            $connection->apiKey,
            $person,
            $unchecked,
        )];
        if ($shared->isFailure()) {
            return Result::successWithObject(new WatchAccounts($accounts, [new UnreadWatchAccount('Home users and friends', $shared->getMessage(), failed: !$shared->isInvalidArgumentFailure(), everyone: true)]), $shared->getMessage(), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $tokens = array_column($shared->getValue(), 'token', 'id');
        $unread = [];
        $homeIds = [];
        foreach ($home->isSuccess() ? $home->getValue() : [] as $user) {
            $homeIds[$user['id']] = true;
            if ($user['owner']) {
                continue;
            }
            $token = $tokens[$user['id']] ?? '';
            if ($token === '') {
                $unread[] = new UnreadWatchAccount($user['name'], 'The server is not shared with this Home user.');
                continue;
            }
            $accounts[] = new WatchAccount($user['id'], $user['name'], WatchAccountKind::HomeUser, $token);
        }
        foreach ($shared->getValue() as $user) {
            if (!isset($homeIds[$user['id']])) {
                $token = $tokens[$user['id']] ?? '';
                if ($token === '') {
                    $unread[] = new UnreadWatchAccount($user['name'], 'Plex gives no access for this friend, who may not have accepted the invitation yet.');
                    continue;
                }
                $accounts[] = new WatchAccount($user['id'], $user['name'], WatchAccountKind::Friend, $token);
            }
        }

        return Result::successWithObject(
            new WatchAccounts($accounts, $unread),
            $unread === [] ? '' : 'Not read: ' . ListWords::joined(array_map(static fn(UnreadWatchAccount $account): string => $account->name, $unread)) . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    #[Override]
    public function libraries(Connection $connection, string $baseUrl, WatchAccount $account): Result
    {
        $sections = $this->plex->getSections($baseUrl, $account->access());
        if ($sections->isFailure()) {
            return self::translate($connection, $sections);
        }
        $libraries = [];
        foreach ($sections->getValue() as $section) {
            $type = self::TYPES[Cast::toString($section['type'] ?? '')] ?? 0;
            $key = Cast::toString($section['key'] ?? '');
            if ($type !== 0 && $key !== '') {
                $libraries[] = new WatchLibrary($key, Cast::toString($section['title'] ?? ''), $type);
            }
        }

        return Result::successWithArray($libraries, '', LogLevel::Debug);
    }

    #[Override]
    public function readMarked(Connection $connection, string $baseUrl, WatchAccount $account, WatchLibrary $library, callable $each): Result
    {
        $seen = [];
        foreach (self::MARKED as $field) {
            $read = self::pages(
                $connection,
                fn(int $start): Result => $this->plex->getMarkedItems($baseUrl, $account->access(), $library->id, $library->itemType, $field, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE),
                static function (WatchItem $item) use (&$seen, $each): void {
                    if (!isset($seen[$item->remoteId]) && !$item->state->isEmpty()) {
                        $seen[$item->remoteId] = true;
                        $each($item);
                    }
                },
            );
            if ($read->isFailure()) {
                return $read;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    #[Override]
    public function holdsSeries(Connection $connection, string $baseUrl, WatchAccount $account, string $seriesId): Result
    {
        $page = $this->plex->getAllLeaves($baseUrl, $account->access(), Cast::toInt($seriesId), 0, 1, classifyNotFound: true);

        return $page->isFailure() && !$page->isFileNotFoundFailure() ? self::translate($connection, $page) : Result::successWithBool($page->isSuccess(), '', LogLevel::Debug);
    }

    /**
     * None, because Plex keeps a show's item when its folder is renamed: on Plex 1.43.6 the show of
     * #1 HAPPY FAMILY USA kept its id in two libraries after its folder was renamed whole (806).
     */
    #[Override]
    public function seriesAt(Connection $connection, string $baseUrl, WatchAccount $account, array $folders): Result
    {
        return Result::successWithArray([], '', LogLevel::Debug);
    }

    /** Plex answers 404 for a series the account cannot see, as for one that is gone. Neither has anything to read. */
    #[Override]
    public function readSeries(Connection $connection, string $baseUrl, WatchAccount $account, array $seriesIds): Result
    {
        $items = [];
        foreach ($seriesIds as $seriesId) {
            $read = self::pages(
                $connection,
                fn(int $start): Result => self::orNothing($this->plex->getAllLeaves($baseUrl, $account->access(), Cast::toInt($seriesId), $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE, classifyNotFound: true)),
                static function (WatchItem $item) use (&$items): void {
                    $items[] = $item;
                },
            );
            if ($read->isFailure()) {
                return $read;
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /**
     * The first page of every account's episodes of every series is asked
     * {@see SettingsRegistry::PLEX_WATCH_ACCOUNTS_AT_ONCE} at a time, and a series longer than a
     * page reads its other pages after, for that account alone.
     */
    #[Override]
    public function readSeriesOfEach(Connection $connection, string $baseUrl, array $accounts, array $seriesIds): array
    {
        $asks = [];
        $of = [];
        foreach ($accounts as $index => $account) {
            foreach ($seriesIds as $seriesId) {
                $asks[] = ['token' => $account->access(), 'ratingKey' => Cast::toInt($seriesId)];
                $of[] = [$index, $seriesId];
            }
        }
        $firsts = $this->plex->getAllLeavesOfEach($baseUrl, $asks, SettingsRegistry::PLEX_SYNC_PAGE_SIZE);
        $bySeries = array_fill(0, count($accounts), []);
        $failed = [];
        foreach ($of as $key => [$index, $seriesId]) {
            if (isset($failed[$index])) {
                continue;
            }
            $account = $accounts[$index];
            $first = self::orNothing($firsts[$key]);
            if ($first->isFailure()) {
                $failed[$index] = self::translate($connection, $first);
                continue;
            }
            $items = [];
            $read = self::pages(
                $connection,
                fn(int $start): Result => $start === 0 ? $first : self::orNothing($this->plex->getAllLeaves($baseUrl, $account->access(), Cast::toInt($seriesId), $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE, classifyNotFound: true)),
                static function (WatchItem $item) use (&$items): void {
                    $items[] = $item;
                },
            );
            if ($read->isFailure()) {
                $failed[$index] = $read;
                continue;
            }
            $bySeries[$index][$seriesId] = $items;
        }

        return array_map(
            static fn(int $index): Result => $failed[$index] ?? Result::successWithArray($bySeries[$index], '', LogLevel::Debug),
            array_keys($accounts),
        );
    }

    /**
     * @param Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}> $page
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int, section: string}>
     */
    private static function orNothing(Result $page): Result
    {
        return $page->isFileNotFoundFailure() ? Result::successWithArray(['items' => [], 'total' => 0, 'section' => ''], '', LogLevel::Debug) : $page;
    }

    #[Override]
    public function readItems(Connection $connection, string $baseUrl, WatchAccount $account, array $remoteIds): Result
    {
        $items = [];
        $keys = array_values(array_filter(array_map(Cast::toInt(...), $remoteIds), static fn(int $key): bool => $key > 0));
        foreach (array_chunk($keys, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $chunk) {
            $batch = $this->plex->getMetadataBatch($baseUrl, $account->access(), $chunk);
            if ($batch->isFailure()) {
                return self::translate($connection, $batch);
            }
            foreach ($batch->getValue() as $metadata) {
                $item = self::item($metadata);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /** Plex shares a state between every item of one GUID, so it is asked where they are. */
    #[Override]
    public function staysWithin(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $item, array $libraryIds): Result
    {
        if ($item->stateKey === $item->remoteId) {
            return Result::successWithBool(in_array($item->libraryId, $libraryIds, true), '', LogLevel::Debug);
        }
        $found = $this->plex->getSectionsOfGuid($baseUrl, $account->access(), $item->stateKey);

        return $found->isFailure()
            ? self::translate($connection, $found)
            : Result::successWithBool($found->getValue() !== [] && array_diff($found->getValue(), $libraryIds) === [], '', LogLevel::Debug);
    }

    /**
     * A play is written by a request each, which clears the position, so the position goes last.
     * A count that goes down, or a position that goes, starts from unwatched.
     */
    #[Override]
    public function write(Connection $connection, string $baseUrl, WatchAccount $account, WatchItem $now, WatchState $want): Result
    {
        $plays = $now->state->plays;
        $requests = [];
        if ($want->plays < $plays || ($want->positionMs === 0 && $now->state->positionMs > 0 && $want->plays === $plays)) {
            $requests[] = ['/:/unscrobble', []];
            $plays = 0;
        }
        for (; $plays < $want->plays; $plays++) {
            $requests[] = ['/:/scrobble', []];
        }
        if ($want->positionMs > 0 && ($requests !== [] || $want->positionMs !== $now->state->positionMs)) {
            $requests[] = ['/:/progress', ['time' => (string) $want->positionMs, 'state' => 'stopped']];
        }
        if ($want->rating !== $now->state->rating) {
            $requests[] = ['/:/rate', ['rating' => $want->rating === null ? '-1' : rtrim(rtrim(number_format($want->rating, 1, '.', ''), '0'), '.')]];
        }
        foreach ($requests as [$path, $query]) {
            $sent = $this->plex->putWatchState($baseUrl, $account->access(), $path, $now->remoteId, $query);
            if ($sent->isFailure()) {
                return self::translate($connection, $sent);
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * @param callable(int): Result<array{items: list<array<array-key, mixed>>, total: int|null, section?: string}> $page
     * @param callable(WatchItem): void $each
     * @return Result<null>
     */
    private static function pages(Connection $connection, callable $page, callable $each): Result
    {
        $start = 0;
        $total = null;
        do {
            $read = $page($start);
            if ($read->isFailure()) {
                return self::translate($connection, $read);
            }
            $answer = $read->getValue();
            // A list with no total cannot be told from one cut short, and a save without its end
            // would have an exact restore clear what the save left out.
            if ($answer['total'] === null) {
                return Result::dependencyFailure(sprintf('%s sent no item count for a list, so it is read again by the next save.', self::nameOf($connection)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            // Paging is by offset, so an item that leaves or joins the list between two pages
            // moves the others, and one of them is never listed. A save without it would have
            // an exact restore clear it.
            $total ??= $answer['total'];
            if ($answer['total'] !== $total) {
                return Result::dependencyFailure(sprintf('The list %s sent changed while it was read, so it is read again by the next save.', self::nameOf($connection)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($answer['items'] as $metadata) {
                $item = self::item($metadata, $answer['section'] ?? '');
                if ($item !== null) {
                    $each($item);
                }
            }
            $start += count($answer['items']);
            if ($answer['items'] === [] && $start < $answer['total']) {
                return Result::dependencyFailure(sprintf('%s stopped in the middle of a list.', self::nameOf($connection)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        } while ($start < $answer['total']);

        return Result::success('', LogLevel::Debug);
    }

    /** @param array<array-key, mixed> $metadata */
    private static function item(array $metadata, string $section = ''): ?WatchItem
    {
        $type = Cast::toString($metadata['type'] ?? '');
        $remoteId = Cast::toString($metadata['ratingKey'] ?? '');
        if ($remoteId === '' || ($type !== 'episode' && $type !== 'movie')) {
            return null;
        }
        $paths = [];
        foreach (Cast::toList($metadata['Media'] ?? null) as $media) {
            foreach (Cast::toList(Cast::toStringKeyedArray($media)['Part'] ?? null) as $part) {
                $paths[] = Cast::toString(Cast::toStringKeyedArray($part)['file'] ?? '');
            }
        }
        $plays = max(0, Cast::toInt($metadata['viewCount'] ?? 0));
        $guid = Cast::toString($metadata['guid'] ?? '');
        $isEpisode = $type === 'episode';

        return new WatchItem(
            $remoteId,
            str_starts_with($guid, 'plex://') ? $guid : $remoteId,
            Cast::toString($metadata[$isEpisode ? 'grandparentTitle' : 'title'] ?? ''),
            $isEpisode ? Cast::toString($metadata['title'] ?? '') : '',
            $isEpisode ? Cast::toIntOrNull($metadata['parentIndex'] ?? null) : null,
            $isEpisode ? Cast::toIntOrNull($metadata['index'] ?? null) : null,
            array_values(array_filter($paths, static fn(string $path): bool => $path !== '')),
            new WatchState(
                $plays > 0,
                $plays,
                Cast::toPositiveIntOrNull($metadata['lastViewedAt'] ?? null),
                max(0, Cast::toInt($metadata['viewOffset'] ?? 0)),
                Cast::toFloatOrNull($metadata['userRating'] ?? null),
                Cast::toPositiveIntOrNull($metadata['lastRatedAt'] ?? null),
            ),
            Cast::toString($metadata['librarySectionID'] ?? '') ?: $section,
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
