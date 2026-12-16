<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\EpisodeOrders;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyItemEditor;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MetadataProvider\Models\ExternalIdScheme;
use Override;
use stdClass;

/**
 * The episode order of a Jellyfin or Emby series, its Display order, which the server keeps on the
 * series item itself. Emby's web client calls it File order.
 *
 * The order is set by posting the whole item back with `DisplayOrder` changed, through
 * {@see JellyfinFamilyItemEditor}, because `POST /Items/{id}` replaces every field and a partial
 * body damages the item until the server restarts. Jellyfin keeps any text it is sent and Emby
 * drops a value it does not know while it still answers 204, so a change is read back, and one the
 * server did not keep fails. Each server refreshes the series by itself after a change.
 *
 * Both servers take each episode's season and number from its file, so a series is
 * {@see ServerShow::$numbersByFile}: an order changes which of the provider's episodes a file's
 * number names, the episode items keep their ids, and their watch marks stay. Neither server lists
 * what an order holds, so {@see inOrder()} has no answer, and the planner reads the provider's
 * order Tabularr stores, which it fetches again from the provider first for the dialog's read of
 * the server and for a run. See docs/MEDIA_SERVERS.md "Episode orders".
 */
final class JellyfinFamilyShowOrders implements MediaServerShowOrders
{
    /** What a listing of a series answers beyond what it always answers. */
    private const string SERIES_FIELDS = 'DisplayOrder,ProviderIds,RecursiveItemCount,Etag';

