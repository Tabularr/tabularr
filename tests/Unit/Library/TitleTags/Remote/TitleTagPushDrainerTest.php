<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Connections\Registry\Connection;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;

/**
 * The push: what reaches the remote, what happens when it refuses half a chunk, and
 * what the satellite column says afterwards.
 *
 * The fixture is one Sonarr connection carrying two titles, one local tag, and one
 * outbound mapping onto Sonarr tag 208.
 */
final class TitleTagPushDrainerTest extends TestCase
{
    private const string NOW = '2026-01-01 00:00:00';

    private SqliteConnection $db;

    private TitleTagOwedPushRepository $owedPushes;

    private TitleTagPushEnqueuer $enqueuer;

    private TitleTagPushDrainer $drainer;

    private RecordingRemoteTagGateway $gateway;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $this->owedPushes = new TitleTagOwedPushRepository($mainDatabase, $logger, $factory);
        $this->enqueuer = new TitleTagPushEnqueuer($mainDatabase, $logger, $factory, $this->owedPushes);
        $this->gateway = new RecordingRemoteTagGateway();
        $this->drainer = new TitleTagPushDrainer(
            $mainDatabase,
            $logger,
            $factory,
            $this->owedPushes,
            RemoteTagPushFixture::registry($this->gateway),
            new RemoteTagConnectionResolver(
                $mainDatabase,
                $logger,
                $factory,
                StubConnectionRegistry::withTypes('sonarr'),
            ),
            new TitleTagSatelliteMirror($mainDatabase, $logger, $factory),
            $transaction,
            new ResultHandler($logger),
            new \Tests\Support\StubMediaServerPause(),
            RemoteTagPushFixture::satellites($mainDatabase, $logger),
        );

        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAPushReachesTheRemoteAndMirrorsIntoTheSatellite(): void
    {
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll();
        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], $drained->getValue());

        self::assertSame(
            [['operation' => 'add', 'tag' => '208', 'title_ids' => [10], 'connection_id' => 1]],
            $this->gateway->applied,
        );
        self::assertSame([], $this->owedPushRows());
        // The mirror is what stops the next inbound sweep undoing the push.
        self::assertSame('[33,208]', $this->satelliteTags(10));
    }

    /**
     * A push to a paused connection sends nothing and stays owed with the reason, without
     * using up an attempt, because the satellite rows name the earlier server's items.
     */
    public function testAPushToAPausedConnectionWaitsWithoutUsingAnAttempt(): void
    {
        $drainer = $this->drainerLoggingTo(self::createStub(LoggerInterface::class), 'Sonarr answers as another server.');
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], $drained->getValue());
        self::assertSame([], $this->gateway->applied);
        self::assertSame([['mapping_id' => 1, 'media_title_id' => 10, 'operation' => 'add', 'attempts' => 0, 'last_error' => 'Sonarr answers as another server.']], $this->owedPushRows());
    }

    /** An add the remote strips mirrors what it kept, is refused with one warning, and is not sent again. */
    public function testAnAddTheRemoteStripsIsRefusedOnceAndNotSentAgain(): void
    {
        $logger = new SpyLogger();
        $drainer = $this->drainerLoggingTo($logger);
        $this->gateway->reportTagsByTitle = [10 => ['33', '77']];
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $first = $drainer->drainAll();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $refused = $this->owedPushRows();
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        $second = $drainer->drainAll();
        self::assertTrue($second->isSuccess(), $second->getMessage());

        $warning = 'Sonarr removed tag dont-encode from Title 10 again as soon as it was added, usually by an auto tagging rule. The add is not sent again until the tag changes on this title.';
        self::assertSame([
            ['sent' => 0, 'failed' => 0, 'held' => 0],
            [['mapping_id' => 1, 'media_title_id' => 10, 'operation' => 'add', 'attempts' => TitleTagOwedPushRepository::REFUSED_ATTEMPTS, 'last_error' => $warning]],
            ['sent' => 0, 'failed' => 0, 'held' => 0],
            1,
            '[33,77]',
            [$warning],
        ], [
            $first->getValue(),
            $refused,
            $second->getValue(),
            count($this->gateway->applied),
            $this->satelliteTags(10),
            $logger->messagesAt(LogLevel::Warning),
        ]);
        self::assertSame($refused, $this->owedPushRows());
    }

    /**
     * A link whose tag id the catalog now shows under another name sends nothing. The push stays
     * owed with the reason, and the gateway is not asked for the tag at all.
     */
    public function testALinkWhoseCatalogNameChangedSendsNothing(): void
    {
        $this->catalogTag('208', 'decoy');
        $this->owe(10, 'add');

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame([[], [], ['sent' => 0, 'failed' => 0, 'held' => 1]], [$this->gateway->applied, $this->gateway->ensured, $drained->getValue()]);
        $rows = $this->owedPushRows();
        self::assertCount(1, $rows);
        self::assertSame(0, $rows[0]['attempts']);
        self::assertStringContainsString('“decoy”', $rows[0]['last_error']);
        self::assertStringContainsString('“dont-encode”', $rows[0]['last_error']);
    }

    /**
     * The app answering another name for the id at push time holds the link before the catalog
     * knows. The name goes into the catalog, and one warning names the connection, the id, and
     * both names, however often the drain runs.
     */
    public function testANameTheAppAnswersAtPushTimeHoldsTheLinkWithOneWarning(): void
    {
        $logger = new SpyLogger();
        $drainer = $this->drainerLoggingTo($logger);
        $this->catalogTag('208', 'dont-encode');
        $this->gateway->labelsByKey = ['208' => 'decoy'];
        $this->owe(10, 'add');

        $first = $drainer->drainAll();
        self::assertTrue($this->db->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01 00:00:00'"));
        $second = $drainer->drainAll();

        self::assertSame([['sent' => 0, 'failed' => 0, 'held' => 1], ['sent' => 0, 'failed' => 0, 'held' => 1], [], 'decoy'], [
            $first->getValue(),
            $second->getValue(),
            $this->gateway->applied,
            $this->catalogName('208'),
        ]);
        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertSame(
            'The dont-encode link to Sonarr stopped sending and pulling, because Sonarr now names tag 208 “decoy” instead of “dont-encode”. Keep the link under the new name or link another connection tag in the tag editor.',
            $warnings[0],
        );
    }

    /**
     * A link whose tag number left a catalog that still lists other tags may name a tag of
     * another app at the same address, so it sends nothing, and the push stays owed with the
     * reason, without asking the app for the tag.
     */
    public function testALinkWhoseTagNumberLeftTheCatalogSendsNothing(): void
    {
        $this->catalogTag('300', 'other');
        $this->owe(10, 'add');

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame([[], [], ['sent' => 0, 'failed' => 0, 'held' => 1]], [$this->gateway->applied, $this->gateway->ensured, $drained->getValue()]);
        $rows = $this->owedPushRows();
        self::assertSame(0, $rows[0]['attempts']);
        self::assertSame(
            'The dont-encode link to Sonarr stopped sending and pulling, because Sonarr no longer has tag 208 “dont-encode”. Link another connection tag in the tag editor, or unlink it there.',
            $rows[0]['last_error'],
        );
    }

    /**
     * An app that answered two tag refreshes in a row with no tags at all has lost tag 208, so
     * its link sends nothing and its pushes wait with the reason, where one such answer still
     * lets the push try.
     */
    public function testALinkOfAnAppThatAnsweredTwiceWithNoTagsSendsNothing(): void
    {
        $this->owe(10, 'add');
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_empty_tag_catalogs (connection_id, answers, answered_at) VALUES (1, 1, '2026-11-30 00:00:00')"));

        $tried = $this->drainer->drainAll();
        self::assertTrue($tried->isSuccess(), $tried->getMessage());
        self::assertNotSame([], $this->gateway->ensured, 'After one empty answer the push still asks the connection.');

        $this->owe(11, 'add');
        $this->gateway->ensured = [];
        self::assertTrue($this->db->exec('UPDATE mediamanager_empty_tag_catalogs SET answers = 2'));
        self::assertTrue($this->db->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01 00:00:00'"));

        $held = $this->drainer->drainAll();

        self::assertTrue($held->isSuccess(), $held->getMessage());
        self::assertSame([], $this->gateway->ensured, 'After the second the connection is not asked.');
        foreach ($this->owedPushRows() as $row) {
            self::assertSame(
                'The dont-encode link to Sonarr stopped sending, because Sonarr answered two tag refreshes in a row with no tags at all, so it no longer has tag 208 “dont-encode”. Link another connection tag in the tag editor once Sonarr has its tags again, or unlink it there.',
                $row['last_error'],
            );
        }
    }

    /**
     * A link made to a tag the app did not have stores the number and the name the app answered
     * once its first push creates or finds the tag, so a later rename in the app holds it.
     */
    public function testTheFirstPushStoresTheTagNumberAndTheAppsName(): void
    {
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET remote_key = 'keep-forever', remote_name = 'keep-forever' WHERE id = 1"));
        $this->gateway->keysByLabel = ['keep-forever' => '209'];
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], $drained->getValue());
        self::assertSame([['', 'keep-forever']], $this->gateway->ensured);
        self::assertSame('209', $this->gateway->applied[0]['tag']);
        self::assertSame([['209', 'keep-forever']], $this->mappingKeys());

        $this->catalogTag('209', 'decoy');
        $this->owe(11, 'add');
        $held = $this->drainer->drainAll();
        self::assertTrue($held->isSuccess(), $held->getMessage());
        self::assertSame(['sent' => 0, 'failed' => 0, 'held' => 1], $held->getValue(), 'A rename in the connection now holds the link.');
    }

    /** A name of digits alone is sent as a name to find or make, and its number is stored after. */
    public function testADigitOnlyNameIsFoundByNameAndStoredByItsNumber(): void
    {
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET remote_key = 'name:7', remote_name = '7' WHERE id = 1"));
        $this->catalogTag('7', 'anime');
        $this->gateway->keysByLabel = ['7' => '210'];
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], $drained->getValue());
        self::assertSame([['', '7']], $this->gateway->ensured);
        self::assertSame('210', $this->gateway->applied[0]['tag']);
        self::assertSame([['210', '7']], $this->mappingKeys());
    }

    /**
     * A tag the first push finds that another link on the connection already holds is not sent
     * to, because two links would then mean one app tag. The push stays owed with the reason.
     */
    public function testTheFirstPushRefusesATagAnotherLinkHolds(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET remote_key = 'keep-forever', remote_name = 'keep-forever' WHERE id = 1"));
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (2, 'other', 'Other', 'other', '', '{$now}', '{$now}')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (2, 'inbound', 1, '209', 'keep-forever', 2, 1, '{$now}', '{$now}')"));
        $this->gateway->keysByLabel = ['keep-forever' => '209'];
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], $drained->getValue());
        self::assertSame([], $this->gateway->applied);
        self::assertSame([['keep-forever', 'keep-forever'], ['209', 'keep-forever']], $this->mappingKeys());
        self::assertSame(
            'Sonarr tag 209 “keep-forever” is already linked to Other here, so dont-encode was not sent to it. Unlink one of the two links in the tag editor.',
            $this->owedPushRows()[0]['last_error'],
        );
    }

    /** @return list<array{string, string}> each link's key and kept name, by id */
    private function mappingKeys(): array
    {
        $result = $this->db->query('SELECT remote_key, remote_name FROM tag_mappings ORDER BY id');
        self::assertNotFalse($result);
        $out = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = [Cast::toString($row['remote_key'] ?? ''), Cast::toString($row['remote_name'] ?? '')];
        }

        return $out;
    }

    /** A new label here is not a new name in the app, so the push goes. */
    public function testARenameHereStillSends(): void
    {
        $this->catalogTag('208', 'dont-encode');
        self::assertTrue($this->db->exec("UPDATE tags SET label = 'Keep Encoded', label_normalized = 'keep encoded' WHERE id = 1"));
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll();

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], $drained->getValue());
    }

    /** The refusal reason names the app, the tag and the title, and says which push is held. */
    public function testTheRefusalReasonNamesWhatIsHeld(): void
    {
        self::assertSame([
            'Sonarr removed tag anime from Some Show again as soon as it was added, usually by an auto tagging rule. The add is not sent again until the tag changes on this title.',
            'Sonarr added tag anime back to Some Show as soon as it was removed, usually by an auto tagging rule. The removal is not sent again until the tag changes on this title.',
        ], [
            TitleTagPushDrainer::refusalReason('Sonarr', 'anime', 'Some Show', RemoteTagOperation::Add),
            TitleTagPushDrainer::refusalReason('Sonarr', 'anime', 'Some Show', RemoteTagOperation::Remove),
        ]);
    }

    /**
     * A copy sends nothing, so a release profile tied to the tag never reaches the series of
     * the other folder. Its row is refused with the folder the remote holds, logged once at
     * info, and its satellite keeps showing the series' tags. The original is sent.
     */
    public function testACopyIsRefusedOnceWithTheFolderTheRemoteHolds(): void
    {
        $logger = new SpyLogger();
        $drainer = $this->drainerLoggingTo($logger);
        $where = 'Sonarr holds series 101 at "/tv/ANIME/Show", which is another folder than "/media/title-10".';
        $this->gateway->heldElsewhere = [10 => $where];
        $this->assignManual(10);
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());

        $first = $drainer->drainAll();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        $second = $drainer->drainAll();
        self::assertTrue($second->isSuccess(), $second->getMessage());

        $reason = 'Adding tag dont-encode was not sent to Sonarr, because Title 10 is a copy. ' . $where . ' Only the title in that folder sends tags to it.';
        self::assertSame([
            ['sent' => 1, 'failed' => 0, 'held' => 0],
            ['sent' => 0, 'failed' => 0, 'held' => 0],
            [[11]],
            [['mapping_id' => 1, 'media_title_id' => 10, 'operation' => 'add', 'attempts' => TitleTagOwedPushRepository::COPY_ATTEMPTS, 'last_error' => $reason]],
            ['[33]', '[44,208]'],
            [$reason],
            [],
        ], [
            $first->getValue(),
            $second->getValue(),
            array_column($this->gateway->applied, 'title_ids'),
            $this->owedPushRows(),
            [$this->satelliteTags(10), $this->satelliteTags(11)],
            $logger->messagesAt(LogLevel::Info),
            $logger->messagesAt(LogLevel::Warning),
        ]);
    }

    /** The reason of a copy names the operation, the tag and the folder the remote holds. */
    public function testTheCopyReasonNamesTheFolderTheRemoteHolds(): void
    {
        self::assertSame(
            'Removing tag anime was not sent to Sonarr, because Some Show is a copy. Sonarr holds series 5 at "/a". Only the title in that folder sends tags to it.',
            TitleTagPushDrainer::copyReason('Sonarr', 'anime', 'Some Show', 'Sonarr holds series 5 at "/a".', RemoteTagOperation::Remove),
        );
    }

    /** A different intent replaces a refused row and is sent. */
    public function testARefusedAddYieldsToARemovalOnceTheTagIsRemovedHere(): void
    {
        $this->gateway->reportTagsByTitle = [10 => ['33']];
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        self::assertTrue($this->drainer->drainAll()->isSuccess());

        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE media_title_id = 10'));
        $this->gateway->reportTagsByTitle = [];
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        $drained = $this->drainer->drainAll();
        self::assertTrue($drained->isSuccess(), $drained->getMessage());

        self::assertSame(
            [['sent' => 1, 'failed' => 0, 'held' => 0], ['add', 'remove'], []],
            [$drained->getValue(), array_column($this->gateway->applied, 'operation'), $this->owedPushRows()],
        );
    }

    /** A removal the remote puts back is refused with the reverse warning and mirrors the kept tag. */
    public function testARemovalTheRemotePutsBackIsRefused(): void
    {
        $logger = new SpyLogger();
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 10"));
        $this->gateway->reportTagsByTitle = [10 => ['33', '208']];
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainerLoggingTo($logger)->drainAll();
        self::assertTrue($drained->isSuccess(), $drained->getMessage());

        self::assertSame([
            ['sent' => 0, 'failed' => 0, 'held' => 0],
            ['remove'],
            TitleTagOwedPushRepository::REFUSED_ATTEMPTS,
            '[33,208]',
            ['Sonarr added tag dont-encode back to Title 10 as soon as it was removed, usually by an auto tagging rule. The removal is not sent again until the tag changes on this title.'],
        ], [
            $drained->getValue(),
            array_column($this->gateway->applied, 'operation'),
            $this->owedPushRows()[0]['attempts'] ?? null,
            $this->satelliteTags(10),
            $logger->messagesAt(LogLevel::Warning),
        ]);
    }

    public function testRemovingTheAssignmentPushesARemoval(): void
    {
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        self::assertTrue($this->drainer->drainAll()->isSuccess());
        $this->gateway->applied = [];

        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE media_title_id = 10'));
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        self::assertTrue($this->drainer->drainAll()->isSuccess());

        // @phpstan-ignore offsetAccess.nonOffsetAccessible, offsetAccess.notFound (the drainer writes applied through the fake gateway, which PHPStan does not follow)
        self::assertSame('remove', $this->gateway->applied[0]['operation']);
        self::assertSame('[33]', $this->satelliteTags(10));
    }

    public function testAPartialRefusalClearsWhatLandedAndKeepsTheRest(): void
    {
        $this->assignManual(10);
        $this->assignManual(11);
        $this->gateway->refuseTitleIds = [11];
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());

        $drained = $this->drainer->drainAll();
        self::assertTrue($drained->isSuccess(), $drained->getMessage());

        // The accepted title is mirrored and its row is gone. The refused one keeps
        // its row with an attempt spent and its satellite value untouched, so a later
        // drain tries again rather than reporting a change that never happened.
        self::assertSame('[33,208]', $this->satelliteTags(10));
        self::assertSame('[44]', $this->satelliteTags(11));

        $rows = $this->owedPushRows();
        self::assertCount(1, $rows);
        self::assertSame(11, $rows[0]['media_title_id']);
        self::assertSame(1, $rows[0]['attempts']);
        self::assertStringContainsString('refused', $rows[0]['last_error']);
    }

    public function testAnAssignmentThisMappingPulledInIsNotPushedBackToIt(): void
    {
        // The echo loop: mapping 1 wrote this row on the way in. It is neither a reason
        // to push the tag back to the connection it came from nor a reason to remove it
        // there, so the mapping owes nothing at all.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             VALUES (10, 1, 'integration', 'mapping:1', '', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        self::assertSame([], $this->owedPushRows());
    }

    public function testATitleNoOwnerAssertsIsRemovedFromTheRemote(): void
    {
        // The other side of the same rule: with nothing asserting the tag locally, a
        // remote that still carries it is out of date.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[33,208]' WHERE media_title_id = 10"));
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        $rows = $this->owedPushRows();

        self::assertCount(1, $rows);
        self::assertSame(RemoteTagOperation::Remove->value, $rows[0]['operation']);
    }

    public function testARemoteThatAlreadyAgreesIsNotQueued(): void
    {
        // Title 10's satellite lacks tag 208 and nothing here asserts it, so a removal would
        // change nothing. Title 11 carries the tag here and its satellite already holds it.
        self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET tags_json = '[44,208]' WHERE media_title_id = 11"));
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());

        self::assertSame([], $this->owedPushRows());
    }

    public function testAQueuedOppositeIntentIsReplacedEvenWhenTheRemoteAgrees(): void
    {
        // A pending add for title 10 would put back a tag removed here, although the satellite
        // already lacks it, so the removal replaces it.
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE media_title_id = 10'));
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        $rows = $this->owedPushRows();

        self::assertCount(1, $rows);
        self::assertSame(RemoteTagOperation::Remove->value, $rows[0]['operation']);
    }

    public function testAnAssignmentFromAnotherMappingIsPushed(): void
    {
        // Same tag, a second outbound mapping on the same connection. The row mapping 1
        // owns is local intent as far as mapping 2 is concerned.
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (2, 'outbound', 1, '209', 'other', 1, 1, '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             VALUES (10, 1, 'integration', 'mapping:1', '', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $byMapping = [];
        foreach ($this->owedPushRows() as $row) {
            $byMapping[$row['mapping_id']] = $row['operation'];
        }
        // Mapping 1 owns the row and owes nothing; mapping 2 reads it as local intent.
        self::assertSame([2 => 'add'], $byMapping);
    }

    public function testAPullOnlyMappingQueuesNothing(): void
    {
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET direction = 'inbound' WHERE id = 1"));
        $this->assignManual(10);

        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        self::assertSame([], $this->owedPushRows());
    }

    public function testATitleTheMappingCannotReachIsNeverQueued(): void
    {
        // Title 12 has no Sonarr satellite row, so the mapping has no id to address it
        // by and the push would go nowhere.
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             VALUES (12, 1, 'manual', 'manual', '', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        self::assertTrue($this->enqueuer->enqueueForTitles([12])->isSuccess());

        self::assertSame([], $this->owedPushRows());
    }

    public function testTheNewestIntentReplacesThePendingOne(): void
    {
        $this->assignManual(10);
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());
        self::assertTrue($this->db->exec('DELETE FROM media_title_tags WHERE media_title_id = 10'));
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $rows = $this->owedPushRows();
        self::assertCount(1, $rows);
        self::assertSame('remove', $rows[0]['operation']);
    }

    public function testDrainAllKeepsClaimingUntilNoPushIsOwed(): void
    {
        // One row per batch. A single bounded drain would leave the second queued, and
        // a difference pass on a large library queues tens of thousands of them.
        $this->assignManual(10);
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());
        self::assertCount(2, $this->owedPushRows());

        $drained = $this->drainer->drainAll(1);

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 2, 'failed' => 0, 'held' => 0], $drained->getValue());
        self::assertSame([], $this->owedPushRows());
        self::assertCount(2, $this->gateway->applied);
    }

    public function testDrainAllReportsEachBatchToItsCaller(): void
    {
        $this->assignManual(10);
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());

        $batches = [];
        $drained = $this->drainer->drainAll(1, static function (int $sent, int $failed) use (&$batches): void {
            $batches[] = [$sent, $failed];
        });
        self::assertTrue($drained->isSuccess(), $drained->getMessage());

        self::assertSame([[1, 0], [1, 0]], $batches);
    }

    public function testDrainAllStopsWhenABatchMakesNoProgress(): void
    {
        // The gateway refuses everything, so every row is marked failed and its
        // available_at moves past now. The next claim comes back empty rather than
        // handing back the same rows forever.
        $this->assignManual(10);
        $this->gateway->refuseTitleIds = [10];
        self::assertTrue($this->enqueuer->enqueueForTitles([10])->isSuccess());

        $drained = $this->drainer->drainAll(1);

        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], $drained->getValue());
        self::assertSame(1, $this->owedPushRows()[0]['attempts']);
    }

    public function testAMappingPushesOnlyToItsOwnInstance(): void
    {
        // Two Sonarr instances and a mapping on the second. Title 10 exists on the first
        // only, so the mapping cannot reach it. Title 11 exists on both and is pushed to
        // the second alone.
        $this->seedSecondSonarr();
        $drainer = $this->drainerForBothSonarrs();
        $this->assignManual(10);
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([10, 11])->isSuccess());

        $drained = $drainer->drainAll();
        self::assertTrue($drained->isSuccess(), $drained->getMessage());
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], $drained->getValue());

        self::assertSame([], $this->owedPushRows());
        self::assertSame(
            [['operation' => 'add', 'tag' => '208', 'title_ids' => [11], 'connection_id' => 2]],
            $this->gateway->applied,
        );
        self::assertSame('[33]', $this->satelliteTags(10));
    }

    public function testATitleItsConnectionDoesNotHoldHasItsRowDropped(): void
    {
        // Title 12 has no Servarr satellite row on the mapping's instance. The mapping
        // cannot address it, so the row goes rather than being retried, which is what
        // itemsFor() has always claimed.
        $this->seedSecondSonarr();
        $drainer = $this->drainerForBothSonarrs();
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes
                (mapping_id, media_title_id, operation, attempts, last_error, available_at, created_at, updated_at)
             VALUES (2, 12, 'add', 0, NULL, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        self::assertTrue($drainer->drainAll()->isSuccess());

        self::assertSame([], $this->owedPushRows());
        self::assertSame([], $this->gateway->applied);
    }

    public function testARefusalOnOneInstanceKeepsOnlyThatInstancesRowQueued(): void
    {
        // Title 11 lives on both instances and each has its own mapping. The gateway
        // refuses it on the second, so that mapping's row stays queued and the first
        // mapping's row clears.
        $this->seedSecondSonarr();
        self::assertTrue($this->db->exec('UPDATE tag_mappings SET enabled = 1 WHERE id = 1'));
        $drainer = $this->drainerForBothSonarrs();
        $this->gateway->refuseOnConnectionIds = [2];
        $this->assignManual(11);
        self::assertTrue($this->enqueuer->enqueueForTitles([11])->isSuccess());

        self::assertTrue($drainer->drainAll()->isSuccess());

        $rows = $this->owedPushRows();
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]['mapping_id']);
        self::assertSame(11, $rows[0]['media_title_id']);
        self::assertSame(1, $rows[0]['attempts']);
    }

    /** A second Sonarr instance, a row for title 11 on it, and a mapping on it for its own tag 208. */
    private function seedSecondSonarr(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec("UPDATE tag_mappings SET enabled = 0 WHERE id = 1"));
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (2, 'sonarr-b', 'Sonarr B', 'sonarr', 1, NULL, 'localhost', 2, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (11, 2, 202, '[]', '{$now}', '{$now}', 'sonarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (2, 'outbound', 2, '208', 'dont-encode', 1, 1, '{$now}', '{$now}')",
        ));
    }

    /** The fixture's drainer, logging its own lines to `$logger`. */
    private function drainerLoggingTo(LoggerInterface $logger, string $paused = ''): TitleTagPushDrainer
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $quiet = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new TitleTagPushDrainer(
            $mainDatabase,
            $logger,
            $factory,
            $this->owedPushes,
            RemoteTagPushFixture::registry($this->gateway),
            new RemoteTagConnectionResolver($mainDatabase, $quiet, $factory, StubConnectionRegistry::withTypes('sonarr')),
            new TitleTagSatelliteMirror($mainDatabase, $quiet, $factory),
            new MediaWriteTransaction($mainDatabase, $quiet, $factory),
            new ResultHandler($quiet),
            new \Tests\Support\StubMediaServerPause($paused),
            RemoteTagPushFixture::satellites($mainDatabase, $logger),
        );
    }

    /** A drainer whose registry serves both Sonarr connections. */
    private function drainerForBothSonarrs(): TitleTagPushDrainer
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();

        return new TitleTagPushDrainer(
            $mainDatabase,
            $logger,
            $factory,
            $this->owedPushes,
            RemoteTagPushFixture::registry($this->gateway),
            new RemoteTagConnectionResolver(
                $mainDatabase,
                $logger,
                $factory,
                StubConnectionRegistry::of([
                    StubConnectionRegistry::connection('sonarr'),
                    self::secondSonarrConnection(),
                ]),
            ),
            new TitleTagSatelliteMirror($mainDatabase, $logger, $factory),
            new MediaWriteTransaction($mainDatabase, $logger, $factory),
            new ResultHandler($logger),
            new \Tests\Support\StubMediaServerPause(),
            RemoteTagPushFixture::satellites($mainDatabase, $logger),
        );
    }

    /** The config record whose id matches the `sonarr-b` connections row. */
    private static function secondSonarrConnection(): Connection
    {
        return new Connection(
            id: 'sonarr-b',
            name: 'Sonarr B',
            type: 'sonarr',
            enabled: true,
            address: 'localhost',
            port: 2,
            ssl: false,
            baseUrl: '',
            apiKey: 'test',
            webUrl: '',
        );
    }

    private function assignManual(int $mediaTitleId): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
             VALUES (%d, 1, 'manual', 'manual', '', '%s', '%s')",
            $mediaTitleId,
            self::NOW,
            self::NOW,
        )));
    }

    /** Sonarr's catalog row for one tag id. */
    private function catalogTag(string $remoteTagId, string $name): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '%s', '%s')
             ON CONFLICT (connection_id, remote_tag_id) DO UPDATE SET name = excluded.name",
            $remoteTagId,
            $name,
        )));
    }

    private function catalogName(string $remoteTagId): string
    {
        $result = $this->db->query(sprintf("SELECT name FROM mediamanager_tags WHERE connection_id = 1 AND remote_tag_id = '%s'", $remoteTagId));
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return $row === false ? '' : Cast::toString($row['name'] ?? '');
    }

    /** A push the first link owes, ready now, written the way the enqueuer writes it. */
    private function owe(int $mediaTitleId, string $operation): void
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, available_at, created_at, updated_at)
             VALUES (1, %d, '%s', '2000-01-01 00:00:00', '%s', '%s')",
            $mediaTitleId,
            $operation,
            self::NOW,
            self::NOW,
        )));
    }

    /** @return list<array{mapping_id: int, media_title_id: int, operation: string, attempts: int, last_error: string}> */
    private function owedPushRows(): array
    {
        $result = $this->db->query(
            'SELECT mapping_id, media_title_id, operation, attempts, COALESCE(last_error, \'\') AS last_error
               FROM tag_owed_pushes ORDER BY mapping_id, media_title_id',
        );
        self::assertNotFalse($result);

        $out = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = [
                'mapping_id' => Cast::toInt($row['mapping_id'] ?? null),
                'media_title_id' => Cast::toInt($row['media_title_id'] ?? null),
                'operation' => Cast::toString($row['operation'] ?? ''),
                'attempts' => Cast::toInt($row['attempts'] ?? null),
                'last_error' => Cast::toString($row['last_error'] ?? ''),
            ];
        }

        return $out;
    }

    private function satelliteTags(int $mediaTitleId): string
    {
        $result = $this->db->query(sprintf(
            'SELECT tags_json FROM mediamanager_titles WHERE media_title_id = %d AND connection_id = 1',
            $mediaTitleId,
        ));
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);

        return Cast::toString($row['tags_json'] ?? '');
    }

    private function seed(): void
    {
        $now = self::NOW;
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'dont-encode', 'dont-encode', 'dont-encode', '', '{$now}', '{$now}')",
        ));
        // config_key matches StubConnectionRegistry's connection id for the type.
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        foreach ([10, 11, 12] as $titleId) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at)
                 VALUES (%d, 'Title %d', 'title %d', '/media/title-%d', 'series', '%s', '%s')",
                $titleId,
                $titleId,
                $titleId,
                $titleId,
                $now,
                $now,
            )));
        }
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, remote_id, tags_json, created_at, updated_at, service)
             VALUES (10, 1, 101, '[33]', '{$now}', '{$now}', 'sonarr'),
                    (11, 1, 102, '[44]', '{$now}', '{$now}', 'sonarr')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (1, 'outbound', 1, '208', 'dont-encode', 1, 1, '{$now}', '{$now}')",
        ));
    }
}
