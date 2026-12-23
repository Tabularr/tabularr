<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Tags;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagRole;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use Override;

/**
 * Sonarr, Radarr and Lidarr tag writes and reads.
 *
 * A `RemoteTagIdentity` key here is the numeric tag id as a string, which is what
 * `mediamanager_titles.tags_json` stores. Membership comes from `GET /tag/detail` in one
 * request, so a snapshot is always complete and the refresher rewrites the whole
 * column from it. An answer that lists a tag without its items is not a snapshot and fails. The same rows name the settings that use each tag, and `GET /autotagging`
 * adds the rules.
 *
 * A copy writes nothing. A title whose item id another title also keeps is sent only when the
 * service holds the item at its own folder, because a tag on the item reaches every release
 * profile, indexer and delay profile tied to it, for the other folder too.
 *
 * An item id is sent only while it still names the title. An app whose database was restored or
 * rebuilt gives its ids to other titles, and the stored rows name the earlier ones until the
 * next sync reads the app again, so every id is read first and held against the id the title
 * has at its provider. Such a push stays owed, and goes once the rows are read again.
 */
final class ServarrRemoteTagGateway implements RemoteTagGateway
{
    /**
     * The `/tag/detail` fields that list the settings using a tag. Sonarr, Lidarr and Radarr 3
     * call release profiles `restrictionIds`, and Radarr 6 calls them `releaseProfileIds`.
     */
    private const array ROLE_FIELDS = [
        'autoTagIds' => RemoteTagRole::AutoTagRule,
        'restrictionIds' => RemoteTagRole::ReleaseProfile,
        'releaseProfileIds' => RemoteTagRole::ReleaseProfile,
        'delayProfileIds' => RemoteTagRole::DelayProfile,
        'indexerIds' => RemoteTagRole::Indexer,
        'downloadClientIds' => RemoteTagRole::DownloadClient,
        'notificationIds' => RemoteTagRole::Notification,
        'importListIds' => RemoteTagRole::ImportList,
    ];

    public function __construct(
        private readonly ServarrConnectionContextFactory $contextFactory,
        private readonly ServarrTagClient $tagClient,
        private readonly ServarrTitleHolder $holder,
        private readonly ServarrItemClient $items,
        private readonly ServarrFetchFailureTracker $failures,
    ) {}

