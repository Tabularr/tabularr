<?php

declare(strict_types=1);

namespace App\Connections\Plex\Tags;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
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
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use Override;

/**
 * Plex label writes and reads.
 *
 * A `RemoteTagIdentity` key here is the label name, which is what
 * `mediaserver_titles.labels_json` stores; `catalogId` is the numeric label key
 * `mediaserver_labels` holds. Plex keeps labels server-wide and cannot rename one, so a
 * label's name and its key never part. The catalog is one request for the whole server.
 * Membership is not read here, because Plex answers it one label and one section per request.
 */
final class PlexRemoteTagGateway implements RemoteTagGateway
{
    public function __construct(
        private readonly PlexApiClient $plexApiClient,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function membershipComesFromLibrarySync(): bool
    {
        return true;
    }

    /** Plex answers a label edit with no state, and answers 200 to one it did nothing with, so a write is read back. */
    #[Override]
    public function confirmsWrites(): bool
    {
        return false;
    }

    /**
     * Reads back which items hold the label: the label catalog for the label's key, then one label
     * query for each library section and type the items are in, which lists every item holding it.
     * An item of a section that is listed holds the label and one that is not lacks it. A label
     * the catalog does not hold is on no item. A section whose query fails is left out, so its
     * items stay unread.
     *
     * @param list<RemoteTagItem> $items
     * @return Result<array<array-key, bool>>
     */
    #[Override]
    public function readBack(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items): Result
    {
        $holds = [];
        $read = $this->readBackTags($target, [$tag], $items, static function (array $answer) use (&$holds, $tag): Result {
            $holds = $answer[$tag->key] ?? [];

            return Result::success();
        });
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($holds, sprintf('%s read back.', CountFormatter::withNoun(count($holds), 'item', 'items')), LogLevel::Debug);
    }

    /**
     * Reads the label catalog once, then for each tag one label query for each library section and
     * type the items are in, and each tag of all the items is one answer. A tag of digits that numbers a label in the catalog is that label,
     * which is how a link made before the catalog listed its label can be keyed, and any other tag
     * is found by its name. A section whose query fails is left out of that tag's answer, and only
     * when no query of any tag answered is the read a failure.
     *
     * @param list<RemoteTagIdentity> $tags
     * @param list<RemoteTagItem> $items
     * @param callable(array<array-key, array<array-key, bool>>): Result<mixed> $onAnswer
     * @return Result<null>
     */
    #[Override]
    public function readBackTags(RemoteTagConnection $target, array $tags, array $items, callable $onAnswer): Result
    {
        if ($target->baseUrl === '' || $target->credential === '') {
            return Result::commandFailure('No usable address or token for ' . LogText::name($target->name) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $catalog = $this->plexApiClient->getLabelCatalog($target->baseUrl, $target->credential);
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $byName = [];
        $byNumber = [];
        foreach ($catalog->getValue() as $label) {
            $byName[UnicodeLower::lower($label['title'])] ??= $label['key'];
            $byNumber[$label['key']] = $label['key'];
        }

        $groups = self::sectionKeys($items);
        $answered = false;
        $errors = [];
        foreach ($tags as $tag) {
            $labelKey = ctype_digit($tag->key) && isset($byNumber[$tag->key])
                ? $byNumber[$tag->key]
                : $byName[UnicodeLower::lower($tag->key)] ?? $byNumber[$tag->key] ?? null;
            $read = $this->readOneLabel($target, $labelKey, $groups);
            $answered = $answered || $read['answered'];
            foreach ($read['errors'] as $error) {
                $errors[$error] = true;
            }
            if ($read['holds'] === []) {
                continue;
            }
            $taken = $onAnswer([$tag->key => $read['holds']]);
            if ($taken->isFailure()) {
                return $taken;
            }
        }
        if (!$answered && $errors !== []) {
            return Result::runtimeFailure(implode(' ', array_keys($errors)), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success(sprintf('%s read back.', CountFormatter::withNoun(count($tags), 'label', 'labels')), LogLevel::Debug);
    }

    /**
     * The rating keys of the items in each library section and of each type, without an item that
     * names no section, type, or rating key.
     *
     * @param list<RemoteTagItem> $items
     * @return list<array{section: string, type: int, keys: list<string>}>
     */
    private static function sectionKeys(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            $type = self::sectionType($item->libraryType);
            $section = trim((string) $item->libraryId);
            $ratingKey = trim($item->remoteId);
            if ($type === null || $section === '' || $ratingKey === '') {
                continue;
            }
            $groups[$section . '|' . $type] ??= ['section' => $section, 'type' => $type, 'keys' => []];
            $groups[$section . '|' . $type]['keys'][] = $ratingKey;
        }

        return array_values($groups);
    }

    /**
     * Which items hold one label, by one label query for each section and type the items are in.
     *
     * @param list<array{section: string, type: int, keys: list<string>}> $groups
     * @return array{holds: array<array-key, bool>, answered: bool, errors: list<string>}
     */
    private function readOneLabel(RemoteTagConnection $target, ?string $labelKey, array $groups): array
    {
        $holds = [];
        $errors = [];
        $answered = false;
        foreach ($groups as $group) {
            $keys = $group['keys'];
            if ($labelKey === null) {
                foreach ($keys as $key) {
                    $holds[$key] = false;
                }
                $answered = true;
                continue;
            }
            $listed = $this->plexApiClient->getSectionKeysWithLabel($target->baseUrl, $target->credential, $group['section'], $group['type'], $labelKey);
            if ($listed->isFailure()) {
                $errors[] = $listed->getMessage();
                continue;
            }
            $answered = true;
            $holding = array_flip($listed->getValue());
            foreach ($keys as $key) {
                $holds[$key] = isset($holding[$key]);
            }
        }

        return ['holds' => $holds, 'answered' => $answered, 'errors' => $errors];
    }

    /** @return Result<RemoteTagIdentity> */
    #[Override]
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        // Plex creates a label the moment an item carries it, so there is nothing to
        // create ahead of the write.
        $name = trim($remoteKey) !== '' ? trim($remoteKey) : trim($remoteLabel);
        if ($name === '') {
            return Result::invalidArgumentFailure('This mapping names no remote label.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            new RemoteTagIdentity($name, $name),
            'Plex label resolved.',
            LogLevel::Debug,
        );
    }

    /**
     * @param list<RemoteTagItem> $items
     * @return Result<RemoteTagApplyOutcome>
     */
    #[Override]
    public function apply(
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        array $items,
        RemoteTagOperation $operation,
    ): Result {
        $baseUrl = $target->baseUrl;
        $token = $target->credential;
        if ($baseUrl === '' || $token === '') {
            return Result::commandFailure(
                'No usable address or token for ' . LogText::name($target->name) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Grouped by section and type because both travel in the request, and a batch
        // edit whose type or section does not match its ids answers 200 having done
        // nothing.
        $groups = [];
        $unaddressable = 0;
        foreach ($items as $item) {
            $type = self::sectionType($item->libraryType);
            $section = trim((string) $item->libraryId);
            $ratingKey = trim($item->remoteId);
            if ($type === null || $section === '' || $ratingKey === '') {
                $unaddressable++;
                continue;
            }
            $groups[$section . '|' . $type]['section'] = $section;
            $groups[$section . '|' . $type]['type'] = $type;
            $groups[$section . '|' . $type]['keys'][$ratingKey] = $item->mediaTitleId;
        }

        $accepted = [];
        $errors = [];
        $unanswered = true;
        foreach ($groups as $group) {
            /** @var array<string, int> $keys */
            $keys = $group['keys'];
            foreach (array_chunk($keys, SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE, true) as $chunk) {
                $edit = $this->plexApiClient->editSectionLabel(
                    $baseUrl,
                    $token,
                    Cast::toString($group['section']),
                    Cast::toInt($group['type']),
                    array_map('strval', array_keys($chunk)),
                    $tag->key,
                    $operation === RemoteTagOperation::Remove,
                );
                if ($edit->isSuccess()) {
                    foreach ($chunk as $mediaTitleId) {
                        $accepted[] = $mediaTitleId;
                    }
                    continue;
                }
                $errors[] = $edit->getMessage();
                $unanswered = $unanswered && ConnectionFailure::saysItGaveNothing($edit);
            }
        }

        if ($unaddressable > 0) {
            $errors[] = CountFormatter::withNoun($unaddressable, 'title', 'titles') . ($unaddressable === 1 ? ' carries' : ' carry') . ' no Plex section, type, or rating key.';
        }
        if ($errors === []) {
            return Result::successWithObject(
                RemoteTagApplyOutcome::allAccepted($accepted),
                sprintf(
                    '%s the label on %s.',
                    $operation === RemoteTagOperation::Add ? 'Added' : 'Removed',
                    CountFormatter::withNoun(count($accepted), 'item', 'items'),
                ),
                LogLevel::Debug,
            );
        }

        $error = implode(' ', $errors);

        return Result::successWithObject(
            new RemoteTagApplyOutcome($accepted, $error, unanswered: $unaddressable === 0 && $unanswered),
            $error,
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server's label catalog in one request, with no membership.
     *
     * Membership comes from `mediaserver_titles.labels_json`, which the Plex sync writes from
     * each title's full metadata, because Plex answers it one label and one section per
     * request.
     *
     * @return Result<RemoteTagSnapshot>
     */
    #[Override]
    public function readSnapshot(RemoteTagConnection $target): Result
    {
        $baseUrl = $target->baseUrl;
        $token = $target->credential;
        if ($baseUrl === '' || $token === '') {
            return Result::commandFailure(
                'No usable address or token for ' . LogText::name($target->name) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $labels = $this->plexApiClient->getLabelCatalog($baseUrl, $token);
        if ($labels->isFailure()) {
            return $labels;
        }

        $catalog = [];
        foreach ($labels->getValue() as $label) {
            $catalog[] = new RemoteTagIdentity($label['title'], $label['title'], $label['key']);
        }

        return Result::successWithObject(
            new RemoteTagSnapshot($catalog, [], false),
            sprintf('%s read from %s.', CountFormatter::withNoun(count($catalog), 'Plex label', 'Plex labels'), LogText::name($target->name)),
            LogLevel::Debug,
        );
    }

    /**
     * The Plex `type` integer a batch edit sends for a title row's `library_type`, or null
     * when the row names no kind.
     *
     * A music title here is an album, so its label goes on the album, type 9, and never on its
     * artist. A batch edit sent with the wrong type answers 200 and changes nothing, so an
     * unrecognized `library_type` is a refusal rather than a guess.
     */
    private static function sectionType(?string $libraryType): ?int
    {
        return match (MediaKind::fromTitleKind(strtolower((string) $libraryType))) {
            MediaKind::Movie  => 1,
            MediaKind::Series => 2,
            MediaKind::Music  => 9,
            null => null,
        };
    }
}
