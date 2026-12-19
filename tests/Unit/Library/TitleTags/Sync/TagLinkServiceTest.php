<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;

/**
 * Linking a tag here to a connection tag by hand, and a link's direction, with two Sonarr instances
 * whose tag 7 is a different tag on each.
 */
final class TagLinkServiceTest extends TestCase
{
    private const string NOW = '2026-09-28 00:00:00';

    private SqliteConnection $db;
    private TagLinkService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($main, $logger, $factory, $transaction, $config);
        $this->service = new TagLinkService(
            $main,
            $logger,
            $factory,
            $fixture->settings,
            $fixture->integration,
            $fixture->tagRepository,
            new TagSkipRepository($main, $logger, $factory),
            $fixture->stack->sends,
            $transaction,
            $fixture->stack->reads,
        );

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr'), (3, 'px', 'Plex', 'plex')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'keep', 'Keep Forever', 'keep forever', 0, '{$now}', '{$now}'),
            (2, 'old', 'Old', 'old', 1, '{$now}', '{$now}')");
        foreach ([10, 11] as $id) {
            $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                VALUES ({$id}, 'Title {$id}', 'title {$id}', '/media/{$id}', 'series', '{$now}', '{$now}')");
        }
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'anime', 1), (2, 'sonarr', '7', 'keep-forever', 1)");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at) VALUES
            (10, 1, 'sonarr', '10', '[7]', '{$now}', '{$now}'),
            (11, 2, 'sonarr', '11', '[7]', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count)
            VALUES (3, 'plex', '41', 'Netflix Movies', 0)");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnAppTagFoundByNameLinksOnItsOwnInstanceAndPullsItsTitles(): void
    {
        $linked = $this->service->link(1, 2, 'Keep-Forever', 'inbound');

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame(['remote_name' => 'keep-forever', 'creates_remote' => false, 'added' => 1], array_diff_key($linked->getValue(), ['mapping_id' => 0]));
        self::assertSame([['2', '7', 'keep-forever', 'inbound', '1']], $this->rows('SELECT connection_id, remote_key, remote_name, direction, tag_id FROM tag_mappings'));
        // Tag 7 on Sonarr A is anime, so only Sonarr B's title carries the tag.
        self::assertSame([['11', '1']], $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'));
    }

    public function testANameTheAppLacksNeedsBothWaysAndIsStoredDashed(): void
    {
        $refused = $this->service->link(1, 1, 'Keep Forever', 'inbound');
        self::assertTrue($refused->isFailure());
        self::assertSame(NameMark::fromStars('Sonarr A has no tag named keep-forever. Choose *Both Ways* to create it there.'), $refused->getMessage());

        $linked = $this->service->link(1, 1, 'Keep Forever', 'bidirectional');

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertTrue($linked->getValue()['creates_remote']);
        self::assertSame([['1', 'keep-forever', 'keep-forever', 'bidirectional']], $this->rows('SELECT connection_id, remote_key, remote_name, direction FROM tag_mappings'));
        self::assertSame([], $this->rows('SELECT media_title_id FROM media_title_tags'));
    }

    /**
     * A name of digits alone that the app lacks names a tag still to be made, so the link is
     * neither refused as tag 7's nor linked to it, and pulls none of tag 7's titles.
     */
    public function testADigitOnlyNameTheAppLacksIsNeverTakenForATagNumber(): void
    {
        $refused = $this->service->link(1, 1, '7', 'inbound');
        $linked = $this->service->link(1, 1, '7', 'bidirectional');

        self::assertTrue($refused->isFailure());
        self::assertSame(NameMark::fromStars('Sonarr A has no tag named 7. Choose *Both Ways* to create it there.'), $refused->getMessage());
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame(['remote_name' => '7', 'creates_remote' => true, 'added' => 0], array_diff_key($linked->getValue(), ['mapping_id' => 0]));
        self::assertSame([['name:7', '7']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings'));
        self::assertSame([], $this->rows('SELECT media_title_id FROM media_title_tags'));
    }

    public function testAPlexLabelKeepsItsNameAndCase(): void
    {
        $existing = $this->service->link(1, 3, 'netflix movies', 'inbound');
        self::assertTrue($existing->isSuccess(), $existing->getMessage());
        $created = $this->service->link(1, 3, 'Keep Forever', 'bidirectional');
        self::assertTrue($created->isSuccess(), $created->getMessage());

        self::assertSame([['Netflix Movies', 'Netflix Movies'], ['Keep Forever', 'Keep Forever']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings ORDER BY id'));
    }

    public function testLinkingRemovesTheSkipAndRefusesASecondLinkOrAnArchivedTag(): void
    {
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES (1, '7', 'unlinked', '" . self::NOW . "')");

        self::assertTrue($this->service->link(1, 1, 'anime', 'inbound')->isSuccess());
        self::assertSame([], $this->rows('SELECT remote_key FROM tag_remote_skips'));

        $again = $this->service->link(1, 1, 'ANIME', 'inbound');
        self::assertTrue($again->isFailure());
        self::assertSame('This connection tag is already linked. Unlink it from its tag first.', $again->getMessage());
        self::assertSame('Restore the tag before linking it to a connection.', $this->service->link(2, 2, 'keep-forever', 'inbound')->getMessage());
        self::assertSame(NameMark::fromStars('Choose Pull or *Both Ways*.'), $this->service->link(1, 2, 'keep-forever', 'outbound')->getMessage());
        self::assertSame('Name the connection tag to link.', $this->service->link(1, 2, '  ', 'inbound')->getMessage());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings'));
    }

    public function testLeavingBothWaysKeepsThePulledTitlesAndDropsQueuedPushes(): void
    {
        $linked = $this->service->link(1, 2, 'keep-forever', 'bidirectional');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $mappingId = $linked->getValue()['mapping_id'];
        $this->owe($mappingId, 10, self::NOW);

        $same = $this->service->setDirection($mappingId, 'bidirectional');
        self::assertTrue($same->isSuccess(), $same->getMessage());
        self::assertSame(0, $same->getValue());
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));

        $changed = $this->service->setDirection($mappingId, 'inbound');

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame('inbound', $this->db->querySingle('SELECT direction FROM tag_mappings'));
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame([['11', '1']], $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'));
        self::assertSame('This link no longer exists.', $this->service->setDirection(999, 'inbound')->getMessage());
    }

    public function testBulkDirectionRejectsForeignLinksAndRollsBackEarlierChanges(): void
    {
        $first = $this->service->link(1, 2, 'keep-forever', 'bidirectional')->getValue()['mapping_id'];
        $foreign = $this->service->link(1, 1, 'anime', 'bidirectional')->getValue()['mapping_id'];
        $result = $this->service->setDirectionsForConnection(2, [$first, $foreign], 'inbound');

        self::assertTrue($result->isFailure());
        self::assertSame([['bidirectional', 'bidirectional']], $this->rows(
            'SELECT (SELECT direction FROM tag_mappings WHERE id = ' . $first . '), '
            . '(SELECT direction FROM tag_mappings WHERE id = ' . $foreign . ')',
        ));
    }

    /** A renamed remote tag keeps its id and refuses a duplicate link under its new name. */
    public function testRenamedRemoteTagStillOwnsItsExistingLink(): void
    {
        $linked = $this->service->link(1, 1, 'anime', 'bidirectional');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $this->exec("UPDATE mediamanager_tags SET name = 'renamed' WHERE connection_id = 1 AND remote_tag_id = '7'");

        $duplicate = $this->service->link(1, 1, 'RENAMED', 'inbound');
        self::assertTrue($duplicate->isFailure());
        self::assertSame('This connection tag is already linked. Unlink it from its tag first.', $duplicate->getMessage());
        self::assertSame([['1', '7', 'anime', 'bidirectional']], $this->rows('SELECT connection_id, remote_key, remote_name, direction FROM tag_mappings'));
    }

    /**
     * Keep takes the name the app shows now and reads the link as a new one, whose first read
     * removes nothing. A name that changed again since the editor showed it is refused, and so is
     * a link that is not held.
     */
    public function testKeepTakesTheAppsNewNameAndReadsTheLinkAsANewOne(): void
    {
        $linked = $this->service->link(1, 1, 'anime', 'bidirectional');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $mappingId = $linked->getValue()['mapping_id'];
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");
        $this->exec("UPDATE mediamanager_titles SET tags_json = '[]' WHERE media_title_id = 10");

        $stale = $this->service->keepName($mappingId, 'older-decoy');
        $kept = $this->service->keepName($mappingId, 'decoy');
        $again = $this->service->keepName($mappingId, 'decoy');

        self::assertSame(
            [true, 'Sonarr A now names tag 7 “decoy”. Open the tag again to see it.', true, ['removed' => 0], false],
            [$stale->isFailure(), $stale->getMessage(), $kept->isSuccess(), array_intersect_key($kept->getValue(), ['removed' => 0]), $again->isSuccess()],
        );
        self::assertSame([['7', 'decoy']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings'));
        self::assertSame([['10']], $this->rows('SELECT media_title_id FROM media_title_tags'), 'A new link\'s first read removes nothing.');
    }

    /**
     * Linking another connection tag in place of a held link removes the held one, leaves its
     * titles their tag, as unlinking does, and owes nothing to the tag that took its id.
     */
    public function testLinkingAnotherAppTagReplacesTheHeldLink(): void
    {
        $linked = $this->service->link(1, 1, 'anime', 'bidirectional');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $heldId = $linked->getValue()['mapping_id'];
        $this->exec("UPDATE mediamanager_tags SET name = 'decoy' WHERE connection_id = 1 AND remote_tag_id = '7'");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES (1, 'sonarr', '9', 'anime', 0)");

        $foreign = $this->service->link(1, 2, 'anime', 'bidirectional', $heldId);
        $replaced = $this->service->link(1, 1, 'anime', 'bidirectional', $heldId);

        self::assertTrue($foreign->isFailure());
        self::assertSame('This link changed. Open the tag again.', $foreign->getMessage());
        self::assertTrue($replaced->isSuccess(), $replaced->getMessage());
        self::assertSame([['9', 'anime']], $this->rows('SELECT remote_key, remote_name FROM tag_mappings'));
        self::assertSame([['10']], $this->rows('SELECT media_title_id FROM media_title_tags'));
        self::assertSame(
            [['9', '10', 'add']],
            $this->rows('SELECT m.remote_key, r.media_title_id, r.send_operation FROM tag_mapping_titles r JOIN tag_mappings m ON m.id = r.mapping_id WHERE r.send_state IS NOT NULL'),
            'The new link owes the tag the title has here, and nothing goes to tag 7.',
        );
    }

    /** A deleted catalog tag cannot be pulled and its surviving link can stop pushing. */
    public function testDeletedRemoteTagRefusesPullAndAllowsDirectionChange(): void
    {
        $linked = $this->service->link(1, 1, 'anime', 'bidirectional');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $mappingId = $linked->getValue()['mapping_id'];
        $this->exec('DELETE FROM mediamanager_tags WHERE connection_id = 1');
        $this->owe($mappingId, 10, '2026-01-01');

        $pull = $this->service->link(1, 1, 'anime', 'inbound');
        self::assertTrue($pull->isFailure());
        self::assertSame(NameMark::fromStars('Sonarr A has no tag named anime. Choose *Both Ways* to create it there.'), $pull->getMessage());
        $changed = $this->service->setDirection($mappingId, 'inbound');
        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame(1, $changed->getValue());
        self::assertSame([['7', 'inbound']], $this->rows('SELECT remote_key, direction FROM tag_mappings'));
        self::assertSame([], $this->rows('SELECT id FROM tag_mapping_titles WHERE send_state IS NOT NULL'));
        self::assertSame([['10', '1']], $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'));
    }

    /** Bulk changes count distinct links and keep their assignments. */
    public function testBulkDirectionCountsDistinctLinksAndIgnoresNonpositiveIds(): void
    {
        $first = $this->service->link(1, 1, 'anime', 'inbound');
        $second = $this->service->link(1, 1, 'additional', 'bidirectional');
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($second->isSuccess(), $second->getMessage());
        $ids = [$first->getValue()['mapping_id'], $second->getValue()['mapping_id']];

        $changed = $this->service->setDirectionsForConnection(1, [0, ...$ids, $ids[0], -1], 'bidirectional');

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame(1, $changed->getValue());
        self::assertSame([['bidirectional'], ['bidirectional']], $this->rows('SELECT direction FROM tag_mappings ORDER BY id'));
        self::assertSame([['10', '1']], $this->rows('SELECT media_title_id, tag_id FROM media_title_tags'));
        $pulled = $this->service->setDirectionsForConnection(1, $ids, 'inbound');
        self::assertTrue($pulled->isSuccess(), $pulled->getMessage());
        self::assertSame(2, $pulled->getValue());
        $unchanged = $this->service->setDirectionsForConnection(1, $ids, 'inbound');
        self::assertTrue($unchanged->isSuccess(), $unchanged->getMessage());
        self::assertSame(0, $unchanged->getValue());
    }

    /** Invalid bulk requests leave the link direction unchanged. */
    public function testBulkDirectionRefusesInvalidSelections(): void
    {
        $linked = $this->service->link(1, 1, 'anime', 'inbound');
        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        $id = $linked->getValue()['mapping_id'];
        foreach ([[0, [$id], 'bidirectional'], [1, [], 'inbound'], [1, [0, -1], 'inbound'], [1, [$id], 'outbound']] as [$connection, $ids, $direction]) {
            $refused = $this->service->setDirectionsForConnection($connection, $ids, $direction);
            self::assertTrue($refused->isFailure());
            self::assertSame(\App\Core\Models\ResultSubtype::InvalidArgumentFailure, $refused->getSubtype());
            self::assertSame(NameMark::fromStars('Choose links and Pull or *Both Ways*.'), $refused->getMessage());
            self::assertSame([['inbound']], $this->rows('SELECT direction FROM tag_mappings'));
        }
    }

    /** A cleaned Servarr name finds the catalog entry before proposing a remote creation. */
    public function testSpacedNameFindsTheExistingDashedServarrTag(): void
    {
        $linked = $this->service->link(1, 2, '  Keep Forever  ', 'inbound');

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertFalse($linked->getValue()['creates_remote']);
        self::assertSame('keep-forever', $linked->getValue()['remote_name']);
        self::assertSame(1, $linked->getValue()['added']);
        self::assertSame([['2', '7']], $this->rows('SELECT connection_id, remote_key FROM tag_mappings'));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return list<list<string>> */
    private function rows(string $sql): array
    {
        $query = $this->db->query($sql);
        self::assertNotFalse($query);
        $rows = [];
        while (is_array($row = $query->fetchArray(SQLITE3_NUM))) {
            $rows[] = array_map(static fn(mixed $value): string => RowCast::string($value), $row);
        }
        $query->finalize();

        return $rows;
    }

    /** An add the link owes the title, waiting to be sent. */
    private function owe(int $mappingId, int $titleId, string $at): void
    {
        $this->exec("INSERT INTO tag_mapping_titles (mapping_id, media_title_id, confirmed, send_operation, send_state, attempts, available_at)
            VALUES ({$mappingId}, {$titleId}, 0, 'add', 'waiting', 0, '{$at}')
            ON CONFLICT (mapping_id, media_title_id) DO UPDATE SET send_operation = 'add', send_state = 'waiting'");
    }
}
