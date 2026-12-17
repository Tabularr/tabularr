<?php

declare(strict_types=1);

namespace App\Connections\Plex\Services;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\PlexModule;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeFeed;
use App\Library\RecentChanges\ConnectionChangePage;
use App\Library\RecentChanges\ConnectionChangeQuery;

/**
 * The change feed of Plex, read from each section's movies, episodes and tracks updated or added
 * since a moment.
 *
 * Every section lists its items updated since the moment, because Plex moves neither the
 * section's `updatedAt` nor its `contentChangedAt` when it refreshes one of its items, although
 * the item's own `updatedAt` moves, so a quiet server costs the section listing and one request
 * a section. A section whose two stamps are not the ones the last read kept then lists its items
 * added since the moment that the first question did not list, which a section whose stamps did
 * not move has none of, because a file Plex adds moves `contentChangedAt`. The second question
 * is there because Plex gives an item it has not matched no `updatedAt`, so a new file Plex lists
 * but cannot match would never be named, and a scan would then count Plex's library scans toward
 * giving that file up although Plex lists it. A label or summary edit moves no `updatedAt` at all,
 * the item's included, so the feed cannot name it, and neither can it name a media analysis that
 * left what Plex stores as it was.
 * Each item is a change keyed by its rating key and its `updatedAt`, or its `addedAt` when it
 * has no `updatedAt`, naming its files, so an item Plex matches later is named once more.
 *
 * A read stops between two pages when the query says so, and keeps the section, the question,
 * and the place it stopped at. A section it did not finish keeps the stamps of the last read, so
 * the next read lists it again from there. The part that goes on asks no section listed before
 * that one whose stamps did not move, because an earlier part of the same read, from the same
 * moment, read it whole, and a section that held a part's worth of changes by itself would
 * otherwise fill every later part, so the read would never reach the section it stopped in.
 *
 * An item Plex deletes moves every later item of the section one place earlier, so each page
 * after the first starts {@see SettingsRegistry::RECENT_CHANGES_RESUME_MARGIN} items before the
 * place where the page before it ended and skips the items that page gave, and a read that goes
 * on in a later part does the same with the rating keys the part before kept in the state. When
 * Plex deleted that many items or more before the place, as it does when a whole show is
 * removed, the page holds none of the items the read was given last, so the read has lost its
 * place and starts the section again at its first item, which gives the items before the place
 * once more and passes over none.
 */
final class PlexChangeFeed implements ConnectionChangeFeed
{
    /** The item type a section of each kind lists its files under. */
    private const array LEAF_TYPES = ['movie' => 1, 'show' => 4, 'artist' => 10];

    /** The section a read that stopped goes on in. */
    private const string RESUME_SECTION_STATE = 'resume_section';

    /** Where in that section the read goes on, as the index of the next item. */
    private const string RESUME_START_STATE = 'resume_start';

    /** The rating keys of the last items the read that stopped gave, which the next part skips. */
    private const string RESUME_SEEN_STATE = 'resume_seen';

    /**
     * The question the read that stopped was asking in that section. It is kept only for the
     * question by `addedAt`, so a state without it goes on with the question by `updatedAt`.
     */
    private const string RESUME_FIELD_STATE = 'resume_field';

    /** The question by when Plex last updated an item. */
    private const string UPDATED = 'updatedAt';

    /** The question by when Plex added an item, which lists the items Plex has not matched. */
    private const string ADDED = 'addedAt';

    public function __construct(
        private readonly PlexApiClient $client,
        private readonly ConnectionRegistry $connectionRegistry,
    ) {}

