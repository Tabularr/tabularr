<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\AppTagChange;
use App\Library\TitleTags\Models\AppTagWrite;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\Remote\TitleTagRemoteMatches;
use App\Library\TitleTags\Remote\TitleTagRemoteMatchesFactory;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\Sync\ServarrTagName;
use App\Library\TitleTags\Sync\TagLinkService;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Saves Edit Title Tags: the manual tags here and the app tags the person added, removed,
 * created, or sent on one title.
 *
 * An app write goes to the app inside the request, whatever the connection's sync mode or
 * link direction, and reads back what the app kept. The order is:
 * app writes, removes before adds, then the links a send or a created app tag makes, then the
 * scoped pull, then one transaction for the tags here, the ownership cleanup and the owed
 * pushes, then the inline drain. A tag here sent to an app it had no link to is linked Both
 * Ways, and a created app tag gets a tag here of the name the person typed, linked the same way,
 * so nothing Save makes sits outside the tagging system. TITLE_TAG_SYNC.md "Ownership cleanup"
 * says what the cleanup removes, and "Created tags" what a send and a create link.
 */
final class TitleAppTagEditService
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TitleTagService $titleTagService,
        private readonly TitleTagAssignmentRepository $assignmentRepository,
        private readonly TitleTagRuleRepository $ruleRepository,
        private readonly RemoteTagGatewayRegistry $gateways,
        private readonly RemoteTagConnectionResolver $connections,
        private readonly TitleTagSatelliteMirror $mirror,
        private readonly MediaManagerSatelliteRepository $mediaManagerSatelliteRepository,
        private readonly TitleTagInboundSync $inboundSync,
        private readonly TitleTagPushEnqueuer $pushEnqueuer,
        private readonly TitleTagOwedPushRepository $owedPushes,
        private readonly TitleTagPushDrainer $pushDrainer,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly ResultHandler $resultHandler,
        private readonly TagLinkService $links,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Applies one Save of Edit Title Tags.
     *
     * `$manualTagIds` replaces the title's manual tags, as the editor has always posted them.
     * With no app change the save is exactly {@see TitleTagService::saveManualForTitle()}. A
     * request naming a connection that cannot hold this title's tags is refused before
     * anything is written. An app that cannot be reached fails alone and its cleanup is skipped.
     *
     * @param list<int> $manualTagIds
     * @param list<AppTagChange> $changes
     * @return Result<TitleAppTagEditOutcome>
     */
    public function save(int $mediaTitleId, array $manualTagIds, array $changes, ?int $userId = null): Result
    {
        // A title purged while its dialog was open takes no tag, because the insert takes only
        // titles that still exist, so the save says the title is gone rather than that it saved.
        if ($mediaTitleId > 0) {
            $present = $this->titleIsInTheLibrary($mediaTitleId);
            if ($present->isFailure()) {
                return $present;
            }
        }
        $changes = array_values(array_filter($changes, static fn(AppTagChange $change): bool => !$change->isEmpty()));
        if ($changes === []) {
            $saved = $this->titleTagService->saveManualForTitle($mediaTitleId, $manualTagIds, $userId);
            if ($saved->isFailure()) {
                return $saved;
            }

            return Result::successWithObject(
                new TitleAppTagEditOutcome($mediaTitleId, [], $saved->getValue()),
                ReaderMessage::of($saved),
                LogLevel::Debug,
            );
        }
        if ($mediaTitleId <= 0) {
            return Result::invalidArgumentFailure('Choose a media title.');
        }

        $targets = $this->resolveTargets($mediaTitleId, $changes);
        if ($targets->isFailure()) {
            return $targets;
        }

        $writes = [];
        foreach ($targets->getValue() as $target) {
            foreach ($this->writeConnection($mediaTitleId, $target) as $write) {
                $writes[] = $write;
            }
        }

        // The links go before the pull, so the pull of this title finds the tag through them.
        $linked = $this->linkWrittenTags($writes, $targets->getValue());
        if ($linked->isFailure()) {
            return $linked;
        }
        $writes = $linked->getValue()['writes'];

        // The queued pushes the direct writes superseded go before the pull, because the pull
        // leaves out a tag whose removal is still queued, and the app now holds what the person
        // just gave it.
        $superseded = $this->deleteSupersededPushes($mediaTitleId, $writes, $targets->getValue());
        if ($superseded->isFailure()) {
            return $superseded;
        }

        // Every connection's stored tags of the title are pulled, not only those the Save wrote
        // to, because the cleanup below asks every link of the title what it owes, and a tag a
        // person gave the title in another app, which no pull has read yet, has no owner here
        // and would be taken off there.
        $pulled = $this->inboundSync->syncInbound([$mediaTitleId])->log($this->resultHandler, __METHOD__);
        if ($pulled->isFailure()) {
            return $pulled;
        }

        $local = $this->applyLocal($mediaTitleId, $manualTagIds, $writes, $targets->getValue(), $userId, $linked->getValue()['tag_ids']);
        if ($local->isFailure()) {
            return $local;
        }
        // Each section's note says Save sends its new link's tag to this title and up to the
        // inline limit of others, so each link this save made gets a drain of its own, which
        // takes that link's pushes before any other, however many older pushes wait in the
        // queue. A save that made no link drains once, as every other change here does.
        $mappingIds = array_values(array_unique($linked->getValue()['mapping_ids']));
        foreach ($mappingIds === [] ? [null] : $mappingIds as $mappingId) {
            $this->pushDrainer->drain(SettingsRegistry::TITLE_TAG_PUSH_INLINE_LIMIT, $mappingId === null ? [] : [$mappingId])
                ->log($this->resultHandler, __METHOD__);
        }

        /** @var array{changed: int, writes: list<AppTagWrite>} $value */
        $value = $local->getValue();
        $outcome = new TitleAppTagEditOutcome($mediaTitleId, $value['writes'], $value['changed']);

        return Result::successWithObject(
            $outcome,
            sprintf(
                'Saved the tags of title %d with %s connection tag write(s), %s not as chosen.',
                $mediaTitleId,
                CountFormatter::format(count($outcome->writes)),
                CountFormatter::format(count(array_filter(
                    $outcome->writes,
                    static fn(AppTagWrite $write): bool => $write->status !== AppTagWriteStatus::Kept,
                ))),
            ),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Checks every named connection before any write, so a bad request changes nothing.
     *
     * A connection qualifies when it exists, its type has a tag gateway and a satellite row
     * ties it to the title. Sonarr, Radarr, and Lidarr address a tag by its numeric id. A tag
     * sent or a name created there is checked here too, see {@see resolveSends()} and
     * {@see checkCreates()}.
     *
     * @param list<AppTagChange> $changes
     * @return Result<list<array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>}>>
     */
    private function resolveTargets(int $mediaTitleId, array $changes): Result
    {
        $targets = [];
        foreach ($changes as $change) {
            $row = $this->runner->fetchOne(
                'SELECT type, name FROM connections WHERE id = :id AND deleted_at IS NULL',
                [':id' => [$change->connectionId, SQLITE3_INTEGER]],
                'connection tag edit connection',
                LogCategory::forClass(self::class),
            );
            if ($row->isFailure()) {
                return $row;
            }
            if ($row->getValue() === null) {
                return Result::invalidArgumentFailure(sprintf('Connection %d no longer exists.', $change->connectionId));
            }
            $type = strtolower(RowCast::string($row->getValue()['type'] ?? null));
            $name = RowCast::string($row->getValue()['name'] ?? null);
            $gateway = $this->gateways->forProvider($type);
            if ($gateway === null) {
                return Result::invalidArgumentFailure(sprintf('%s has no tags Tabularr edits.', LogText::name($name)));
            }
            $mediaManager = ConnectionRole::forType($type) === ConnectionRole::MediaManager;
            if ($mediaManager) {
                foreach ([...$change->add, ...$change->remove] as $key) {
                    if (!ctype_digit($key)) {
                        return Result::invalidArgumentFailure(sprintf('%s names its tags by number.', LogText::name($name)));
                    }
                }
            }
            $items = $this->mirror->itemsFor($change->connectionId, $mediaManager, [$mediaTitleId]);
            if ($items->isFailure()) {
                return $items;
            }
            if ($items->getValue() === []) {
                return Result::invalidArgumentFailure(sprintf('%s does not hold this title.', LogText::name($name)));
            }
            $creates = $this->checkCreates($change, $name);
            if ($creates->isFailure()) {
                return $creates;
            }
            $sends = $this->resolveSends($change, $name, $type, $mediaManager);
            if ($sends->isFailure()) {
                return $sends;
            }
            $targets[] = [
                'change' => $change,
                'name' => $name,
                'type' => $type,
                'media_manager' => $mediaManager,
                'gateway' => $gateway,
                'items' => $items->getValue(),
                'sends' => $sends->getValue(),
            ];
        }

        return Result::successWithArray($targets);
    }

    /**
     * Writes one connection's changes, removes before adds, and reports each tag.
     *
     * A sent tag is added by its link's app tag, or by the app tag of its name, which a Sonarr,
     * Radarr, or Lidarr write creates when the app lacks it and a media server makes when the
     * title first carries it.
     *
     * @param array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>} $target
     * @return list<AppTagWrite>
     */
    private function writeConnection(int $mediaTitleId, array $target): array
    {
        $change = $target['change'];
        $requests = [];
        foreach ($change->remove as $key) {
            $requests[] = [$key, '', RemoteTagOperation::Remove, false, '', 0];
        }
        foreach ($change->add as $key) {
            $requests[] = [$key, '', RemoteTagOperation::Add, false, '', 0];
        }
        foreach ($change->create as $name) {
            $requests[] = ['', $target['media_manager'] ? ServarrTagName::fromLabel($name) : $name, RemoteTagOperation::Add, true, $name, 0];
        }
        foreach ($target['sends'] as $send) {
            // A Servarr tag still to be made has no number yet, so the write creates it by name.
            $requests[] = $send['key'] === ''
                ? ['', $send['name'], RemoteTagOperation::Add, true, '', $send['tag_id']]
                : [$send['key'], '', RemoteTagOperation::Add, false, '', $send['tag_id']];
        }

        $connection = $this->connections->forMapping($change->connectionId);
        $writes = [];
        foreach ($requests as [$key, $label, $operation, $created, $typed, $sentTagId]) {
            $failed = new AppTagWrite($change->connectionId, $target['name'], $key, $key !== '' ? $key : $label, $operation, AppTagWriteStatus::Failed, '', [], $created, $typed, $sentTagId);
            if ($connection === null) {
                $writes[] = $failed->failed(sprintf('%s is off or has no address or key.', $target['name']));
                continue;
            }
            if ($created && $label === '') {
                $writes[] = $failed->failed('A new tag name needs a letter or a digit.');
                continue;
            }
            $writes[] = $this->writeOne($mediaTitleId, $target, $connection, $failed, $label);
        }

        return $writes;
    }

    /**
     * Resolves one tag, applies it to the title's items on the connection, mirrors what the
     * app answered and says what it kept.
     *
     * @param array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>} $target
     */
    private function writeOne(int $mediaTitleId, array $target, RemoteTagConnection $connection, AppTagWrite $request, string $label): AppTagWrite
    {
        $gateway = $target['gateway'];
        $identity = $gateway->ensureRemoteTag($connection, $request->created ? '' : $request->tagKey, $label)
            ->log($this->resultHandler, __METHOD__);
        if ($identity->isFailure()) {
            return $request->failed(ReaderMessage::of($identity));
        }
        /** @var RemoteTagIdentity $tag */
        $tag = $identity->getValue();
        $request = $request->withTag($tag->key, $tag->label);
        if ($request->created && $target['media_manager']) {
            $this->recordCreatedTag($connection->connectionId, $tag);
        }

        $applied = $gateway->apply($connection, $tag, $target['items'], $request->operation)
            ->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $request->failed(ReaderMessage::of($applied));
        }
        /** @var RemoteTagApplyOutcome $outcome */
        $outcome = $applied->getValue();
        $where = $outcome->heldElsewhere[$mediaTitleId] ?? null;
        if ($where !== null) {
            $reason = $where . ' A copy sends no tags, so edit them from the title in that folder.';
            $this->logger->info(sprintf('Tag %s was not sent to %s from title %d. %s', LogText::name($tag->label), LogText::name($target['name']), $mediaTitleId, $reason), LogCategory::forClass(self::class));

            return $request->failed($reason);
        }
        if ($outcome->acceptedTitleIds !== []) {
            $mirrored = $this->mediaWriteTransaction->run(
                fn(): Result => $this->mirror->mirrorOutcome(
                    $target['media_manager'],
                    $connection->connectionId,
                    $outcome,
                    $tag->key,
                    $request->operation,
                ),
            ) ?? Result::databaseFailure('The satellite mirror transaction failed.');
            $mirrored->log($this->resultHandler, __METHOD__);
        }

        if (in_array($mediaTitleId, $outcome->revertedTitleIds, true)) {
            return $request->reverted($this->ruleNames($connection->connectionId, $tag->key, $request->operation));
        }
        if (!in_array($mediaTitleId, $outcome->acceptedTitleIds, true) || $outcome->error !== null) {
            return $request->failed($outcome->error ?? sprintf('%s accepted nothing.', $target['name']));
        }

        return $request->withStatus(AppTagWriteStatus::Kept);
    }

    /**
     * The tags here a section sends, each with the app tag its write adds: the one its link names,
     * or the one of its name in the app's catalog, or none yet, when `key` is empty and the write
     * creates `name`. A tag that is gone or archived, a name with no letter or digit, and an app
     * tag of that name another tag here links to are refused before any write.
     *
     * @return Result<list<array{tag_id: int, linked: bool, key: string, name: string}>>
     */
    private function resolveSends(AppTagChange $change, string $connectionName, string $type, bool $mediaManager): Result
    {
        $sends = [];
        foreach ($change->send as $tagId) {
            $tag = $this->runner->fetchOne(
                'SELECT label, is_archived FROM tags WHERE id = :id',
                [':id' => [$tagId, SQLITE3_INTEGER]],
                'sent tag',
                LogCategory::forClass(self::class),
            );
            if ($tag->isFailure()) {
                return $tag;
            }
            if ($tag->getValue() === null) {
                return Result::invalidArgumentFailure('A tag picked to send is no longer in this library.');
            }
            $label = RowCast::string($tag->getValue()['label'] ?? null);
            if (RowCast::bool($tag->getValue()['is_archived'] ?? null)) {
                return Result::invalidArgumentFailure(sprintf('Restore the tag %s before you send it to %s.', LogText::name($label), LogText::name($connectionName)));
            }
            // A link that sends is the one a sent tag follows, as the rule dialog's send does.
            $link = $this->runner->fetchOne(
                "SELECT remote_key, remote_name FROM tag_mappings WHERE tag_id = :tag_id AND connection_id = :connection_id
                  ORDER BY (enabled = 1 AND direction IN ('bidirectional', 'outbound')) DESC, id",
                [':tag_id' => [$tagId, SQLITE3_INTEGER], ':connection_id' => [$change->connectionId, SQLITE3_INTEGER]],
                'link of a sent tag',
                LogCategory::forClass(self::class),
            );
            if ($link->isFailure()) {
                return $link;
            }
            if ($link->getValue() !== null) {
                $key = RowCast::string($link->getValue()['remote_key'] ?? null);
                $name = RowCast::string($link->getValue()['remote_name'] ?? null);
                // A Servarr link made before its tag existed is keyed by the name it creates.
                $sends[] = ['tag_id' => $tagId, 'linked' => true, 'key' => !$mediaManager || ctype_digit($key) ? $key : '', 'name' => $name !== '' ? $name : $key];
                continue;
            }
            $name = $mediaManager ? ServarrTagName::fromLabel($label) : trim($label);
            if ($name === '') {
                return Result::invalidArgumentFailure(sprintf('%s has no letter or digit, so %s cannot name it.', LogText::name($label), LogText::name($connectionName)));
            }
            $catalog = $this->runner->fetchOne(
                $mediaManager
                    ? 'SELECT remote_tag_id AS catalog_key, name FROM mediamanager_tags
                        WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id'
                    : 'SELECT name AS catalog_key, name FROM mediaserver_labels
                        WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id',
                [':connection_id' => [$change->connectionId, SQLITE3_INTEGER], ':name' => [$name, SQLITE3_TEXT]],
                'catalog tag of a sent tag',
                LogCategory::forClass(self::class),
            );
            if ($catalog->isFailure()) {
                return $catalog;
            }
            $key = $catalog->getValue() === null ? ($mediaManager ? '' : $name) : RowCast::string($catalog->getValue()['catalog_key'] ?? null);
            $name = $catalog->getValue() === null ? $name : RowCast::string($catalog->getValue()['name'] ?? null);
            $holder = $this->runner->fetchOne(
                'SELECT t.label FROM tag_mappings m JOIN tags t ON t.id = m.tag_id
                  WHERE m.connection_id = :connection_id AND m.tag_id <> :tag_id
                    AND (m.remote_key = :key OR m.remote_key = :name_key
                         OR (:media_server = 1 AND UNICODE_LOWER(m.remote_key) = UNICODE_LOWER(:name)))
                  ORDER BY m.id',
                [
                    ':connection_id' => [$change->connectionId, SQLITE3_INTEGER],
                    ':tag_id' => [$tagId, SQLITE3_INTEGER],
                    ':key' => [$key, SQLITE3_TEXT],
                    ':name_key' => [$mediaManager ? ServarrTagKey::forName($name) : $name, SQLITE3_TEXT],
                    ':media_server' => [$mediaManager ? 0 : 1, SQLITE3_INTEGER],
                    ':name' => [$name, SQLITE3_TEXT],
                ],
                'other link of a sent tag\'s connection tag',
                LogCategory::forClass(self::class),
            );
            if ($holder->isFailure()) {
                return $holder;
            }
            if ($holder->getValue() !== null) {
                return Result::invalidArgumentFailure(sprintf(
                    '%s is not sent to %s, because the %s %s there is linked to the tag %s here. Pick %s instead.',
                    LogText::name($label),
                    LogText::name($connectionName),
                    ConnectionTypeCatalog::tagNoun($type),
                    LogText::name($name),
                    LogText::name(RowCast::string($holder->getValue()['label'] ?? null)),
                    LogText::name(RowCast::string($holder->getValue()['label'] ?? null)),
                ));
            }
            $sends[] = ['tag_id' => $tagId, 'linked' => false, 'key' => $key, 'name' => $name];
        }

        return Result::successWithArray($sends);
    }

    /**
     * Refuses a created name that is a tag here already, because Save makes a tag here of each
     * created name, and a picked tag here is sent rather than created. The editor offers such a
     * name as the tag, so only a name it did not know reaches this.
     *
     * @return Result<null>
     */
    private function checkCreates(AppTagChange $change, string $connectionName): Result
    {
        foreach ($change->create as $name) {
            $tag = $this->runner->fetchOne(
                'SELECT label, is_archived FROM tags WHERE label_normalized = :label_normalized',
                [':label_normalized' => [TitleTagService::normalizeLabel($name), SQLITE3_TEXT]],
                'tag of a created name',
                LogCategory::forClass(self::class),
            );
            if ($tag->isFailure()) {
                return $tag;
            }
            if ($tag->getValue() === null) {
                continue;
            }
            $label = RowCast::string($tag->getValue()['label'] ?? null);

            return Result::invalidArgumentFailure(RowCast::bool($tag->getValue()['is_archived'] ?? null)
                ? sprintf('Restore the tag %s before you create it in %s.', LogText::name($label), LogText::name($connectionName))
                : sprintf('%s is a tag here already. Pick it in the %s section to send it there.', LogText::name($label), LogText::name($connectionName)));
        }

        /** @var Result<null> */
        return Result::success('', LogLevel::Debug);
    }

    /**
     * Links each tag a write that reached its app sent there with no link, and gives each app tag
     * a write created a tag here of the typed name, linked to it, both Both Ways, as the rule
     * dialog's send links. An app tag a link names already is in the tagging system and gets no
     * new tag. A link that cannot be made turns its write into a failure that says why, so the
     * editor offers it again.
     *
     * @param list<AppTagWrite> $writes
     * @param list<array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>}> $targets
     * @return Result<array{writes: list<AppTagWrite>, tag_ids: list<int>, mapping_ids: list<int>}>
     */
    private function linkWrittenTags(array $writes, array $targets): Result
    {
        $sends = [];
        $mediaManagerBy = [];
        foreach ($targets as $target) {
            $mediaManagerBy[$target['change']->connectionId] = $target['media_manager'];
            foreach ($target['sends'] as $send) {
                $sends[$target['change']->connectionId . ':' . $send['tag_id']] = $send;
            }
        }
        $tagIds = [];
        $mappingIds = [];
        foreach ($writes as $index => $write) {
            if (!$write->reachedApp() || $write->operation !== RemoteTagOperation::Add) {
                continue;
            }
            $tagId = $write->sentTagId;
            $send = $sends[$write->connectionId . ':' . $tagId] ?? null;
            if ($send !== null && $send['linked']) {
                continue;
            }
            // A send to an app tag the app had already is linked by the name its catalog gives
            // it, and a tag the write created by the name the app stored.
            $remoteName = $send !== null && $send['key'] !== '' ? $send['name'] : $write->tagLabel;
            if ($tagId === 0) {
                if (!$write->created) {
                    continue;
                }
                $made = $this->tagForCreated($write, $mediaManagerBy[$write->connectionId] ?? true);
                if ($made->isFailure()) {
                    return $made;
                }
                if ($made->getValue() === 0) {
                    continue;
                }
                $tagId = $made->getValue();
            }
            $link = $this->links->link($tagId, $write->connectionId, $remoteName, 'bidirectional')->log($this->resultHandler, __METHOD__);
            if ($link->isFailure()) {
                $writes[$index] = $write->failed(sprintf(
                    '%s has %s on this title now, but it is not linked to a tag here. %s',
                    LogText::name($write->connectionName),
                    LogText::name($write->tagLabel),
                    ReaderMessage::of($link),
                ));
                continue;
            }
            $tagIds[] = $tagId;
            $mappingIds[] = $link->getValue()['mapping_id'];
        }

        return Result::successWithArray(['writes' => $writes, 'tag_ids' => array_values(array_unique($tagIds)), 'mapping_ids' => $mappingIds]);
    }

    /**
     * The tag here a created app tag is linked to: none, 0, when a link names the app tag
     * already, else the tag of the typed name, made when the library lacks it.
     *
     * @return Result<int>
     */
    private function tagForCreated(AppTagWrite $write, bool $mediaManager): Result
    {
        $held = $this->runner->fetchOne(
            'SELECT 1 AS held FROM tag_mappings WHERE connection_id = :connection_id
                AND (remote_key = :key OR (:media_server = 1 AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:key)))',
            [
                ':connection_id' => [$write->connectionId, SQLITE3_INTEGER],
                ':key' => [$write->tagKey, SQLITE3_TEXT],
                ':media_server' => [$mediaManager ? 0 : 1, SQLITE3_INTEGER],
            ],
            'link of a created connection tag',
            LogCategory::forClass(self::class),
        );
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue() !== null) {
            return Result::successWithInt(0, 'The created connection tag is linked already.', LogLevel::Debug);
        }
        $name = $write->typedName !== '' ? $write->typedName : $write->tagLabel;
        $existing = $this->runner->fetchOne(
            'SELECT id FROM tags WHERE label_normalized = :label_normalized AND is_archived = 0',
            [':label_normalized' => [TitleTagService::normalizeLabel($name), SQLITE3_TEXT]],
            'tag here of a created connection tag',
            LogCategory::forClass(self::class),
        );
        if ($existing->isFailure()) {
            return $existing;
        }
        if ($existing->getValue() !== null) {
            return Result::successWithInt(RowCast::int($existing->getValue()['id'] ?? null));
        }
        $made = $this->titleTagService->save(null, $name)->log($this->resultHandler, __METHOD__);
        if ($made->isFailure()) {
            return $made;
        }

        return Result::successWithInt($made->getValue()->id, sprintf('Made the tag %s for the connection tag Save created.', LogText::name($name)));
    }

    /**
     * Queues what the links this save made owe on every title that has their tags, so the inline
     * drain sends them with the save rather than waiting for the next Sync Title Tags run.
     *
     * @param list<int> $tagIds
     * @return Result<int>
     */
    private function enqueueLinkedTags(array $tagIds): Result
    {
        if ($tagIds === []) {
            return Result::successWithInt(0, 'No tag was linked.', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $tags = SqlFragment::inList('tag_id', $tagIds, $allocator);
        /* sql-identifier: a placeholder list from SqlFragment::inList, every value bound */
        $titles = $this->runner->fetchColumnList(
            'SELECT DISTINCT media_title_id FROM media_title_tags WHERE ' . $tags->sql,
            $tags->bindings,
            'titles of the linked tags',
            LogCategory::forClass(self::class),
        );
        if ($titles->isFailure()) {
            return $titles;
        }

        return $this->pushEnqueuer->enqueueForTitles(array_map(RowCast::int(...), $titles->getValue()), $tagIds);
    }

    /**
     * Records a tag Save created in a Sonarr, Radarr or Lidarr catalog, so the modal can name
     * it before the next tag refresh.
     */
    private function recordCreatedTag(int $connectionId, RemoteTagIdentity $tag): void
    {
        $written = $this->mediaWriteTransaction->run(
            fn(): Result => $this->mediaManagerSatelliteRepository->upsertMediaTags(
                $connectionId,
                [['id' => (int) $tag->catalogId(), 'label' => $tag->label]],
            ),
        ) ?? Result::databaseFailure('The created tag could not be recorded.');
        $written->log($this->resultHandler, __METHOD__);
    }

    /**
     * The app's auto tagging rules that explain a revert, by name.
     *
     * Any rule naming the tag adds it back while it matches. Only a rule that removes tags
     * automatically strips an add.
     *
     * @return list<string>
     */
    private function ruleNames(int $connectionId, string $tagKey, RemoteTagOperation $operation): array
    {
        $fetched = $this->mediaManagerSatelliteRepository
            ->autoTagRuleNames($connectionId, $tagKey, $operation === RemoteTagOperation::Add)
            ->log($this->resultHandler, __METHOD__);

        return $fetched->isSuccess() ? $fetched->getValue() : [];
    }

    /**
     * The tags here, the cleanup of other owners and the owed pushes, in one transaction.
     *
     * A removal the app answered drops the manual and rule owners that a pushing link would
     * send back. An add the app kept gains a manual owner when a pushing link would otherwise
     * send a removal, which an outbound link does because it pulls nothing. A queued repeat of a
     * write the app reverted is refused, and a queued opposite marks the write as undone by a link.
     * The queued rows the direct writes superseded are gone already, see {@see deleteSupersededPushes()}.
     * A tag this save linked queues what its new link owes on every title that has it.
     *
     * @param list<int> $manualTagIds
     * @param list<AppTagWrite> $writes
     * @param list<array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>}> $targets
     * @param list<int> $linkedTagIds
     * @return Result<array{changed: int, writes: list<AppTagWrite>}>
     */
    private function applyLocal(int $mediaTitleId, array $manualTagIds, array $writes, array $targets, ?int $userId, array $linkedTagIds): Result
    {
        $mediaManagerBy = [];
        foreach ($targets as $target) {
            $mediaManagerBy[$target['change']->connectionId] = $target['media_manager'];
        }
        $titleName = $this->titleName($mediaTitleId);

        $outcome = $this->mediaWriteTransaction->run(function () use ($mediaTitleId, $manualTagIds, $writes, $mediaManagerBy, $titleName, $userId, $linkedTagIds): Result {
            $applied = $this->assignmentRepository->applyManualOperation([$mediaTitleId], $manualTagIds, 'replace', $userId);
            if ($applied->isFailure()) {
                return $applied;
            }
            $changed = $applied->getValue();
            $matches = TitleTagRemoteMatchesFactory::create($this->runner);

            $mappingsByWrite = [];
            foreach ($writes as $index => $write) {
                if (!$write->reachedApp()) {
                    continue;
                }
                $mappings = $this->mappingsNaming($mediaTitleId, $write->connectionId, $mediaManagerBy[$write->connectionId] ?? true, $write->tagKey, $matches);
                if ($mappings->isFailure()) {
                    return $mappings;
                }
                $mappingsByWrite[$index] = $mappings->getValue();

                $owners = $this->settleOwners($mediaTitleId, $write, $mappings->getValue(), $userId);
                if ($owners->isFailure()) {
                    return $owners;
                }
                $changed += $owners->getValue();
            }

            $enqueued = $this->pushEnqueuer->enqueueForTitles([$mediaTitleId]);
            if ($enqueued->isFailure()) {
                return $enqueued;
            }
            $sent = $this->enqueueLinkedTags($linkedTagIds);
            if ($sent->isFailure()) {
                return $sent;
            }

            $final = $writes;
            foreach ($mappingsByWrite as $index => $mappings) {
                $settled = $this->settleQueued($mediaTitleId, $writes[$index], $mappings, $titleName);
                if ($settled->isFailure()) {
                    return $settled;
                }
                $final[$index] = $settled->getValue();
            }

            return Result::successWithArray(['changed' => $changed, 'writes' => array_values($final)]);
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title tag save transaction could not be completed.');
    }

    /**
     * Deletes the queued pushes of every link that names a tag the app answered a direct write for,
     * because the app already holds what the person chose, and a stale queued removal would keep
     * the pull from taking the tag the person just gave the app as the app's own.
     *
     * @param list<AppTagWrite> $writes
     * @param list<array{change: AppTagChange, name: string, type: string, media_manager: bool,
     *     gateway: RemoteTagGateway, items: list<RemoteTagItem>, sends: list<array{tag_id: int, linked: bool, key: string, name: string}>}> $targets
     * @return Result<null>
     */
    private function deleteSupersededPushes(int $mediaTitleId, array $writes, array $targets): Result
    {
        $mediaManagerBy = [];
        foreach ($targets as $target) {
            $mediaManagerBy[$target['change']->connectionId] = $target['media_manager'];
        }
        $matches = TitleTagRemoteMatchesFactory::create($this->runner);
        foreach ($writes as $write) {
            if (!$write->reachedApp()) {
                continue;
            }
            $mappings = $this->mappingsNaming($mediaTitleId, $write->connectionId, $mediaManagerBy[$write->connectionId] ?? true, $write->tagKey, $matches);
            if ($mappings->isFailure()) {
                return $mappings;
            }
            $queued = $this->owedPushes->queuedForTitle($mediaTitleId, array_column($mappings->getValue(), 'id'));
            if ($queued->isFailure()) {
                return $queued;
            }
            $deleted = $this->owedPushes->delete(array_column($queued->getValue(), 'id'));
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        /** @var Result<null> */
        return Result::success('', LogLevel::Debug);
    }

    /**
     * Makes the owners here agree with one write the app answered, for every link that pushes.
     *
     * @param list<array{id: int, tag_id: int, direction: string, enabled: bool}> $mappings
     * @return Result<int> assignment rows changed
     */
    private function settleOwners(int $mediaTitleId, AppTagWrite $write, array $mappings, ?int $userId): Result
    {
        $changed = 0;
        foreach ($mappings as $mapping) {
            if (!$mapping['enabled'] || $mapping['direction'] === 'inbound') {
                continue;
            }
            $settled = $write->operation === RemoteTagOperation::Remove
                ? $this->removeOwners($mediaTitleId, $mapping['tag_id'], $write->connectionName)
                : $this->keepAddOwned($mediaTitleId, $mapping['tag_id'], $write, $userId);
            if ($settled->isFailure()) {
                return $settled;
            }
            $changed += $settled->getValue();
        }

        return Result::successWithInt($changed);
    }

    /**
     * Deletes the manual owner and excludes each rule owner of one tag on one title.
     *
     * A rule exclusion removes every tag the rule gives the title, as the rule's remove
     * control in the editor does.
     *
     * @return Result<int>
     */
    private function removeOwners(int $mediaTitleId, int $tagId, string $connectionName): Result
    {
        $manual = $this->assignmentRepository->applyManualOperation([$mediaTitleId], [$tagId], 'remove');
        if ($manual->isFailure()) {
            return $manual;
        }
        $changed = $manual->getValue();

        $ruleIds = $this->runner->fetchColumnList(
            "SELECT DISTINCT source_key FROM media_title_tags
              WHERE media_title_id = :media_title_id AND tag_id = :tag_id AND source_kind = 'rule'",
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':tag_id' => [$tagId, SQLITE3_INTEGER],
            ],
            'rule owners of a tag',
            LogCategory::forClass(self::class),
        );
        if ($ruleIds->isFailure()) {
            return $ruleIds;
        }
        foreach ($ruleIds->getValue() as $ruleKey) {
            $ruleId = RowCast::int($ruleKey);
            $excluded = $this->ruleRepository->setExclusion($ruleId, $mediaTitleId, true, sprintf('Removed from %s in Edit Title Tags', $connectionName));
            if ($excluded->isFailure()) {
                return $excluded;
            }
            $rule = $this->ruleRepository->findById($ruleId);
            if ($rule->isFailure()) {
                return $rule;
            }
            if ($rule->getValue() === null) {
                continue;
            }
            $removed = $this->ruleRepository->removeAssignmentsForRule($rule->getValue(), [$mediaTitleId]);
            if ($removed->isFailure()) {
                return $removed;
            }
            $changed += $removed->getValue();
        }

        return Result::successWithInt($changed);
    }

    /**
     * Gives one tag a manual owner on one title when an add the app kept has none here, so a
     * pushing link does not send a removal.
     *
     * @return Result<int>
     */
    private function keepAddOwned(int $mediaTitleId, int $tagId, AppTagWrite $write, ?int $userId): Result
    {
        if ($write->status !== AppTagWriteStatus::Kept) {
            return Result::successWithInt(0);
        }
        $owned = $this->runner->fetchOne(
            'SELECT 1 AS owned FROM media_title_tags WHERE media_title_id = :media_title_id AND tag_id = :tag_id',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':tag_id' => [$tagId, SQLITE3_INTEGER],
            ],
            'owner of an added tag',
            LogCategory::forClass(self::class),
        );
        if ($owned->isFailure()) {
            return $owned;
        }
        if ($owned->getValue() !== null) {
            return Result::successWithInt(0);
        }

        return $this->assignmentRepository->applyManualOperation([$mediaTitleId], [$tagId], 'add', $userId);
    }

    /**
     * Reconciles what the enqueue queued for one written tag with what the app answered.
     *
     * A queued repeat of a kept write is deleted, because the app already holds it. A queued
     * repeat of a reverted write is refused, because the app took it back. A queued opposite
     * of a kept write stays and marks the write undone by a link.
     *
     * @param list<array{id: int, tag_id: int, direction: string, enabled: bool}> $mappings
     * @return Result<AppTagWrite>
     */
    private function settleQueued(int $mediaTitleId, AppTagWrite $write, array $mappings, string $titleName): Result
    {
        $queued = $this->owedPushes->queuedForTitle($mediaTitleId, array_column($mappings, 'id'));
        if ($queued->isFailure()) {
            return $queued;
        }

        $settled = $write;
        foreach ($queued->getValue() as $row) {
            if ($row['operation'] !== $write->operation->value) {
                if ($write->status === AppTagWriteStatus::Kept) {
                    $settled = $write->withStatus(AppTagWriteStatus::UndoneByLink);
                }
                continue;
            }
            if ($write->status === AppTagWriteStatus::Reverted) {
                $reason = TitleTagPushDrainer::refusalReason($write->connectionName, $write->tagLabel, $titleName, $write->operation);
                $refused = $this->owedPushes->markRefused([$row['id']], $reason);
                if ($refused->isFailure()) {
                    return $refused;
                }
                $this->logger->warning($reason, LogCategory::forClass(self::class));
                continue;
            }
            $deleted = $this->owedPushes->delete([$row['id']]);
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        return Result::successWithObject($settled);
    }

    /**
     * The links on one connection whose remote tag is the written key, in any direction.
     *
     * A link hidden on the title is left out. It neither pulls nor pushes the tag there, so no
     * owner here changes for it, and the hide deleted its queued row.
     *
     * @return Result<list<array{id: int, tag_id: int, direction: string, enabled: bool}>>
     */
    private function mappingsNaming(int $mediaTitleId, int $connectionId, bool $mediaManager, string $tagKey, TitleTagRemoteMatches $matches): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT m.id, m.tag_id, m.direction, m.enabled, m.remote_key
               FROM tag_mappings m
              WHERE m.connection_id = :connection_id
                AND NOT EXISTS (SELECT 1 FROM tag_mapping_exclusions hidden
                                 WHERE hidden.mapping_id = m.id AND hidden.media_title_id = :media_title_id)
              ORDER BY m.id',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'links on an edited connection',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        $wanted = $mediaManager ? $tagKey : UnicodeLower::lower($tagKey);
        $out = [];
        foreach ($fetched->getValue() as $row) {
            $values = $matches->values($connectionId, !$mediaManager, RowCast::string($row['remote_key'] ?? null));
            if ($values->isFailure()) {
                return $values;
            }
            $names = $mediaManager ? $values->getValue() : array_map(UnicodeLower::lower(...), $values->getValue());
            if (!in_array($wanted, $names, true)) {
                continue;
            }
            $out[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'tag_id' => RowCast::int($row['tag_id'] ?? null),
                'direction' => RowCast::string($row['direction'] ?? null),
                'enabled' => RowCast::bool($row['enabled'] ?? null),
            ];
        }

        return Result::successWithArray($out);
    }

    /**
     * A success while the title is in the library, and a failure that says it is gone, or that
     * the database did not answer, otherwise.
     *
     * @return Result<null>
     */
    private function titleIsInTheLibrary(int $mediaTitleId): Result
    {
        $fetched = $this->runner->fetchOne(
            'SELECT 1 AS present FROM media_titles WHERE id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'edited title presence',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return $fetched->getValue() === null
            ? Result::fileNotFoundFailure('This title is no longer in the library.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class))
            : Result::success();
    }

    private function titleName(int $mediaTitleId): string
    {
        $fetched = $this->runner->fetchOne(
            'SELECT COALESCE(title, artist) AS title FROM media_titles WHERE id = :id',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'edited title name',
            LogCategory::forClass(self::class),
        );
        $fetched->log($this->resultHandler, __METHOD__);
        $name = $fetched->isSuccess() ? trim(RowCast::string($fetched->getValue()['title'] ?? null)) : '';

        return $name !== '' ? $name : 'title ' . $mediaTitleId;
    }
}