    public function __construct(
        private readonly JellyfinFamilyApiClient $api,
        private readonly JellyfinFamilyItemEditor $editor,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return true;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $id = $this->api->getServerId($baseUrl, $connection->apiKey);

        return $id->isFailure() ? self::translate($connection, $id) : $id;
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $ids = self::ids($remoteIds);
        if ($ids === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $user = $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $read = $this->editor->items($baseUrl, $connection->apiKey, $user->getValue(), $ids, self::SERIES_FIELDS);
        if ($read->isFailure()) {
            return self::translate($connection, $read);
        }
        $series = array_values(array_filter($read->getValue(), static fn(array $item): bool => Cast::toString($item['Type'] ?? '') === 'Series' && in_array(Cast::toString($item['Id'] ?? ''), $ids, true)));
        if ($series === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $libraries = $this->api->getLibraries($baseUrl, $connection->apiKey);
        if ($libraries->isFailure()) {
            return self::translate($connection, $libraries);
        }
        $names = [];
        foreach ($libraries->getValue() as $library) {
            $names[Cast::toString($library['ItemId'] ?? '')] = Cast::toString($library['Name'] ?? '');
        }
        $shows = [];
        foreach ($series as $item) {
            $library = $this->api->getLibraryIdOf($baseUrl, $connection->apiKey, $user->getValue(), Cast::toString($item['Id'] ?? ''));
            if ($library->isFailure()) {
                return self::translate($connection, $library);
            }
            $shows[] = self::show($item, $connection->type === 'emby', $library->getValue(), $names[$library->getValue()] ?? '');
        }

        return Result::successWithArray($shows, '', LogLevel::Debug);
    }

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $ids = self::ids($remoteIds);
        if ($ids === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $user = $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $read = $this->editor->items($baseUrl, $connection->apiKey, $user->getValue(), $ids, self::SERIES_FIELDS);
        if ($read->isFailure()) {
            return self::translate($connection, $read);
        }
        $found = [];
        foreach ($read->getValue() as $item) {
            $id = Cast::toString($item['Id'] ?? '');
            if (in_array($id, $ids, true)) {
                $found[$id] = self::fingerprint($item, $connection->type === 'emby');
            }
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * Jellyfin is asked as the administrator, and Emby as no user, because Emby answers a user one
     * item of an episode that has several files, and that item names only its own file, so every
     * other version would read as a file Emby holds no episode of. As no user, it answers an item
     * for each file, as it does for a sync.
     */
    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $user = $connection->type === 'emby' ? Result::successWithString('', '', LogLevel::Debug) : $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $read = $this->api->getSeriesEpisodes($baseUrl, $connection->apiKey, $user->getValue(), $show->remoteId);
        if ($read->isFailure()) {
            return self::translate($connection, $read);
        }

        return Result::successWithArray(array_map(self::episode(...), $read->getValue()), '', LogLevel::Debug);
    }

    /**
     * Neither server lists a series in an order, because each numbers an episode by its file, so the
     * planner reads the provider's order instead, fetched again for the dialog's read of the server
     * and for a run, and never asks this. Where that order lists no episode at a file's number, the
     * plan says that Tabularr cannot tell where the file goes, because the server may still show it
     * right from another source.
     */
    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        return Result::invalidArgumentFailure(self::label($connection) . ' lists no series in an order of its own.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Posts the series back with its Display order set to the order given, '' for Aired, which
     * Jellyfin keeps as an empty value and Emby as `Aired`, reads it back, and asks the server to
     * refresh the series, whose episodes show the new order only after that refresh. A series that
     * holds the order already is not posted.
     */
    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $label = self::label($connection);
        if (!$show->offers($orderId)) {
            return Result::invalidArgumentFailure($label . ' no longer lists this order for ' . LogText::name($show->label()) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $emby = $connection->type === 'emby';
        $user = $this->user($connection, $baseUrl);
        if ($user->isFailure()) {
            return self::translate($connection, $user);
        }
        $value = $orderId === '' && $emby ? 'Aired' : $orderId;
        $edited = $this->editor->edit($baseUrl, $connection->apiKey, $emby, $user->getValue(), $show->remoteId, static function (stdClass $item) use ($value): bool {
            if (Cast::toString($item->DisplayOrder ?? '') === $value) {
                return false;
            }
            $item->DisplayOrder = $value;

            return true;
        });
        if ($edited->isFailure()) {
            return self::translate($connection, $edited);
        }
        $read = $this->editor->items($baseUrl, $connection->apiKey, $user->getValue(), [$show->remoteId], 'DisplayOrder');
        if ($read->isFailure()) {
            return self::translate($connection, $read);
        }
        $item = array_find($read->getValue(), static fn(array $one): bool => Cast::toString($one['Id'] ?? '') === $show->remoteId);
        if ($item === null) {
            return Result::dependencyFailure($label . ' no longer holds ' . LogText::name($show->label()) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $kept = self::orderIdOf($item, $emby);
        if ($kept !== $orderId) {
            return Result::dependencyFailure($label . ' kept ' . LogText::name($show->orderText($kept)) . ' for ' . LogText::name($show->label()) . ' rather than ' . LogText::name($show->orderText($orderId)) . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // The server refreshes the series by itself only about 100 seconds after the change, so the
        // refresh is asked for now, and a file it does not show in the new order yet is read again later.
        return $this->refresh($connection, $baseUrl, $show);
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $asked = $this->api->refreshItem($baseUrl, $connection->apiKey, $show->remoteId);

        return $asked->isFailure() ? self::translate($connection, $asked) : Result::success('', LogLevel::Debug);
    }

    /**
     * A series as the listing answers it. Its GUID is its own id, because the server keeps its
     * order on the item, and it is matched when it holds an ID of TMDB or TheTVDB.
     *
     * @param array<array-key, mixed> $item
     */
    private static function show(array $item, bool $emby, string $libraryId, string $libraryName): ServerShow
    {
        $id = Cast::toString($item['Id'] ?? '');

        return new ServerShow(
            $id,
            $id,
            Cast::toString($item['Name'] ?? ''),
            Cast::toPositiveIntOrNull($item['ProductionYear'] ?? null),
            $libraryId,
            $libraryName,
            self::orderIdOf($item, $emby),
            JellyfinFamilyItemMapper::offeredOrders($emby),
            '',
            null,
            Cast::toInt($item['RecursiveItemCount'] ?? 0),
            self::fingerprint($item, $emby),
            numbersByFile: true,
            matchedByServer: JellyfinFamilyItemMapper::providerId($item, 'Tmdb') !== null || JellyfinFamilyItemMapper::providerId($item, 'Tvdb') !== null,
            // Emby keeps a watched mark on the episode number, so a change moves it to the file that
            // takes the number, and Jellyfin keeps it on the file (lab, 2026-12-07).
            marksFollowEpisode: $emby,
            ids: array_filter([
                ExternalIdScheme::Tmdb->value => JellyfinFamilyItemMapper::providerId($item, 'Tmdb') ?? '',
                ExternalIdScheme::Tvdb->value => JellyfinFamilyItemMapper::providerId($item, 'Tvdb') ?? '',
            ], static fn(string $id): bool => $id !== ''),
        );
    }

    /**
     * The order a series is set to, as the id of one of {@see JellyfinFamilyItemMapper::offeredOrders()}:
     * '' for none, and for Emby's Aired, which Emby answers for a series that sets none.
     *
     * @param array<array-key, mixed> $item
     */
    private static function orderIdOf(array $item, bool $emby): string
    {
        $value = trim(Cast::toString($item['DisplayOrder'] ?? ''));

        return $emby && strcasecmp($value, 'Aired') === 0 ? '' : $value;
    }

    /**
     * What changes when the server's answer about a series does: its order, how many episodes it
     * has, its provider IDs, and its `Etag`, which the server changes when the item changes.
     *
     * @param array<array-key, mixed> $item
     */
    private static function fingerprint(array $item, bool $emby): string
    {
        return hash('sha256', (string) Json::encodeValue([
            self::orderIdOf($item, $emby),
            Cast::toString($item['RecursiveItemCount'] ?? ''),
            Cast::toString($item['Etag'] ?? ''),
            Cast::toStringKeyedArray($item['ProviderIds'] ?? null),
        ]));
    }

    /**
     * An episode as the server shows it. Its GUID names the provider's episode it shows, by TMDB's ID
     * where it holds one and else by TheTVDB's, so an episode the server matched to nothing has a
     * local one. Either server numbers each episode by its file, so an IMDb ID alone, or the title
     * it shows at its number, still tells which episode that is.
     *
     * @param array<array-key, mixed> $row
     */
    private static function episode(array $row): ServerEpisode
    {
        $ids = [];
        foreach (['Tmdb' => ExternalIdScheme::Tmdb, 'Tvdb' => ExternalIdScheme::Tvdb, 'Imdb' => ExternalIdScheme::Imdb] as $key => $scheme) {
            $id = JellyfinFamilyItemMapper::providerId($row, $key);
            if ($id !== null) {
                $ids[$scheme->value] = [$id];
            }
        }
        $remoteId = Cast::toString($row['Id'] ?? '');
        $guid = match (true) {
            isset($ids['tmdb']) => 'tmdb://' . $ids['tmdb'][0],
            isset($ids['tvdb']) => 'tvdb://' . $ids['tvdb'][0],
            default             => 'local://' . $remoteId,
        };
        $paths = [Cast::toString($row['Path'] ?? '')];
        foreach (Cast::toList($row['MediaSources'] ?? null) as $source) {
            $paths[] = Cast::toString(Cast::toStringKeyedArray($source)['Path'] ?? '');
        }
        $date = JellyfinFamilyItemMapper::releaseDate($row['PremiereDate'] ?? null);

        return new ServerEpisode(
            $remoteId,
            Cast::toInt($row['ParentIndexNumber'] ?? 0),
            Cast::toInt($row['IndexNumber'] ?? 0),
            $guid,
            Cast::toString($row['Name'] ?? ''),
            $date === null ? null : substr($date, 0, 10),
            $ids,
            array_values(array_unique(array_filter($paths, static fn(string $path): bool => $path !== ''))),
            byFile: true,
        );
    }

    /**
     * The administrator a read is made as, because Emby answers a whole item only to a user and a
     * listing made as one carries a series' count of episodes.
     *
     * @return Result<string>
     */
    private function user(Connection $connection, string $baseUrl): Result
    {
        $user = $this->api->getAdministratorUserId($baseUrl, $connection->apiKey);
        if ($user->isFailure()) {
            return $user;
        }
        $id = Cast::toString($user->getValue());

        return $id === ''
            ? Result::dependencyFailure('The server names no enabled administrator to read items as.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithString($id, '', LogLevel::Debug);
    }

    /**
     * @param list<string> $remoteIds
     * @return list<string>
     */
    private static function ids(array $remoteIds): array
    {
        return array_values(array_unique(array_filter(array_map(static fn(string $id): string => trim($id), $remoteIds), static fn(string $id): bool => $id !== '')));
    }

    /** The name the person gave the connection, which every sentence of the reader names it by. */
    private static function label(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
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
}