    #[Override]
    public function types(): array
    {
        return array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, ServarrModule::descriptors());
    }

    #[Override]
    public function confirmsWrites(): bool
    {
        return true;
    }

    /**
     * Sonarr, Radarr, and Lidarr answer an edit with each item’s tags, which confirms it. No read-back is needed.
     *
     * @param list<RemoteTagItem> $items
     * @return Result<array<array-key, bool>>
     */
    #[Override]
    public function readBack(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items): Result
    {
        return Result::invalidArgumentFailure('The answer to the write confirms it, so nothing is read back.', LogLevel::Debug);
    }

    /**
     * @param list<RemoteTagIdentity> $tags
     * @param list<RemoteTagItem> $items
     * @param callable(array<array-key, array<array-key, bool>>): Result<mixed> $onAnswer
     * @return Result<null>
     */
    #[Override]
    public function readBackTags(RemoteTagConnection $target, array $tags, array $items, callable $onAnswer): Result
    {
        return Result::invalidArgumentFailure('The answer to the write confirms it, so nothing is read back.', LogLevel::Debug);
    }

    #[Override]
    public function membershipComesFromLibrarySync(): bool
    {
        return false;
    }

    /** @return Result<RemoteTagIdentity> */
    #[Override]
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        $context = $this->contextFor($target);
        if ($context === null) {
            return $this->unreachable($target);
        }
        $before = $this->failures->kindsOf($context);
        $found = $this->resolveRemoteTag($context, $target, $remoteKey, $remoteLabel);

        return $found->isFailure() && ConnectionFailure::of($found) === null && $this->failures->onlyNothingSince($context, $before)
            ? $found->withFailureReason(ConnectionFailure::NoAnswer)
            : $found;
    }

    /** @return Result<RemoteTagIdentity> */
    private function resolveRemoteTag(ServarrContext $context, RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        // A mapping's remote key is normally the id the satellite already holds. Only a
        // key typed by hand, or carried in from an installation whose ids differ, is a
        // label that has to be resolved and possibly created.
        $numeric = trim($remoteKey);
        if ($numeric !== '' && ctype_digit($numeric)) {
            $id = (int) $numeric;
            $unreadable = false;
            $label = $remoteLabel === ''
                ? $this->labelForId($context, $id, $unreadable)
                : $this->freshLabelForId($context, $id, $unreadable);
            if ($unreadable) {
                return $this->tagListUnread($target);
            }
            // The bulk editor stores a tag id that does not exist and answers 202, so a
            // mapping whose id was deleted remotely would write a dangling id onto every
            // title it reaches. The mapping row already shows "Remote tag missing"; the
            // push refuses rather than acting on it.
            if ($label === null) {
                return Result::commandFailure(sprintf(
                    'Tag %d no longer exists on %s. Point the mapping at a tag that does.',
                    $id,
                    LogText::name($target->name),
                ))->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithObject(
                new RemoteTagIdentity($numeric, $label),
                'Remote tag resolved by ID.',
                LogLevel::Debug,
            );
        }

        $label = trim($remoteKey) !== '' ? trim($remoteKey) : trim($remoteLabel);
        if ($label === '') {
            return Result::invalidArgumentFailure('This mapping names no remote tag.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $unreadable = false;
        $existing = $this->idForLabel($context, $label, $unreadable);
        if ($unreadable) {
            return $this->tagListUnread($target);
        }
        if ($existing !== null) {
            return Result::successWithObject(
                new RemoteTagIdentity((string) $existing, $label),
                'Remote tag resolved by label.',
                LogLevel::Debug,
            );
        }

        $created = $this->tagClient->createTag($context, $label);
        if ($created->isFailure()) {
            return $created;
        }

        // The remote lowercases the label it stored, so report what it holds rather
        // than what was asked for.
        $storedLabel = $this->labelForId($context, $created->getValue()) ?? mb_strtolower($label);

        return Result::successWithObject(
            new RemoteTagIdentity((string) $created->getValue(), $storedLabel),
            'Created tag "' . LogText::name($storedLabel) . '" in ' . LogText::name($target->name) . '.',
            LogLevel::Info,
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
        $context = $this->contextFor($target);
        if ($context === null) {
            return $this->unreachable($target);
        }
        if ($items === []) {
            return Result::successWithObject(
                RemoteTagApplyOutcome::allAccepted([]),
                'Nothing to push.',
                LogLevel::Debug,
            );
        }

        $tagId = (int) $tag->key;
        if ($tagId < 1) {
            return Result::invalidArgumentFailure('A Servarr tag is addressed by its numeric ID.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $before = $this->failures->kindsOf($context);
        $heldElsewhere = [];
        $unread = null;
        if (!$context->isLidarr()) {
            $items = $this->withoutCopies($context, $items, $heldElsewhere, $unread);
        }
        $items = $this->withoutOtherTitles($context, $target, $items, $unread);

        $byRemoteId = [];
        foreach ($items as $item) {
            $remoteId = (int) $item->remoteId;
            if ($remoteId > 0) {
                $byRemoteId[$remoteId][$item->mediaTitleId] = $item->mediaTitleId;
            }
        }
        $byRemoteId = array_map(array_values(...), $byRemoteId);
        if ($byRemoteId === []) {
            return Result::successWithObject(
                new RemoteTagApplyOutcome([], $unread, [], [], $heldElsewhere, $unread !== null && $this->failures->onlyNothingSince($context, $before)),
                $unread ?? 'No remote IDs to push to.',
                $unread === null ? LogLevel::Debug : LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $applied = $this->tagClient->applyTag(
            $context,
            $tagId,
            array_keys($byRemoteId),
            $operation->value,
        );
        if ($applied->isSuccess()) {
            $sent = $this->accepted($target, $tag, $operation, $byRemoteId, $applied->getValue(), null, $applied->getMessage(), LogLevel::Debug);
        } else {
            // One unknown item id fails the whole request with a 500 and applies nothing,
            // so a refused chunk is retried one id at a time. That turns a stale
            // remote id into one stuck owed push row instead of a whole chunk.
            $sent = $this->applyOneByOne($context, $target, $tag, $byRemoteId, $operation, $applied->getMessage());
        }

        $sent = self::withCopies($sent, $heldElsewhere, $unread);
        $outcome = $sent->isSuccess() ? $sent->getValue() : null;

        return $outcome?->error !== null && $this->failures->onlyNothingSince($context, $before)
            ? Result::successWithObject($outcome->withoutAnswer(), $sent->getMessage(), $sent->getLogLevel())->withCategory(LogCategory::forClass(self::class))
            : $sent;
    }

    /**
     * The items to send, without the copies whose item the service holds at another folder.
     *
     * An item another title also keeps is read, once per item id, and so is the item of a title
     * that has no id of its provider to be told by. A copy lands in
     * `$heldElsewhere` with the reason. A read that goes unanswered keeps its titles out of the
     * request and names them in `$unread`, so their rows stay owed. An item the service no
     * longer holds is sent as before, and the refused chunk path reports it.
     *
     * @param list<RemoteTagItem> $items
     * @param array<int, string> $heldElsewhere
     * @return list<RemoteTagItem>
     */
    private function withoutCopies(ServarrContext $context, array $items, array &$heldElsewhere, ?string &$unread): array
    {
        $paths = [];
        foreach ($items as $item) {
            if (($item->sharesRemoteItem || $item->externalId === null) && $item->titlePath !== null && (int) $item->remoteId > 0) {
                $paths[(int) $item->remoteId][$item->mediaTitleId] = $item->titlePath;
            }
        }

        $unsent = [];
        $errors = [];
        foreach ($paths as $remoteId => $titlePaths) {
            $where = $this->holder->whereHeld($context, $remoteId, $titlePaths);
            if ($where->isFailure()) {
                $errors[] = $where->getMessage();
                $unsent += $titlePaths;
                continue;
            }
            if (!$where->isSuccess()) {
                continue;
            }
            foreach ($where->getValue() as $mediaTitleId => $reason) {
                if ($reason !== null) {
                    $heldElsewhere[$mediaTitleId] = $reason;
                    $unsent[$mediaTitleId] = true;
                }
            }
        }
        if ($errors !== []) {
            $unread = implode(' ', $errors);
        }

        return array_values(array_filter($items, static fn(RemoteTagItem $item): bool => !isset($unsent[$item->mediaTitleId])));
    }

    /**
     * The items whose id still names their title, by the id the title has at its provider.
     *
     * Every id is read once. An id that answers with another provider id names another title
     * now, one the app no longer holds names none, and one that went unanswered is unknown. None
     * of them is sent, and each is said in `$unread`, so its row stays owed.
     *
     * @param list<RemoteTagItem> $items
     * @return list<RemoteTagItem>
     */
    private function withoutOtherTitles(ServarrContext $context, RemoteTagConnection $target, array $items, ?string &$unread): array
    {
        $expected = [];
        foreach ($items as $item) {
            $remoteId = (int) $item->remoteId;
            if ($remoteId > 0 && $item->externalId !== null) {
                $expected[$remoteId][$item->mediaTitleId] = strtolower($item->externalId);
            }
        }
        if ($expected === []) {
            return $items;
        }

        $field = $context->isLidarr() ? 'foreignArtistId' : $context->getMeta()->externalIdField;
        $read = $this->items->readItems($context, array_keys($expected));
        $unsent = [];
        $others = [];
        $gone = [];
        $silent = 0;
        foreach ($expected as $remoteId => $titles) {
            $record = $read[$remoteId] ?? null;
            if ($record === null) {
                $silent++;
                $unsent += $titles;
                continue;
            }
            if ($record === false) {
                $gone[] = $remoteId;
                $unsent += $titles;
                continue;
            }
            $held = strtolower(Cast::toString($record[$field] ?? ''));
            foreach ($titles as $mediaTitleId => $externalId) {
                if ($held !== $externalId) {
                    $others[$remoteId] = $remoteId;
                    $unsent[$mediaTitleId] = $externalId;
                }
            }
        }
        if ($unsent === []) {
            return $items;
        }

        $label = $context->getEntityLabel();
        $labels = str_ends_with($label, 's') ? $label : $label . 's';
        $says = $unread === null ? [] : [$unread];
        if ($silent > 0) {
            $says[] = sprintf('%s did not answer %s of the %s the tag goes to.', $target->name, CountFormatter::format($silent), $labels);
        }
        foreach (array_slice($gone, 0, 3) as $remoteId) {
            $says[] = sprintf('%s no longer holds %s %d.', $target->name, $label, $remoteId);
        }
        if (count($others) === 1) {
            $says[] = sprintf(
                NameMark::fromStars('%s holds another %s under ID %d than the one %s read there, so the tag was not sent to it. Run *Scan & Update* to read %s again.'),
                $target->name,
                $label,
                array_key_first($others),
                AppVersion::NAME,
                $target->name,
            );
        } elseif ($others !== []) {
            $says[] = sprintf(
                NameMark::fromStars('%s holds other %s under %s of the IDs %s read there, so the tag was not sent to them. Run *Scan & Update* to read %s again.'),
                $target->name,
                $labels,
                CountFormatter::format(count($others)),
                AppVersion::NAME,
                $target->name,
            );
        }
        $unread = implode(' ', $says);

        return array_values(array_filter($items, static fn(RemoteTagItem $item): bool => !isset($unsent[$item->mediaTitleId])));
    }

    /**
     * The outcome with the copies that were not sent and the reads that went unanswered.
     *
     * @param Result<RemoteTagApplyOutcome> $sent
     * @param array<int, string> $heldElsewhere
     * @return Result<RemoteTagApplyOutcome>
     */
    private static function withCopies(Result $sent, array $heldElsewhere, ?string $unread): Result
    {
        if (($heldElsewhere === [] && $unread === null) || !$sent->isSuccess()) {
            return $sent;
        }
        $outcome = $sent->getValue();
        $error = $outcome->error === null ? $unread : trim($outcome->error . ' ' . ($unread ?? ''));

        return Result::successWithObject(
            new RemoteTagApplyOutcome($outcome->acceptedTitleIds, $error, $outcome->reported, $outcome->revertedTitleIds, $heldElsewhere),
            $sent->getMessage(),
            $sent->getLogLevel(),
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<RemoteTagSnapshot> */
    #[Override]
    public function readSnapshot(RemoteTagConnection $target): Result
    {
        $context = $this->contextFor($target);
        if ($context === null) {
            return $this->unreachable($target);
        }

        $detail = $this->tagClient->getTagDetail($context);
        if ($detail->isFailure()) {
            return $detail;
        }

        $membershipKey = $context->getMeta()->endpoint . 'Ids';
        $catalog = [];
        $membership = [];
        $roles = [];
        foreach ($detail->getValue() as $row) {
            $id = Cast::toInt($row['id'] ?? 0);
            $label = trim(Cast::toString($row['label'] ?? ''));
            if ($id < 1 || $label === '') {
                continue;
            }
            $key = (string) $id;
            $catalog[] = new RemoteTagIdentity($key, $label);

            // A tag listed without its items says nothing about them. Read as a tag no item
            // carries, it would take the tag off every title here that has it from the app, so
            // the whole answer is left unread and the stored tags stay as they were.
            $raw = $row[$membershipKey] ?? null;
            if (!is_array($raw)) {
                $label = $context->getEntityLabel();

                return Result::commandFailure(sprintf(
                    '%s answered its tag list without the %s that carry the tag “%s”, so %s left what it knew of its tags as it was.',
                    LogText::name($target->name),
                    str_ends_with($label, 's') ? LogText::name($label) : LogText::name($label) . 's',
                    Cast::toString($row['label'] ?? ''),
                    AppVersion::NAME,
                ))->withCategory(LogCategory::forClass(self::class));
            }
            /** @var list<string> $ids */
            $ids = [];
            foreach ($raw as $itemId) {
                $ids[] = (string) Cast::toInt($itemId);
            }
            $membership[$key] = $ids;
            $roles[$key] = self::rolesOf($row);
        }
        $rules = $this->rules($context);
        $namedRoles = $this->nameRoles($context, $roles);

        return Result::successWithObject(
            new RemoteTagSnapshot($catalog, $membership, true, $namedRoles, $rules),
            sprintf(
                '%s and %s read from %s.',
                CountFormatter::withNoun(count($catalog), 'remote tag', 'remote tags'),
                $rules === null ? 'no auto tagging rules' : CountFormatter::withNoun(count($rules), 'auto tagging rule', 'auto tagging rules'),
                LogText::name($target->name),
            ),
            LogLevel::Debug,
        );
    }

    /**
     * The ids of each kind of setting that uses one tag, in `RemoteTagRole` case order with
     * ids ascending, so an unchanged app encodes to the stored JSON byte for byte. A field an
     * older app version lacks contributes nothing.
     *
     * @param array<string, mixed> $row one `/tag/detail` row
     * @return array<string, list<int>>
     */
    private static function rolesOf(array $row): array
    {
        $ids = [];
        foreach (self::ROLE_FIELDS as $field => $role) {
            foreach (Cast::toUniquePositiveIntList($row[$field] ?? null) as $id) {
                $ids[$role->value][$id] = $id;
            }
        }

        $roles = [];
        foreach (RemoteTagRole::cases() as $role) {
            if (isset($ids[$role->value])) {
                $roles[$role->value] = self::ascending($ids[$role->value]);
            }
        }

        return $roles;
    }

    /**
     * Names each setting in `$roles`, reading each role's list once and only when a tag uses
     * it. Auto tagging rules and delay profiles are not read: rules keep their names in their
     * own table, and delay profiles have none.
     *
     * @param array<array-key, array<string, list<int>>> $roles
     * @return array<array-key, array<string, list<array{id: int, name: string}>>>
     */
    private function nameRoles(ServarrContext $context, array $roles): array
    {
        $names = [];
        foreach (RemoteTagRole::cases() as $role) {
            if ($role === RemoteTagRole::AutoTagRule || $role === RemoteTagRole::DelayProfile) {
                continue;
            }
            foreach ($roles as $tagRoles) {
                if (($tagRoles[$role->value] ?? []) !== []) {
                    $names[$role->value] = $this->tagClient->getTagRoleNames($context, $role);
                    break;
                }
            }
        }

        $named = [];
        foreach ($roles as $tagKey => $tagRoles) {
            $named[$tagKey] = [];
            foreach ($tagRoles as $role => $ids) {
                $named[$tagKey][$role] = array_map(
                    static fn(int $id): array => ['id' => $id, 'name' => $names[$role][$id] ?? ''],
                    $ids,
                );
            }
        }

        return $named;
    }

    /**
     * Every auto tagging rule, or null when the app could not be read, which the client logged.
     *
     * @return list<RemoteAutoTagRule>|null
     */
    private function rules(ServarrContext $context): ?array
    {
        $read = $this->tagClient->getAutoTaggingRules($context);
        if ($read->isFailure()) {
            return null;
        }

        $rules = [];
        foreach ($read->getValue() as $row) {
            $id = Cast::toInt($row['id'] ?? 0);
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($id < 1 || $name === '') {
                continue;
            }
            $rules[] = new RemoteAutoTagRule(
                $id,
                $name,
                Cast::toBool($row['removeTagsAutomatically'] ?? false),
                self::ascending(Cast::toUniquePositiveIntList($row['tags'] ?? null)),
            );
        }

        return $rules;
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private static function ascending(array $ids): array
    {
        $list = array_values($ids);
        sort($list);

        return $list;
    }

    /**
     * Retries a refused chunk one id at a time and reports which titles landed.
     *
     * @param array<int, list<int>> $byRemoteId remote id to the media_title_ids it covers
     * @return Result<RemoteTagApplyOutcome>
     */
    private function applyOneByOne(
        ServarrContext $context,
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        array $byRemoteId,
        RemoteTagOperation $operation,
        string $chunkError,
    ): Result {
        $landed = [];
        $answered = [];
        $refused = 0;
        foreach ($byRemoteId as $remoteId => $mediaTitleIds) {
            $one = $this->tagClient->applyTag($context, (int) $tag->key, [$remoteId], $operation->value);
            if ($one->isSuccess()) {
                $landed[$remoteId] = $mediaTitleIds;
                $answered += $one->getValue();
                continue;
            }
            $refused++;
        }

        if ($refused === 0) {
            return $this->accepted($target, $tag, $operation, $landed, $answered, null, 'Pushed one item at a time after a refused chunk.', LogLevel::Verbose);
        }

        $error = sprintf(
            '%d of %s %s refused. %s',
            $refused,
            CountFormatter::withNoun(count($byRemoteId), 'item', 'items'),
            $refused === 1 ? 'was' : 'were',
            $chunkError,
        );

        return $this->accepted($target, $tag, $operation, $landed, $answered, $error, $error, LogLevel::Warning);
    }

    /**
     * The outcome for the items a request landed on, with the state the editor answered.
     *
     * A title is reverted when an answered item of it contradicts the operation. An item the
     * answer leaves out reports nothing, and the request's state stands for it. A title with
     * two remote items is accepted twice, once per satellite row the drain counts. A Lidarr
     * artist reports its state on every title it covers.
     *
     * @param array<int, list<int>> $landed remote id to the media_title_ids it covers
     * @param array<int, list<int>> $answered remote id to the tag ids the editor answered
     * @return Result<RemoteTagApplyOutcome>
     */
    private function accepted(
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        RemoteTagOperation $operation,
        array $landed,
        array $answered,
        ?string $error,
        string $message,
        LogLevel $level,
    ): Result {
        $accepted = [];
        $reported = [];
        $reverted = [];
        foreach ($landed as $remoteId => $mediaTitleIds) {
            $accepted = [...$accepted, ...$mediaTitleIds];
            if (!isset($answered[$remoteId])) {
                continue;
            }
            foreach ($mediaTitleIds as $mediaTitleId) {
                $state = new RemoteTagItemState(
                    $mediaTitleId,
                    (string) $remoteId,
                    array_map(strval(...), $answered[$remoteId]),
                );
                $reported[] = $state;
                if ($state->carries($tag->key) !== ($operation === RemoteTagOperation::Add)) {
                    $reverted[$mediaTitleId] = $mediaTitleId;
                }
            }
        }

        $outcome = new RemoteTagApplyOutcome($accepted, $error, $reported, array_values($reverted));
        if ($error !== null) {
            return Result::successWithObject($outcome, $message, $level)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($reverted !== []) {
            return Result::successWithObject($outcome, sprintf(
                '%s took the change to tag %s back on %s.',
                LogText::name($target->name),
                LogText::name($tag->label),
                CountFormatter::withNoun(count($reverted), 'item', 'items'),
            ), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($outcome, $message, $level);
    }

    private function contextFor(RemoteTagConnection $target): ?ServarrContext
    {
        return $this->contextFactory->fromParts(
            $target->type,
            $target->baseUrl,
            $target->credential,
            $target->name,
            $target->pathMappings,
        );
    }

    /** @return Result<never> */
    private function unreachable(RemoteTagConnection $target): Result
    {
        return Result::commandFailure(
            'No Servarr context for ' . LogText::name($target->name) . '.',
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored label of one tag id, or null when the app has no such tag.
     *
     * The client caches the tag list for a minute, so a cached list that misses
     * the id is read again once before the tag counts as gone. `$unreadable` is set when the app
     * did not answer the list.
     */
    private function labelForId(ServarrContext $context, int $id, bool &$unreadable = false): ?string
    {
        $cached = $this->tagClient->hasCachedTags($context);
        $label = $this->cachedLabel($context, $id);
        if ($label === null && $cached) {
            $this->tagClient->invalidate($context);
            $label = $this->cachedLabel($context, $id);
        }
        $unreadable = $label === null && !$this->tagClient->hasCachedTags($context);

        return $label;
    }

    /**
     * The label of one tag id from the list the app answers now, for a caller that compares it
     * with the name its link was made on. A list cached before another instance took the
     * address would name the earlier instance's tag.
     */
    private function freshLabelForId(ServarrContext $context, int $id, bool &$unreadable): ?string
    {
        $this->tagClient->invalidate($context);
        $label = $this->cachedLabel($context, $id);
        $unreadable = $label === null && !$this->tagClient->hasCachedTags($context);

        return $label;
    }

    private function cachedLabel(ServarrContext $context, int $id): ?string
    {
        $label = $this->tagClient->getAllTagsMap($context)['id'][$id] ?? null;

        return $label === null || $label === '' ? null : $label;
    }

    /** The id of the tag carrying a label, read the way {@see labelForId()} reads a label. */
    private function idForLabel(ServarrContext $context, string $label, bool &$unreadable): ?int
    {
        $cached = $this->tagClient->hasCachedTags($context);
        $id = $this->tagClient->findTagIdByLabel($context, $label);
        if ($id === null && $cached) {
            $this->tagClient->invalidate($context);
            $id = $this->tagClient->findTagIdByLabel($context, $label);
        }
        $unreadable = $id === null && !$this->tagClient->hasCachedTags($context);

        return $id;
    }

    /** @return Result<never> */
    private function tagListUnread(RemoteTagConnection $target): Result
    {
        return Result::commandFailure(sprintf('%s did not answer its tag list.', LogText::name($target->name)))
            ->withCategory(LogCategory::forClass(self::class));
    }
}
