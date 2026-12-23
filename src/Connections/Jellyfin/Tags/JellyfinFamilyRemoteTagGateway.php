<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Tags;

use App\Config\Model\MediaKind;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Jellyfin\Support\JellyfinFamilyItemMapper;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use Override;

/**
 * Jellyfin and Emby tag writes and reads.
 *
 * A `RemoteTagIdentity` key here is the tag's name, which is what
 * `mediaserver_titles.labels_json` stores, and its catalog id is the name too, because Jellyfin
 * gives a tag no id and Emby's id names nothing a write takes. Both servers find a title by a tag
 * without letter case but store on each item the spelling its update sent, so a name is matched
 * without letter case here as it is in the mirror.
 *
 * A tag is written into each item on its own, through the item update that
 * {@see JellyfinFamilyApiClient::updateItemTags()} makes, which reads the item, changes its tags,
 * posts the whole item back, and reads it again. Each item costs three requests, and the answer
 * read back is reported, so a tag the server did not keep is no change. A tag needs nothing
 * created ahead of the write, because the server adds a tag to its catalog when an item carries
 * it. The catalog is one request for the whole server, and it gives the spelling that a tag the
 * server holds already is written in. Membership is not read here, because no route answers it
 * for every tag at once, and the library sync reads each title's tags.
 */
final class JellyfinFamilyRemoteTagGateway implements RemoteTagGateway
{
    /** How many items one read-back request asks for, which the server answers in one page. */
    private const int READ_BACK_IDS = 200;

    public function __construct(
        private readonly JellyfinFamilyApiClient $apiClient,
    ) {}

    #[Override]
    public function types(): array
    {
        return JellyfinFamilySyncService::familyTypes();
    }

    #[Override]
    public function confirmsWrites(): bool
    {
        return true;
    }

    /**
     * Reads which items hold the tag, by their IDs, 200 items a request. A write needs no
     * read-back, because the write reads each item back and its answer carries the item's tags,
     * but the first read of the server after the update reads the items it has not read since.
     * An item missing from the answer is unread, not untagged, so it is left out.
     *
     * @param list<RemoteTagItem> $items
     * @return Result<array<array-key, bool>>
     */
    #[Override]
    public function readBack(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items): Result
    {
        $holds = [];
        $read = $this->readBackTags($target, [$tag], $items, static function (array $answer) use (&$holds, $tag): Result {
            $holds += $answer[$tag->key] ?? [];

            return Result::success();
        });
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($holds, sprintf('Read the tag of %s back.', CountFormatter::withNoun(count($holds), 'item', 'items')), LogLevel::Debug);
    }

