<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\RuleTagSend;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;

/**
 * The rule dialog's sends: each output tag to each enabled connection that carries tags, the
 * connections the tag editor lists, linked the way the tag editor links, and never to an app
 * whose own auto tagging rule adds the tag.
 */
final class RuleTagSendServiceTest extends TestCase
{
    private const string NOW = '2026-11-26 00:00:00';

    private SqliteConnection $db;
    private RuleTagSendService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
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
        $links = new TagLinkService(
            $main,
            $logger,
            $factory,
            $fixture->settings,
            $fixture->integration,
            $fixture->tagRepository,
            new TagSkipRepository($main, $logger, $factory),
            new TitleTagOwedPushRepository($main, $logger, $factory),
            $transaction,
        );
        $this->service = new RuleTagSendService($main, $logger, $factory, $links, $fixture->settings);

        $now = self::NOW;
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr', 1), (2, 'ra', 'Radarr', 'radarr', 1), (3, 'px', 'Plex', 'plex', 1), (4, 'li', 'Lidarr', 'lidarr', 0)");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, created_at, updated_at) VALUES
            (1, 'anime', 'Anime', 'anime', 0, '{$now}', '{$now}'),
            (2, 'remux', 'Remux', 'remux', 0, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name, title_count) VALUES
            (1, 'sonarr', '7', 'anime', 0), (2, 'radarr', '3', 'remux', 0)");
        $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 1, 'Anime by Genre', 0, '[7]')");
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES (3, 'plex', '41', 'REMUX')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A media server's send uses the tag's label as it is, or the label of that name the server
     * has, and no app rule stops it. The disabled Lidarr has no send.
     */
    public function testEachTagHasASendToEachEnabledConnectionThatCarriesTagsWithWhatItWouldDo(): void
    {
        $sends = $this->service->sends([1, 2]);

        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        self::assertSame([
            ['1:2', 'Anime', 'Radarr', 'anime', true, false, []],
            ['1:1', 'Anime', 'Sonarr A', 'anime', false, false, ['Anime by Genre']],
            ['1:3', 'Anime', 'Plex', 'Anime', true, false, []],
            ['2:2', 'Remux', 'Radarr', 'remux', false, false, []],
            ['2:1', 'Remux', 'Sonarr A', 'remux', true, false, []],
            ['2:3', 'Remux', 'Plex', 'REMUX', false, false, []],
        ], array_map(static fn(RuleTagSend $send): array => [
            $send->key(), $send->tagLabel, $send->connectionName, $send->remoteName, $send->createsRemote, $send->sends(), $send->blockingRules,
        ], $sends->getValue()));
    }

    /**
     * A tag the rule's save makes, such as a starter's tag the library lacks, has a send to each
     * connection by its name, in the place the dialog lists it, and an app rule that adds a tag of
     * that name blocks it as it blocks a saved tag.
     */
    public function testATagTheSaveMakesHasASendToEachConnectionByItsName(): void
    {
        $sends = $this->service->sends([2, RuleTagSend::NEW_TAG_ID], 'Anime');

        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        self::assertSame([
            ['2:2', 'Remux', 'Radarr', 'remux', false, false, []],
            ['2:1', 'Remux', 'Sonarr A', 'remux', true, false, []],
            ['2:3', 'Remux', 'Plex', 'REMUX', false, false, []],
            ['-1:2', 'Anime', 'Radarr', 'anime', true, false, []],
            ['-1:1', 'Anime', 'Sonarr A', 'anime', false, false, ['Anime by Genre']],
            ['-1:3', 'Anime', 'Plex', 'Anime', true, false, []],
        ], array_map(static fn(RuleTagSend $send): array => [
            $send->key(), $send->tagLabel, $send->connectionName, $send->remoteName, $send->createsRemote, $send->sends(), $send->blockingRules,
        ], $sends->getValue()));

        $refused = $this->service->check([RuleTagSend::NEW_TAG_ID], ['-1:1'], 'Anime');
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('“Anime by Genre” adds anime', $refused->getMessage());
        self::assertSame([], $this->service->sends([RuleTagSend::NEW_TAG_ID])->getValue(), 'a new tag with no name has no send');
    }

    /** Any app rule that adds the tag blocks the send, whether or not it also removes it. */
    public function testARuleThatAlsoRemovesBlocksTheSameWay(): void
    {
        $this->exec("UPDATE mediamanager_auto_tag_rules SET remove_automatically = 1");
        $this->exec("INSERT INTO mediamanager_auto_tag_rules (connection_id, remote_rule_id, name, remove_automatically, tag_ids_json)
            VALUES (1, 2, 'Kids', 1, '[9, 7]')");

        $refused = $this->service->check([1], ['1:1']);

        self::assertTrue($refused->isFailure());
        self::assertSame(
            'Anime is not sent to Sonarr A, because its auto tagging rules “Anime by Genre” and “Kids” add anime there. Two rules on one tag would undo each other.',
            $refused->getMessage(),
        );
    }

    public function testABlockedSendIsRefusedBeforeAnythingIsLinked(): void
    {
        $refused = $this->service->check([1, 2], ['2:2', '1:1']);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('“Anime by Genre” adds anime', $refused->getMessage());
        self::assertSame([], $this->rows('SELECT * FROM tag_mappings'));
    }

    public function testCheckingLinksBothWaysAndUncheckingSetsTheLinkToPull(): void
    {
        $sends = $this->service->check([2], ['2:2', '2:1']);
        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        $applied = $this->service->apply($sends->getValue(), ['2:2', '2:1']);

        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame(['started' => 2, 'stopped' => 0], $applied->getValue());
        self::assertSame(
            [['1', 'remux', 'remux', 'bidirectional'], ['2', '3', 'remux', 'bidirectional']],
            $this->rows('SELECT connection_id, remote_key, remote_name, direction FROM tag_mappings ORDER BY connection_id'),
        );

        $again = $this->service->check([2], ['2:1']);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(['started' => 0, 'stopped' => 1], $this->service->apply($again->getValue(), ['2:1'])->getValue());
        self::assertSame([['1', 'bidirectional'], ['2', 'inbound']], $this->rows('SELECT connection_id, direction FROM tag_mappings ORDER BY connection_id'));
    }

    /**
     * A checked Plex box links the tag by its label as it is, Both Ways, to a label Plex has or
     * to one Plex makes with the first title, and a cleared box sets that link to Pull.
     */
    public function testAMediaServerSendLinksTheLabelAsItIsAndAClearedBoxSetsItToPull(): void
    {
        $sends = $this->service->check([1, 2], ['1:3', '2:3']);
        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        self::assertSame(['started' => 2, 'stopped' => 0], $this->service->apply($sends->getValue(), ['1:3', '2:3'])->getValue());
        self::assertSame(
            [['1', 'Anime', 'Anime', 'bidirectional'], ['2', 'REMUX', 'REMUX', 'bidirectional']],
            $this->rows('SELECT tag_id, remote_key, remote_name, direction FROM tag_mappings WHERE connection_id = 3 ORDER BY tag_id'),
        );

        $again = $this->service->check([1, 2], ['2:3']);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(['started' => 0, 'stopped' => 1], $this->service->apply($again->getValue(), ['2:3'])->getValue());
        self::assertSame([['1', 'inbound'], ['2', 'bidirectional']], $this->rows('SELECT tag_id, direction FROM tag_mappings WHERE connection_id = 3 ORDER BY tag_id'));
    }

    public function testAPullLinkIsTurnedToSendAndAnOffLinkIsTurnedOn(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO tag_mappings (connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (2, '3', 'remux', 'inbound', 2, 0, '{$now}', '{$now}')");

        $sends = $this->service->check([2], ['2:2']);
        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        self::assertSame(['started' => 1, 'stopped' => 0], $this->service->apply($sends->getValue(), ['2:2'])->getValue());

        self::assertSame([['bidirectional', '1']], $this->rows('SELECT direction, enabled FROM tag_mappings'));
    }

    /** A link made earlier to a tag an app's rule adds stays as it is, checked or not. */
    public function testAStoppedSendIsNeitherMadeNorChanged(): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO tag_mappings (connection_id, remote_key, remote_name, direction, tag_id, enabled, created_at, updated_at)
            VALUES (1, '7', 'anime', 'bidirectional', 1, 1, '{$now}', '{$now}')");

        $stopped = $this->service->stopped([1]);
        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        self::assertSame(['1:1'], array_map(static fn(RuleTagSend $send): string => $send->key(), $stopped->getValue()));

        $sends = $this->service->check([1], []);
        self::assertTrue($sends->isSuccess(), $sends->getMessage());
        self::assertSame(['started' => 0, 'stopped' => 0], $this->service->apply($sends->getValue(), [])->getValue());
        self::assertSame([['bidirectional']], $this->rows('SELECT direction FROM tag_mappings'));
    }

    public function testNoTagsHaveNoSends(): void
    {
        self::assertSame([], $this->service->sends([])->getValue());
        self::assertSame([], $this->service->sends([0, -3])->getValue());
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
}