    public function types(): array
    {
        return array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, PlexModule::descriptors());
    }

    public function changesSince(Connection $connection, ConnectionChangeQuery $query): Result
    {
        $baseUrl = $this->connectionRegistry->buildConnectionBaseUrl($connection);
        $token = trim($connection->apiKey);
        $identity = $this->client->getIdentity($baseUrl, $token);
        if ($identity->isFailure()) {
            return $identity;
        }
        $sections = $this->client->getSections($baseUrl, $token);
        if ($sections->isFailure()) {
            return $sections;
        }

        // A section with no folder a library path covers holds no file Tabularr reads, so it is not
        // listed and keeps no stamps, and once a library path covers it, it is asked both
        // questions from the cursor's moment, as a section Plex added since the last read is.
        $sections = array_values(array_filter($sections->getValue(), static fn(array $section): bool => $query->readsOneOf(self::folders($section))));
        $sameServer = ($query->state[self::SERVER_STATE] ?? $identity->getValue()) === $identity->getValue();
        $resumeSection = $sameServer ? $query->state[self::RESUME_SECTION_STATE] ?? '' : '';
        $resumeStart = Cast::toInt($query->state[self::RESUME_START_STATE] ?? 0);
        $resumeSeen = array_values(array_filter(explode(',', $query->state[self::RESUME_SEEN_STATE] ?? ''), static fn(string $id): bool => $id !== ''));
        $resumeField = ($query->state[self::RESUME_FIELD_STATE] ?? '') === self::ADDED ? self::ADDED : self::UPDATED;
        $changes = [];
        $state = [self::SERVER_STATE => $identity->getValue()];
        $next = null;
        // The sections listed before the one an earlier part stopped in, which that part read.
        $readBefore = $resumeSection !== '' && in_array($resumeSection, array_map(static fn(array $section): string => Cast::toString($section['key'] ?? ''), $sections), true);
        foreach ($sections as $section) {
            $key = Cast::toString($section['key'] ?? '');
            $type = self::LEAF_TYPES[Cast::toString($section['type'] ?? '')] ?? null;
            if ($key === '' || $type === null) {
                continue;
            }
            $stamps = Cast::toString($section['updatedAt'] ?? '') . ':' . Cast::toString($section['contentChangedAt'] ?? '');
            $kept = $query->state['section:' . $key] ?? null;
            // A section the read did not finish keeps the stamps it had, so the next read lists it.
            if ($next === null && $changes !== [] && !$query->mayReadMore(count($changes))) {
                $next = [$key, 0, [], self::UPDATED];
            }
            if ($next !== null) {
                if ($kept !== null) {
                    $state['section:' . $key] = $kept;
                }
                continue;
            }
            $resumes = $key === $resumeSection;
            $readBefore = $readBefore && !$resumes;
            if ($readBefore && $kept === $stamps) {
                $state['section:' . $key] = $stamps;
                continue;
            }
            // A read that stopped among the added items already asked the first question, and a
            // section whose stamps did not move added no file, so it is asked only the first.
            $questions = match (true) {
                $resumes && $resumeField === self::ADDED => [self::ADDED],
                $kept === $stamps => [self::UPDATED],
                default => [self::UPDATED, self::ADDED],
            };
            foreach ($questions as $field) {
                $fromPlace = $resumes && $field === $resumeField;
                $listed = $this->sectionChanges($baseUrl, $token, $key, $type, $field, $query, $fromPlace ? max(0, $resumeStart) : 0, $fromPlace ? $resumeSeen : [], count($changes));
                if ($listed->isFailure()) {
                    return $listed;
                }
                [$found, $stoppedAt, $last] = $listed->getValue();
                array_push($changes, ...$found);
                if ($stoppedAt !== null) {
                    $next = [$key, $stoppedAt, $last, $field];
                    break;
                }
            }
            if ($next !== null) {
                if ($kept !== null) {
                    $state['section:' . $key] = $kept;
                }
                continue;
            }
            $state['section:' . $key] = $stamps;
        }

        if ($next !== null) {
            $state[self::RESUME_SECTION_STATE] = $next[0];
            $state[self::RESUME_START_STATE] = (string) $next[1];
            if ($next[2] !== []) {
                $state[self::RESUME_SEEN_STATE] = implode(',', $next[2]);
            }
            if ($next[3] === self::ADDED) {
                $state[self::RESUME_FIELD_STATE] = self::ADDED;
            }

            return Result::successWithObject(new ConnectionChangePage($changes, null, $state, false), 'Part of the Plex changes read.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new ConnectionChangePage($changes, null, $state), 'Plex changes read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One section's changes from `$start` on, where the read stopped, which is null once the
     * section's last page was read, and the rating keys of the last items it was given.
     * `$field` is the question, by when Plex updated an item or by when it added one, and the
     * question by `addedAt` leaves out an item Plex updated after the moment, which the question
     * by `updatedAt` names. `$seen` holds the rating keys the part before was given last, which
     * the first page skips, and `$before` counts the changes earlier sections and questions gave.
     *
     * @param self::UPDATED|self::ADDED $field
     * @param list<string> $seen
     * @return Result<array{0: list<ConnectionChange>, 1: int|null, 2: list<string>}>
     */
    private function sectionChanges(string $baseUrl, #[\SensitiveParameter] string $token, string $key, int $type, string $field, ConnectionChangeQuery $query, int $start, array $seen, int $before): Result
    {
        $margin = SettingsRegistry::RECENT_CHANGES_RESUME_MARGIN;
        $changes = [];
        /** @var array<string, true> $taken */
        $taken = [];
        $given = $seen;
        $first = true;
        do {
            if (!$first && !$query->mayReadMore($before + count($changes))) {
                return Result::successWithArray([$changes, $start, array_slice($given, -$margin)], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $first = false;
            // A page that follows another starts a margin earlier, so an item that moved one
            // place earlier because Plex deleted another is still on it.
            $ask = max(0, $start - $margin);
            $page = $this->page($baseUrl, $token, $key, $type, $field, $query->since, $ask, SettingsRegistry::RECENT_CHANGES_PAGE_SIZE + $start - $ask);
            if ($page->isFailure()) {
                return $page;
            }
            $items = $page->getValue()['items'];
            if ($ask > 0 && $given !== [] && !self::holdsOneOf($items, $given)) {
                // None of the items the read was given last is on the page that starts a margin
                // before its place, so Plex deleted at least a margin of items before that place,
                // and the read has lost its place and starts the section again at its first item.
                $ask = 0;
                $given = [];
                $page = $this->page($baseUrl, $token, $key, $type, $field, $query->since, 0, SettingsRegistry::RECENT_CHANGES_PAGE_SIZE);
                if ($page->isFailure()) {
                    return $page;
                }
                $items = $page->getValue()['items'];
            }
            $skip = array_fill_keys($given, true);
            $given = [];
            $fresh = [];
            foreach ($items as $item) {
                $ratingKey = Cast::toString($item['ratingKey'] ?? '');
                if ($ratingKey === '') {
                    continue;
                }
                $given[] = $ratingKey;
                $updatedAt = Cast::toInt($item['updatedAt'] ?? 0);
                if (isset($skip[$ratingKey]) || isset($taken[$ratingKey]) || ($field === self::ADDED && $updatedAt > $query->since)) {
                    continue;
                }
                $taken[$ratingKey] = true;
                $stamp = $updatedAt > 0 ? $updatedAt : Cast::toInt($item['addedAt'] ?? 0);
                $fresh[] = new ConnectionChange($ratingKey . ':' . $stamp, $stamp > 0 ? $stamp : null, self::files($item), titleItemId: self::titleItemId($item, $type, $ratingKey));
            }
            array_push($changes, ...$fresh);
            $query->took($fresh);
            $start = $ask + count($items);
            $query->tell($before + count($changes), 0);
        } while (PlexApiClient::hasMore($page->getValue()['total'], $start, count($items), SettingsRegistry::RECENT_CHANGES_PAGE_SIZE));

        return Result::successWithArray([$changes, null, []], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the section's items whose `$field` is after `$since`.
     *
     * @param self::UPDATED|self::ADDED $field
     * @return Result<array{items: list<array<array-key, mixed>>, total: int|null, offset?: int}>
     */
    private function page(string $baseUrl, #[\SensitiveParameter] string $token, string $key, int $type, string $field, int $since, int $start, int $size): Result
    {
        return $field === self::ADDED
            ? $this->client->getSectionItemsAddedSince($baseUrl, $token, $key, $type, $since, $start, $size)
            : $this->client->getSectionItemsUpdatedSince($baseUrl, $token, $key, $type, $since, $start, $size);
    }

    /**
     * The rating key of the title an item belongs to, which a read by id fetches: a movie's own
     * rating key, an episode's show, its `grandparentRatingKey`, and a track's album, its
     * `parentRatingKey`, which the music read asks for by album, see
     * {@see PlexSyncService::readAlbumsById()}. An episode Plex names no show for and a track it
     * names no album for give none. `$type` is the item type the section was asked for, one of
     * {@see self::LEAF_TYPES}.
     *
     * @param array<array-key, mixed> $item
     */
    private static function titleItemId(array $item, int $type, string $ratingKey): ?string
    {
        $titleKey = match ($type) {
            self::LEAF_TYPES['movie'] => $ratingKey,
            self::LEAF_TYPES['show'] => Cast::toString($item['grandparentRatingKey'] ?? ''),
            self::LEAF_TYPES['artist'] => Cast::toString($item['parentRatingKey'] ?? ''),
            default => '',
        };

        return $titleKey === '' ? null : $titleKey;
    }

    /**
     * The folders of a section, as Plex names them in its `Location` list.
     *
     * @param array<array-key, mixed> $section
     * @return list<string>
     */
    private static function folders(array $section): array
    {
        $folders = [];
        foreach (is_array($section['Location'] ?? null) ? $section['Location'] : [] as $location) {
            $path = is_array($location) ? Cast::toString($location['path'] ?? '') : '';
            if ($path !== '') {
                $folders[] = $path;
            }
        }

        return $folders;
    }

    /**
     * Whether a page holds one of the items with the rating keys `$ratingKeys`.
     *
     * @param list<array<array-key, mixed>> $items
     * @param list<string> $ratingKeys
     */
    private static function holdsOneOf(array $items, array $ratingKeys): bool
    {
        $wanted = array_fill_keys($ratingKeys, true);
        foreach ($items as $item) {
            if (isset($wanted[Cast::toString($item['ratingKey'] ?? '')])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function files(array $item): array
    {
        $files = [];
        foreach (is_array($item['Media'] ?? null) ? $item['Media'] : [] as $media) {
            foreach (is_array($media) && is_array($media['Part'] ?? null) ? $media['Part'] : [] as $part) {
                $file = is_array($part) ? Cast::toString($part['file'] ?? '') : '';
                if ($file !== '') {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_unique($files));
    }
}