    /**
     * Reads each item once by its ID, 200 a request, and answers every tag from the tags the item
     * holds, so reading many tags costs no more requests than reading one. Each request's items
     * are one answer.
     *
     * @param list<RemoteTagIdentity> $tags
     * @param list<RemoteTagItem> $items
     * @param callable(array<array-key, array<array-key, bool>>): Result<mixed> $onAnswer
     * @return Result<null>
     */
    #[Override]
    public function readBackTags(RemoteTagConnection $target, array $tags, array $items, callable $onAnswer): Result
    {
        $user = $this->administrator($target);
        if ($user->isFailure()) {
            return $user;
        }
        $ids = [];
        foreach ($items as $item) {
            $id = trim($item->remoteId);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        $wanted = [];
        foreach ($tags as $tag) {
            $wanted[$tag->key] = UnicodeLower::lower($tag->key);
        }
        foreach (array_chunk(array_map(strval(...), array_keys($ids)), self::READ_BACK_IDS) as $chunk) {
            $read = $this->apiClient->getItemsByIds($target->baseUrl, $target->credential, $chunk, true, $user->getValue());
            if ($read->isFailure()) {
                return $read;
            }
            $answer = [];
            foreach ($read->getValue() as $row) {
                $id = Cast::toString($row['Id'] ?? '');
                if ($id === '' || !isset($ids[$id])) {
                    continue;
                }
                $held = array_flip(array_map(UnicodeLower::lower(...), JellyfinFamilyItemMapper::labels($row)));
                foreach ($wanted as $key => $lower) {
                    $answer[$key][$id] = isset($held[$lower]);
                }
            }
            $taken = $onAnswer($answer);
            if ($taken->isFailure()) {
                return $taken;
            }
        }

        return Result::success(sprintf('Read the tags of %s back.', CountFormatter::withNoun(count($ids), 'item', 'items')), LogLevel::Debug);
    }

    #[Override]
    public function membershipComesFromLibrarySync(): bool
    {
        return true;
    }

    /**
     * The tag a mapping or the title editor names, keyed by the name it was given and labeled
     * with the spelling the server holds already. The title editor names a media server's tag
     * in lowercase, and Jellyfin and Emby store the spelling an update sends, so {@see apply()}
     * writes the label, and a tag the server does not have yet keeps the spelling it was given.
     * The catalog costs one request, which {@see JellyfinFamilyApiClient::getTagNames()} measures.
     *
     * @return Result<RemoteTagIdentity>
     */
    #[Override]
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        $name = trim($remoteKey) !== '' ? trim($remoteKey) : trim($remoteLabel);
        if ($name === '') {
            return Result::invalidArgumentFailure('This mapping names no remote tag.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $user = $this->administrator($target);
        if ($user->isFailure()) {
            return $user;
        }
        $names = $this->apiClient->getTagNames($target->baseUrl, $target->credential, $target->type === 'emby', $user->getValue());
        if ($names->isFailure()) {
            return $names;
        }
        $spelling = $name;
        foreach ($names->getValue() as $held) {
            if (mb_strtolower($held) === mb_strtolower($name)) {
                $spelling = $held;
                break;
            }
        }

        return Result::successWithObject(new RemoteTagIdentity($name, $spelling), 'Tag resolved.', LogLevel::Debug);
    }

    /**
     * @param list<RemoteTagItem> $items
     * @return Result<RemoteTagApplyOutcome>
     */
    #[Override]
    public function apply(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items, RemoteTagOperation $operation): Result
    {
        $user = $this->administrator($target);
        if ($user->isFailure()) {
            return $user;
        }
        $userId = $user->getValue();
        $emby = $target->type === 'emby';
        $wanted = mb_strtolower($tag->key);
        $spelling = mb_strtolower($tag->label) === $wanted ? $tag->label : $tag->key;

        $accepted = [];
        $reported = [];
        $reverted = [];
        $errors = [];
        $unanswered = true;
        $unaddressable = 0;
        foreach ($items as $item) {
            $remoteId = trim($item->remoteId);
            if ($remoteId === '' || !self::takesTags($item->libraryType)) {
                $unaddressable++;
                continue;
            }
            $written = $this->apiClient->updateItemTags($target->baseUrl, $target->credential, $emby, $userId, $remoteId, $spelling, $operation === RemoteTagOperation::Add);
            if ($written->isFailure()) {
                $errors[] = $written->getMessage();
                $unanswered = $unanswered && ConnectionFailure::saysItGaveNothing($written);
                continue;
            }
            // The tags as the server holds them, with the pushed tag in the mapping's spelling.
            $held = array_map(static fn(string $name): string => mb_strtolower($name) === $wanted ? $tag->key : $name, $written->getValue());
            $accepted[] = $item->mediaTitleId;
            $reported[] = new RemoteTagItemState($item->mediaTitleId, $remoteId, $held);
            if (in_array($tag->key, $held, true) !== ($operation === RemoteTagOperation::Add)) {
                $reverted[] = $item->mediaTitleId;
            }
        }
        if ($unaddressable > 0) {
            $errors[] = sprintf('%s got no tag, because Tabularr sends a tag only to a movie, a series, or an album with an item ID.', CountFormatter::withNoun($unaddressable, 'title', 'titles'));
        }
        $message = sprintf('%s the tag on %s.', $operation === RemoteTagOperation::Add ? 'Added' : 'Removed', CountFormatter::withNoun(count($accepted), 'item', 'items'));
        $outcome = new RemoteTagApplyOutcome($accepted, $errors === [] ? null : implode(' ', $errors), $reported, $reverted, unanswered: $errors !== [] && $unaddressable === 0 && $unanswered);

        return $errors === []
            ? Result::successWithObject($outcome, $message, LogLevel::Debug)
            : Result::successWithObject($outcome, implode(' ', $errors), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server's tag catalog in one request, with no membership. Membership comes from
     * `mediaserver_titles.labels_json`, which the library sync writes from each title's tags.
     *
     * @return Result<RemoteTagSnapshot>
     */
    #[Override]
    public function readSnapshot(RemoteTagConnection $target): Result
    {
        $user = $this->administrator($target);
        if ($user->isFailure()) {
            return $user;
        }
        $names = $this->apiClient->getTagNames($target->baseUrl, $target->credential, $target->type === 'emby', $user->getValue());
        if ($names->isFailure()) {
            return $names;
        }
        $catalog = array_map(static fn(string $name): RemoteTagIdentity => new RemoteTagIdentity($name, $name), $names->getValue());

        return Result::successWithObject(
            new RemoteTagSnapshot($catalog, [], false),
            sprintf('%s read from %s.', CountFormatter::withNoun(count($catalog), 'tag', 'tags'), LogText::name($target->name)),
            LogLevel::Debug,
        );
    }

    /**
     * The administrator whose view the reads and writes take, because Emby reads an item whole
     * only for a user, and a user's view of a library holds every title only for an administrator.
     *
     * @return Result<string>
     */
    private function administrator(RemoteTagConnection $target): Result
    {
        if ($target->baseUrl === '' || $target->credential === '') {
            return Result::commandFailure('No usable address or API key for ' . LogText::name($target->name) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $user = $this->apiClient->getAdministratorUserId($target->baseUrl, $target->credential);
        if ($user->isFailure()) {
            return $user;
        }
        $userId = $user->getValue();

        return $userId === null
            ? Result::commandFailure(LogText::name($target->name) . ' has no administrator that is turned on, so Tabularr cannot read or change its tags.')
                ->withCategory(LogCategory::forClass(self::class))
            : Result::successWithString($userId, 'Administrator read.', LogLevel::Debug);
    }

    /**
     * Whether a title row's `library_type` names a kind Tabularr sends tags to, which is a movie,
     * a series, or a music album, as {@see \App\Library\TitleTags\Remote\TitleTagMappingScopeSql::takesLabels()}
     * reaches. A music title here is an album, so its tag goes on the MusicAlbum item and never on
     * its artist.
     */
    private static function takesTags(?string $libraryType): bool
    {
        return MediaKind::fromTitleKind(strtolower((string) $libraryType)) !== null;
    }
}
