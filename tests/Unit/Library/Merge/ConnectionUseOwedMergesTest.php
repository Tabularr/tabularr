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
use Tests\Support\SeriesTextDatabaseTest;

/**
 * Turning a metadata provider, media manager, or media server connection on or off, deleting it, or
 * bringing it back owes a merge of every title it holds a row of, in the transaction of the change,
 * and repaying the debt stores what the next connection that is on gives, with no request to any of
 * them.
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
        $this->owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory);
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
        self::assertSame([2 => 0], $this->debts(), 'Only the title Sonarr holds owes a plain merge.');
        $this->repay();
        self::assertNull($this->certification(2));

        $this->sync(lowerOn: true);
        self::assertSame([2 => 0], $this->debts());
        $this->repay();
        self::assertSame('TV-MA', $this->certification(2));
    }

    /** A Plex connection that holds only an episode of a title owes that title a merge when it is turned off. */
    public function testTurningAMediaServerOffOwesTheTitlesOfItsEpisodes(): void
    {
        $this->sync(lowerOn: true, plexOn: false);

        self::assertSame([1 => 0], $this->debts());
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
        foreach ($this->rows('SELECT media_title_id, data_went FROM media_title_owed_merges ORDER BY media_title_id') as $row) {
            $debts[RowCast::int($row['media_title_id'])] = RowCast::int($row['data_went']);
        }

        return $debts;
    }
}
