<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\ConnectionUseOwedMerges;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\TypeChangeOwedMerges;
use App\Library\Owed\OwedWorkLedger;
use Tests\Support\SeriesTextDatabaseTest;

/**
 * Turning a metadata provider, media manager, or media server connection on or off, deleting it, or
 * bringing it back records the connection in the transaction of the change, and the next repayment
 * owes a merge of every title it holds a row of and stores what the next connection that is on
 * gives, with no request to any of them.
 *
 * Some Show is held by TMDB connection 3 and by a newer TMDB connection 6, and its own choices put
 * TMDB first, so its stored name is the name of the TMDB row the merge reads. Sonarr connection 7
 * holds Other Show with a certification no other source gives, beside TheTVDB, and Plex connection 8
 * holds only an episode of Some Show.
 */
final class ConnectionUseOwedMergesTest extends SeriesTextDatabaseTest
{
    private MediaTitleOwedMergeRepository $owed;

    private ConnectionRepository $connections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'tmdb-6', 'New TMDB', 'themoviedb')");
        $this->provider(1, 6, 'themoviedb', 'Some Show on the new TMDB', 'New plot', ownKey: 0);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'sonarr-7', 'Sonarr', 'sonarr'), (8, 'plex-8', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, certification, created_at, updated_at)
            VALUES (2, 7, 'sonarr', 'Other Show', 'TV-MA', '" . self::NOW . "', '" . self::NOW . "')");
        $this->provider(2, self::TVDB, 'thetvdb', 'Other Show', 'TheTVDB plot', ownKey: 0);
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, title, created_at, updated_at)
            VALUES (" . $this->entryId(1, 1, 1) . ", 8, 'plex', 'Plex name', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");
        $this->owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->connections = new ConnectionRepository(
            $this->main,
            $this->factory,
            $this->logger,
            new TypeChangeOwedMerges($this->owed),
            new ConnectionDataClearRepository($this->main, $this->logger, $this->factory),
            new ConnectionUseOwedMerges($this->owed),
        );
        $this->sync(lowerOn: true);
        $this->merge()->mergeTitles([1, 2])->log(new ResultHandler($this->logger));
        $this->repay();
    }

    public function testTurningTheLowerConnectionOffAndOnMergesItsTitlesAgain(): void
    {
        self::assertSame('Some Show on TMDB', $this->storedName());

        $this->sync(lowerOn: false);
        $this->oweRecorded();
        self::assertSame([1 => 0], $this->debts(), 'Only the title the connection holds owes a plain merge.');
        $this->repay();
        self::assertSame('Some Show on the new TMDB', $this->storedName());
        self::assertSame([], $this->debts());

        $this->sync(lowerOn: true);
        $this->repay();
        self::assertSame('Some Show on TMDB', $this->storedName());
    }

    public function testDeletingTheLowerConnectionMergesItsTitlesAgain(): void
    {
        $this->sync(lowerOn: true, deleted: ['tmdb-3']);
        $this->oweRecorded();
        self::assertSame([1 => 0], $this->debts());
        $this->repay();

        self::assertSame('Some Show on the new TMDB', $this->storedName());
    }

    /**
     * A Sonarr connection turned off owes the one title it holds a plain merge, which stores what the
     * sources in use give, and turning it on again gives its values back with no request to it.
     */
    public function testTurningAMediaManagerOffAndOnMergesItsTitlesAgain(): void
    {
        self::assertSame('TV-MA', $this->certification(2));

        $this->sync(lowerOn: true, sonarrOn: false);
        $this->oweRecorded();
        self::assertSame([2 => 0], $this->debts(), 'Only the title Sonarr holds owes a plain merge.');
        $this->repay();
        self::assertNull($this->certification(2));

        $this->sync(lowerOn: true);
        $this->oweRecorded();
        self::assertSame([2 => 0], $this->debts());
        $this->repay();
        self::assertSame('TV-MA', $this->certification(2));
    }

    /** A Plex connection that holds only an episode of a title owes that title a merge when it is turned off. */
    public function testTurningAMediaServerOffOwesTheTitlesOfItsEpisodes(): void
    {
        $this->sync(lowerOn: true, plexOn: false);
        $this->oweRecorded();

        self::assertSame([1 => 0], $this->debts());
    }

    /**
     * The save records only the connection, so it writes one row however many titles the
     * connection holds, and the titles owe their merge once a repayment reads the record.
     */
    public function testTheSaveRecordsOnlyTheConnection(): void
    {
        $this->sync(lowerOn: false, sonarrOn: false);

        self::assertSame([], $this->debts(), 'The save owes no title a merge itself.');
        self::assertSame([3, 7], $this->recorded());
        self::assertTrue($this->owed->anyOwed()->getValue(), 'A recorded connection is something waiting for a merge.');
        self::assertTrue($this->owed->anyConnectionRecorded()->getValue());

        $this->repay();
        self::assertSame([], $this->recorded(), 'The repayment reads the record and settles it.');
        self::assertSame([], $this->debts());
        self::assertSame('Some Show on the new TMDB', $this->storedName());
        self::assertNull($this->certification(2));
        self::assertFalse($this->owed->anyOwed()->getValue());
    }

    /**
     * A connection turned off and on again before a repayment reads its record keeps one record,
     * and its titles are merged once under the state the second change left.
     */
    public function testAConnectionTurnedOffAndOnBeforeTheRunKeepsOneRecord(): void
    {
        $this->sync(lowerOn: false);
        $this->sync(lowerOn: true);

        self::assertSame([3], $this->recorded());
        $this->repay();
        self::assertSame('Some Show on TMDB', $this->storedName());
        self::assertSame([], $this->recorded());
    }

    /**
     * A connection changed again while a repayment owes its titles stays recorded, because what
     * the repayment owed may be merged under the state before the second change, so the next
     * repayment owes its titles again.
     */
    public function testAConnectionChangedAgainWhileItsTitlesAreOwedStaysRecorded(): void
    {
        $this->sync(lowerOn: false);
        // The first title the repayment owes stands for the moment a second save records the
        // connection again, between the repayment's read of the record and its settling.
        $this->exec('CREATE TEMP TABLE changed_again (done INTEGER)');
        $this->exec("CREATE TEMP TRIGGER change_again AFTER INSERT ON main.scan_owed_work_items
            WHEN NEW.reason = 'title-merge' AND NOT EXISTS (SELECT 1 FROM changed_again)
            BEGIN
                INSERT INTO changed_again VALUES (1);
                UPDATE connections SET enabled = 1 WHERE config_key = 'tmdb-3';
            END");
        $this->exec("CREATE TEMP TRIGGER record_again AFTER UPDATE OF enabled ON connections
            BEGIN
                DELETE FROM owed_connection_title_merges WHERE connection_id = NEW.id;
                INSERT INTO owed_connection_title_merges (connection_id) VALUES (NEW.id);
            END");

        $owed = $this->owed->oweRecordedConnections();
        self::assertTrue($owed->isSuccess(), $owed->getMessage());

        self::assertSame([1 => 0], $this->debts());
        self::assertSame([3], $this->recorded(), 'The record of the second change stays for the next repayment.');
    }

    /**
     * A connection that holds no title row, such as one a save adds, is not recorded, so the save
     * leaves nothing waiting and queues no run.
     */
    public function testAConnectionThatHoldsNoTitleIsNotRecorded(): void
    {
        $this->exec('DELETE FROM mediamanager_titles WHERE connection_id = 7');

        $this->sync(lowerOn: true, sonarrOn: false);

        self::assertSame([], $this->recorded());
        self::assertFalse($this->owed->anyOwed()->getValue(), 'Nothing waits, so the save asks for no run.');
    }

    /** A connection recorded while it held titles, which it no longer holds, is settled with nothing owed. */
    public function testAConnectionThatHoldsNothingIsSettledWithNothingOwed(): void
    {
        $this->exec("INSERT INTO owed_connection_title_merges (connection_id) VALUES (4)");
        $this->exec('DELETE FROM metadataprovider_titles WHERE connection_id = 4');

        $owed = $this->owed->oweRecordedConnections();

        self::assertTrue($owed->isSuccess(), $owed->getMessage());
        self::assertSame(0, $owed->getValue());
        self::assertSame([], $this->recorded());
        self::assertSame([], $this->debts());
    }

    /** A connection whose type changes owes the titles its provider rows named, before they go. */
    public function testAProviderConnectionWhoseTypeChangesOwesItsTitles(): void
    {
        self::assertTrue((new TypeChangeOwedMerges($this->owed))->purgeConnection(6)->isSuccess());

        self::assertSame([1 => 1], $this->debts());
    }

    /** @param list<string> $deleted */
    private function sync(bool $lowerOn, array $deleted = [], bool $sonarrOn = true, bool $plexOn = true): void
    {
        $all = [
            new Connection('tmdb-3', 'TMDB', 'themoviedb', $lowerOn, '', 0, false, '', '', ''),
            new Connection('tvdb-4', 'TheTVDB', 'thetvdb', true, '', 0, false, '', '', ''),
            new Connection('tmdb-6', 'New TMDB', 'themoviedb', true, '', 0, false, '', '', ''),
            new Connection('sonarr-7', 'Sonarr', 'sonarr', $sonarrOn, '', 0, false, '', '', ''),
            new Connection('plex-8', 'Plex', 'plex', $plexOn, '', 0, false, '', '', ''),
        ];
        $kept = array_values(array_filter($all, static fn(Connection $connection): bool => !in_array($connection->id, $deleted, true)));
        $synced = $this->connections->syncFromConfig($kept, $deleted);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
    }

    private function oweRecorded(): void
    {
        $owed = $this->owed->oweRecordedConnections();
        self::assertTrue($owed->isSuccess(), $owed->getMessage());
    }

    /** @return list<int> The connections recorded as turned on or off, whose titles a repayment owes a merge. */
    private function recorded(): array
    {
        return array_map(static fn(array $row): int => RowCast::int($row['connection_id']), $this->rows('SELECT connection_id FROM owed_connection_title_merges ORDER BY connection_id'));
    }

    private function repay(): void
    {
        $repaid = (new MediaTitleOwedMerges($this->owed, $this->merge()))->repay();
        self::assertTrue($repaid->isSuccess(), $repaid->getMessage());
    }

    private function certification(int $titleId): ?string
    {
        $certification = $this->rows('SELECT certification FROM media_title_details WHERE media_title_id = ' . $titleId)[0]['certification'] ?? null;

        return is_string($certification) ? $certification : null;
    }

    private function storedName(): ?string
    {
        $name = $this->rows('SELECT title FROM media_titles WHERE id = 1')[0]['title'] ?? null;

        return is_string($name) ? $name : null;
    }

    /** @return array<int, int> What each owed title owes: 1 where data went, 0 for a plain merge. */
    private function debts(): array
    {
        $debts = [];
        foreach ($this->rows('SELECT media_title_id, data_went FROM owed_title_merges ORDER BY media_title_id') as $row) {
            $debts[RowCast::int($row['media_title_id'])] = RowCast::int($row['data_went']);
        }

        return $debts;
    }
}
