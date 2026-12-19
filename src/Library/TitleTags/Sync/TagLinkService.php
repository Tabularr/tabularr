<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Utils\NameMark;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\ServarrTagKey;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRepository;
use App\MediaServer\MediaServerService;

/**
 * Links a tag here to an app tag by hand, and sets a link's direction, from the tag editor.
 *
 * A link made here is the user's explicit choice, so it links under any mode. An app tag the
 * connection does not have is created on the link's first push, which only a link that pushes
 * can make. Sonarr, Radarr and Lidarr get it in lowercase with dashes. TITLE_TAG_SYNC.md
 * "Connection settings" states all three.
 */
final class TagLinkService
{
    private const string CATEGORY = self::class;

    /** The two directions the editor offers: Pull, and Both Ways. */
    private const array DIRECTIONS = ['inbound', 'bidirectional'];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $factory,
        private readonly TagSyncSettingsService $settings,
        private readonly TitleTagIntegrationService $integration,
        private readonly TitleTagRepository $tags,
        private readonly TagSkipRepository $skips,
        private readonly TitleTagSends $sends,
        private readonly MediaWriteTransaction $transaction,
        private readonly TitleTagInboundSync $reads,
    ) {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Links a tag here to the app tag of one connection named `$remoteName`, then pulls the
     * titles that carry it.
     *
     * The name is matched against the connection's catalog without letter case. A name the
     * catalog lacks becomes a link that creates the app tag on its first push, so it needs
     * Both ways. A remembered skip of that app tag is removed, because linking it is the
     * opposite choice. `$replacesMappingId` names a link of the same tag and connection that the
     * new one takes the place of, with the assignments it pulled, in the same transaction.
     *
     * @return Result<array{mapping_id: int, remote_name: string, creates_remote: bool, added: int}>
     */
    public function link(int $tagId, int $connectionId, string $remoteName, string $direction, int $replacesMappingId = 0): Result
    {
        if (!in_array($direction, self::DIRECTIONS, true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose Pull or *Both Ways*.'))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $remoteName = trim($remoteName);
        if ($remoteName === '') {
            return Result::invalidArgumentFailure('Name the connection tag to link.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $tag = $this->tags->findById($tagId);
        if ($tag->isFailure()) {
            return $tag;
        }
        if ($tag->getValue() === null || $tag->getValue()->isArchived) {
            return Result::invalidArgumentFailure('Restore the tag before linking it to a connection.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $connection = $this->settings->connection($connectionId);
        if ($connection->isFailure()) {
            return $connection;
        }
        $connection = $connection->getValue();
        $mediaServer = MediaServerService::tryFrom($connection->type) !== null;

        $found = $this->catalogEntry($connectionId, $mediaServer, $remoteName);
        if ($found->isFailure()) {
            return $found;
        }
        $entry = $found->getValue();
        if ($entry === null && !$mediaServer) {
            $dashed = ServarrTagName::fromLabel($remoteName);
            if ($dashed === '') {
                return Result::invalidArgumentFailure('A connection tag name needs a letter or a digit.')->withCategory(LogCategory::forClass(self::CATEGORY));
            }
            $remoteName = $dashed;
            $found = $this->catalogEntry($connectionId, false, $remoteName);
            if ($found->isFailure()) {
                return $found;
            }
            $entry = $found->getValue();
        }
        if ($entry === null && $direction !== 'bidirectional') {
            return Result::invalidArgumentFailure(sprintf(
                NameMark::fromStars('%s has no tag named %s. Choose *Both Ways* to create it there.'),
                LogText::name($connection->name),
                LogText::name($remoteName),
            ))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        // A Servarr tag still to be made is keyed by its name until the first push stores its
        // number, and a name of digits alone is marked so it never reads as a tag number.
        $remoteKey = $entry['key'] ?? ($mediaServer ? $remoteName : ServarrTagKey::forName($remoteName));
        $remoteName = $entry['name'] ?? $remoteName;

        $mappingId = 0;
        $outcome = $this->transaction->run(function () use ($connectionId, $remoteKey, $remoteName, $tagId, $direction, $replacesMappingId, &$mappingId): Result {
            if ($replacesMappingId > 0) {
                $replaced = $this->removeReplacedLink($replacesMappingId, $tagId, $connectionId);
                if ($replaced->isFailure()) {
                    return $replaced;
                }
            }
            $holder = $this->integration->mappingIdFor($connectionId, $remoteKey);
            if ($holder->isFailure()) {
                return $holder;
            }
            if ($holder->getValue() > 0) {
                return Result::invalidArgumentFailure('This connection tag is already linked. Unlink it from its tag first.');
            }
            $skip = $this->skips->remove($connectionId, $remoteKey);
            if ($skip->isFailure()) {
                return $skip;
            }
            $linked = $this->integration->insertLink($connectionId, $remoteKey, $remoteName, $tagId, $direction);
            if ($linked->isFailure()) {
                return $linked;
            }
            $mappingId = $linked->getValue();

            return Result::successWithInt($mappingId, 'Connection tag linked.');
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The tag link transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // A new link's first read: a tag an item there holds is an addition made in that
        // connection, and nothing held removes nothing.
        $pulled = $this->reads->readTags(null, [$mappingId]);
        if ($pulled->isFailure()) {
            return $pulled;
        }

        return Result::successWithArray([
            'mapping_id' => $mappingId,
            'remote_name' => $remoteName,
            'creates_remote' => $entry === null,
            'added' => $pulled->getValue()['added'],
        ], 'Connection tag linked.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Keeps a held link under the name its app shows now, then pulls the tag that holds its id.
     *
     * `$appName` is the name the person saw, so a name that changed again since then is refused
     * rather than kept unseen. A link that is not held has nothing to keep.
     *
     * @return Result<array{added: int, removed: int}>
     */
    public function keepName(int $mappingId, string $appName): Result
    {
        $outcome = $this->transaction->run(function () use ($mappingId, $appName): Result {
            /* sql-identifier: HeldTagLink builds the held test from the literal alias it is given */
            $row = $this->runner->fetchOne(
                'SELECT m.remote_key, c.name AS connection_name, ' . HeldTagLink::columnsSql('m') . '
                   FROM tag_mappings m JOIN connections c ON c.id = m.connection_id
                  WHERE m.id = :id',
                [':id' => [$mappingId, SQLITE3_INTEGER]],
                'held link before keeping',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($row->isFailure()) {
                return $row;
            }
            $link = $row->getValue();
            $current = RowCast::string($link['app_name'] ?? null);
            if ($link !== null && RowCast::bool($link['app_gone'] ?? null)) {
                return Result::invalidArgumentFailure(sprintf(
                    '%s no longer has tag %s, so there is no new name to keep. Link another connection tag instead.',
                    RowCast::string($link['connection_name'] ?? null),
                    RowCast::string($link['remote_key'] ?? null),
                ));
            }
            if ($link === null || $current === '') {
                return Result::invalidArgumentFailure('This link changed. Open the tag again.');
            }
            if ($current !== $appName) {
                return Result::invalidArgumentFailure(sprintf(
                    '%s now names tag %s “%s”. Open the tag again to see it.',
                    RowCast::string($link['connection_name'] ?? null),
                    RowCast::string($link['remote_key'] ?? null),
                    $current,
                ));
            }

            $kept = $this->runner->execute(
                'UPDATE tag_mappings SET remote_name = :remote_name, updated_at = :updated_at WHERE id = :id',
                [
                    ':remote_name' => [$current, SQLITE3_TEXT],
                    ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                    ':id' => [$mappingId, SQLITE3_INTEGER],
                ],
                'keep link name',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($kept->isFailure()) {
                return $kept;
            }

            // What the link confirmed was about the tag its id named before, so the kept link is
            // read as a new one.
            return $this->sends->forgetMapping($mappingId);
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The link could not be kept.')->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($outcome->isFailure()) {
            return $outcome->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $pulled = $this->reads->readTags(null, [$mappingId]);
        if ($pulled->isFailure()) {
            return $pulled;
        }

        return Result::successWithArray(
            ['added' => $pulled->getValue()['added'], 'removed' => $pulled->getValue()['removed']],
            sprintf('Link kept as %s.', LogText::name($appName)),
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Sets whether a link only pulls or also pushes. The pulled assignments stay, because
     * both directions pull. Leaving Both Ways drops the link's queued pushes, which would
     * otherwise wait as owed pushes for a link that no longer sends them.
     *
     * @return Result<int> links changed
     */
    public function setDirection(int $mappingId, string $direction): Result
    {
        if (!in_array($direction, self::DIRECTIONS, true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose Pull or *Both Ways*.'))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $outcome = $this->transaction->run(fn(): Result => $this->changeDirection($mappingId, $direction));

        return $outcome instanceof Result
            ? $outcome->withCategory(LogCategory::forClass(self::CATEGORY))
            : Result::databaseFailure('The link direction transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Makes a link send its tag to the app: Both Ways unless it only sends already, and on.
     *
     * @return Result<int> links changed
     */
    public function enableToSend(int $mappingId): Result
    {
        $outcome = $this->transaction->run(function () use ($mappingId): Result {
            $current = $this->runner->fetchOne(
                'SELECT direction FROM tag_mappings WHERE id = :id',
                [':id' => [$mappingId, SQLITE3_INTEGER]],
                'link before sending',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($current->isFailure()) {
                return $current;
            }
            if ($current->getValue() === null) {
                return Result::invalidArgumentFailure('This link no longer exists.');
            }
            $direction = RowCast::string($current->getValue()['direction'] ?? null) === 'outbound' ? 'outbound' : 'bidirectional';

            return $this->runner->execute(
                'UPDATE tag_mappings SET direction = :direction, enabled = 1, updated_at = :updated_at
                  WHERE id = :id AND (direction IS NOT :direction OR enabled IS NOT 1)',
                [
                    ':direction' => [$direction, SQLITE3_TEXT],
                    ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                    ':id' => [$mappingId, SQLITE3_INTEGER],
                ],
                'link sends',
                LogCategory::forClass(self::CATEGORY),
            );
        });

        return $outcome instanceof Result
            ? $outcome->withCategory(LogCategory::forClass(self::CATEGORY))
            : Result::databaseFailure('The link could not be set to send.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Changes selected links of one app atomically and refuses a stale or foreign link.
     *
     * @param list<int> $mappingIds
     * @return Result<int>
     */
    public function setDirectionsForConnection(int $connectionId, array $mappingIds, string $direction): Result
    {
        $mappingIds = array_values(array_unique(array_filter($mappingIds, static fn(int $id): bool => $id > 0)));
        if ($connectionId <= 0 || $mappingIds === [] || !in_array($direction, self::DIRECTIONS, true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose links and Pull or *Both Ways*.'))->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $outcome = $this->transaction->run(function () use ($connectionId, $mappingIds, $direction): Result {
            $changed = 0;
            foreach ($mappingIds as $mappingId) {
                $result = $this->changeDirection($mappingId, $direction, $connectionId);
                if ($result->isFailure()) {
                    return $result;
                }
                $changed += $result->getValue();
            }

            return Result::successWithInt($changed, $changed === 0 ? 'The selected links already had that direction.' : sprintf('Direction set for %s.', CountFormatter::withNoun($changed, 'link', 'links')), $changed === 0 ? LogLevel::Debug : LogLevel::Info);
        });

        return $outcome instanceof Result
            ? $outcome->withCategory(LogCategory::forClass(self::CATEGORY))
            : Result::databaseFailure('The link direction transaction could not be completed.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<int> */
    private function changeDirection(int $mappingId, string $direction, ?int $connectionId = null): Result
    {
        $current = $this->runner->fetchOne(
            'SELECT direction, connection_id FROM tag_mappings WHERE id = :id',
            [':id' => [$mappingId, SQLITE3_INTEGER]],
            'link direction before change',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($current->isFailure()) {
            return $current;
        }
        if ($current->getValue() === null) {
            return Result::invalidArgumentFailure('This link no longer exists.');
        }
        if ($connectionId !== null
            && RowCast::int($current->getValue()['connection_id'] ?? null) !== $connectionId) {
            return Result::invalidArgumentFailure('A selected link no longer belongs to this connection. Reload and try again.');
        }
        if (RowCast::string($current->getValue()['direction'] ?? null) === $direction) {
            return Result::successWithInt(0, 'Link direction unchanged.', LogLevel::Debug);
        }
        // A link that pulls only sends nothing, so its sends go (decision 5 A of the redesign).
        if ($direction === 'inbound') {
            $dropped = $this->sends->clearForMapping($mappingId);
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        $set = $this->runner->execute(
            'UPDATE tag_mappings SET direction = :direction, updated_at = :updated_at WHERE id = :id',
            [
                ':direction' => [$direction, SQLITE3_TEXT],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                ':id' => [$mappingId, SQLITE3_INTEGER],
            ],
            'set link direction',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($set->isFailure() || $direction === 'inbound') {
            return $set;
        }
        // A link that sends now owes what differs.
        $tag = $this->runner->fetchOne('SELECT tag_id FROM tag_mappings WHERE id = :id', [':id' => [$mappingId, SQLITE3_INTEGER]], 'link tag', LogCategory::forClass(self::CATEGORY));
        if ($tag->isFailure()) {
            return $tag;
        }
        $owed = $this->sends->oweTag(RowCast::int($tag->getValue()['tag_id'] ?? null));

        return $owed->isFailure() ? $owed : $set;
    }

    /**
     * Removes the link a new link takes the place of, inside the caller's transaction, refusing
     * one that belongs to another tag or connection.
     *
     * @return Result<int>
     */
    private function removeReplacedLink(int $mappingId, int $tagId, int $connectionId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT tag_id, connection_id FROM tag_mappings WHERE id = :id',
            [':id' => [$mappingId, SQLITE3_INTEGER]],
            'link to replace',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $link = $row->getValue();
        if ($link === null
            || RowCast::int($link['tag_id'] ?? null) !== $tagId
            || RowCast::int($link['connection_id'] ?? null) !== $connectionId) {
            return Result::invalidArgumentFailure('This link changed. Open the tag again.');
        }

        return $this->integration->deleteLinkRows($mappingId);
    }

    /**
     * The catalog key and name of the app tag named `$name` on one connection, compared
     * without letter case, or null when the catalog lacks it. A Plex label is keyed by its
     * name and a Servarr tag by its id.
     *
     * @return Result<array{key: string, name: string}|null>
     */
    private function catalogEntry(int $connectionId, bool $mediaServer, string $name): Result
    {
        $sql = $mediaServer
            ? 'SELECT name AS catalog_key, name FROM mediaserver_labels
                WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id'
            : 'SELECT remote_tag_id AS catalog_key, name FROM mediamanager_tags
                WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = UNICODE_LOWER(:name) ORDER BY id';
        $row = $this->runner->fetchOne(
            $sql,
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':name' => [$name, SQLITE3_TEXT],
            ],
            'connection tag by name',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::success('The linked connection has no tag by that name.', LogLevel::Debug);
        }

        return Result::successWithArray(
            ['key' => RowCast::string($found['catalog_key'] ?? null), 'name' => RowCast::string($found['name'] ?? null)],
            'Connection tag found.',
            LogLevel::Debug,
        );
    }
}
