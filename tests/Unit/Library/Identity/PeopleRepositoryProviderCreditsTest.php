<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\AppSettingsRepository;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * The credits a metadata provider writes into `media_title_people`: taken only by a title no
 * other source credits, replaced by Plex when Plex lists people, and deleted with the people only
 * they named once they outlive the provider's row or the keep limit.
 */
final class PeopleRepositoryProviderCreditsTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-11-13 12:00:00';
    private const string LATER = '2026-11-14 12:00:00';
    private const string OLD = '2026-04-01 12:00:00';
    private const string CUTOFF = '2026-05-17 12:00:00';
    private const int CONNECTION = 9;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        foreach ([1, 2] as $titleId) {
            $this->db()->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$titleId}, '/m/{$titleId}', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testATitleNoOtherSourceCreditsTakesTheProvidersCreditsInBillingOrderPerRole(): void
    {
        $written = self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [
            self::credit('Edward Norton', 'actor', 'Narrator', '819', '/norton.jpg'),
            self::credit('Brad Pitt', 'actor', 'Tyler Durden', '287', '/pitt.jpg'),
            self::credit('David Fincher', 'director', '', '7467', ''),
        ], self::NOW));

        self::assertSame(3, $written);
        self::assertSame([
            ['name' => 'Edward Norton', 'role_kind' => 'actor', 'character_name' => 'Narrator', 'sort_order' => 0, 'provider_connection_id' => 9, 'provider_person_id' => '819', 'provider_photo_path' => '/norton.jpg'],
            ['name' => 'Brad Pitt', 'role_kind' => 'actor', 'character_name' => 'Tyler Durden', 'sort_order' => 1, 'provider_connection_id' => 9, 'provider_person_id' => '287', 'provider_photo_path' => '/pitt.jpg'],
            ['name' => 'David Fincher', 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 0, 'provider_connection_id' => 9, 'provider_person_id' => '7467', 'provider_photo_path' => null],
        ], $this->credits(1));
    }

    public function testATitleAnotherSourceCreditsTakesNoProviderCreditsAndLosesTheOldOnes(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor')], self::NOW));
        $plexPerson = $this->people()->findOrCreatePlexPerson('Edward Norton', 'plex-1', null);
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, {$plexPerson}, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "')");

        $written = self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Helena Bonham Carter', 'actor')], self::NOW));

        self::assertSame(0, $written);
        self::assertSame(['Edward Norton'], array_column($this->credits(1), 'name'));
    }

    /**
     * A connection's changed answer replaces its own credits, and the people only the replaced
     * credits named go with them. A person Plex keys, one the new credits name again, and one another
     * connection's credits name stay, and so do that connection's credits.
     */
    public function testAConnectionsNewAnswerTakesThePeopleOnlyItsReplacedCreditsNamed(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit("Shin'ichirou Miki", 'actor'), self::credit('Kouji Yusa', 'actor'), self::credit('Keyed Actor', 'actor'), self::credit('Tomokazu Seki', 'actor')], self::NOW));
        self::ok($this->people()->replaceProviderTitlePeople(1, 10, [self::credit('Tomokazu Seki', 'actor')], self::NOW));
        $this->db()->exec("UPDATE people SET mediaserver_person_key = 'plex-9' WHERE name = 'Keyed Actor'");

        self::assertSame(2, self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Shinichiro Miki', 'actor'), self::credit('Kouji Yusa', 'actor')], self::NOW)));

        self::assertSame([['Shinichiro Miki', 9], ['Tomokazu Seki', 10], ['Kouji Yusa', 9]], array_map(
            static fn(array $row): array => [$row['name'], $row['provider_connection_id']],
            $this->credits(1),
        ));
        self::assertSame(['Keyed Actor', 'Kouji Yusa', 'Shinichiro Miki', 'Tomokazu Seki'], $this->names());
    }

    public function testPlexListingPeopleReplacesTheProvidersCreditsAndListingNoneKeepsThem(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor')], self::NOW));

        self::ok($this->people()->replaceTitlePeople(1, [], self::NOW));
        self::assertSame(['Brad Pitt'], array_column($this->credits(1), 'name'));

        $plexPerson = $this->people()->findOrCreatePlexPerson('Edward Norton', 'plex-1', null);
        self::ok($this->people()->replaceTitlePeople(1, [['person_id' => $plexPerson, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], self::NOW));
        self::assertSame([['name' => 'Edward Norton', 'provider_connection_id' => null]], array_map(
            static fn(array $row): array => ['name' => $row['name'], 'provider_connection_id' => $row['provider_connection_id']],
            $this->credits(1),
        ));
    }

    /**
     * A plain pass never replaces a provider's cast with its own, because refreshing is Scan &
     * Update's job, and a title Plex alone credits still takes Plex's changes.
     */
    public function testAPlainPassKeepsTheProvidersCastAndARefreshReplacesIt(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor'), self::credit('Edward Norton', 'actor')], self::NOW));
        $plexPerson = $this->people()->findOrCreatePlexPerson('Edward Norton', 'plex-1', null);
        $links = [['person_id' => $plexPerson, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]];

        self::assertSame(0, self::ok($this->people()->replaceTitlePeople(1, $links, self::NOW, false)));
        self::assertSame(['Brad Pitt', 'Edward Norton'], array_column($this->credits(1), 'name'));

        self::ok($this->people()->replaceTitlePeople(1, $links, self::NOW));
        self::assertSame([['name' => 'Edward Norton', 'provider_connection_id' => null]], array_map(
            static fn(array $row): array => ['name' => $row['name'], 'provider_connection_id' => $row['provider_connection_id']],
            $this->credits(1),
        ));

        $rival = $this->people()->findOrCreatePlexPerson('Helena Bonham Carter', 'plex-2', null);
        $links[] = ['person_id' => $rival, 'role_kind' => 'actor', 'character_name' => 'Marla', 'sort_order' => 1];
        self::assertSame(1, self::ok($this->people()->replaceTitlePeople(1, $links, self::NOW, false)));
        self::assertSame(['Edward Norton', 'Helena Bonham Carter'], array_column($this->credits(1), 'name'));
    }

    /**
     * Title 1's row answered recently, so only its credit written before the cutoff goes. Title 2
     * has no row from the connection, so its credits go whatever their age. A person whom Plex
     * keys stays, and so does one another credit still names.
     */
    public function testTheExpiryDeletesOldAndOrphanedCreditsAndThePeopleOnlyTheyNamed(): void
    {
        self::assertTrue($this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'tmdb', 'TMDB', 'themoviedb')"));
        self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
            VALUES (1, 9, 'themoviedb', '550', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')"));
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Fresh Actor', 'actor'), self::credit('Shared Actor', 'actor')], self::NOW));
        $this->people()->findOrCreatePlexPerson('Keyed Actor', 'plex-9', null);
        $orphaned = self::ok($this->people()->replaceProviderTitlePeople(2, self::CONNECTION, [self::credit('Orphaned Actor', 'actor'), self::credit('Shared Actor', 'actor'), self::credit('Keyed Actor', 'actor')], self::NOW));
        self::assertSame(3, $orphaned);
        $this->db()->exec("UPDATE media_title_people SET updated_at = '" . self::OLD . "' WHERE media_title_id = 1 AND person_id = (SELECT id FROM people WHERE name = 'Fresh Actor')");

        $deleted = self::ok($this->people()->deleteExpiredProviderCredits(self::CUTOFF, 100));

        self::assertSame(['credits' => 4, 'people' => 2], $deleted);
        self::assertSame(['Shared Actor'], array_column($this->credits(1), 'name'));
        self::assertSame([], $this->credits(2));
        self::assertSame(['Keyed Actor', 'Shared Actor'], $this->names());
        self::assertSame(['credits' => 0, 'people' => 0], self::ok($this->people()->deleteExpiredProviderCredits(self::CUTOFF, 100)));
    }

    public function testADeletedConnectionTakesItsCreditsInBatches(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('One', 'actor'), self::credit('Two', 'actor'), self::credit('Three', 'actor')], self::NOW));
        self::ok($this->people()->replaceProviderTitlePeople(2, 10, [self::credit('Other', 'actor')], self::NOW));

        self::assertSame(['credits' => 2, 'people' => 2], self::ok($this->people()->deleteConnectionProviderCredits(self::CONNECTION, 2)));
        self::assertSame(['credits' => 1, 'people' => 1], self::ok($this->people()->deleteConnectionProviderCredits(self::CONNECTION, 2)));
        self::assertSame(['credits' => 0, 'people' => 0], self::ok($this->people()->deleteConnectionProviderCredits(self::CONNECTION, 2)));
        self::assertSame(['Other'], array_column($this->credits(2), 'name'));
    }

    /**
     * TheTVDB knows no cast of many films TMDB knows one of. On the live server, an empty answer of
     * TheTVDB after TMDB's took TMDB's cast away and left the title with nobody, so an answer without
     * credits takes only its own connection's away.
     */
    public function testAnAnswerWithoutCreditsKeepsAnotherConnectionsCredits(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor')], self::NOW));

        self::assertSame(0, self::ok($this->people()->replaceProviderTitlePeople(1, 8, [], self::NOW)));

        self::assertSame([['name' => 'Brad Pitt', 'provider_connection_id' => self::CONNECTION]], array_map(
            static fn(array $row): array => ['name' => $row['name'], 'provider_connection_id' => $row['provider_connection_id']],
            $this->credits(1),
        ));
        self::assertSame(['Brad Pitt'], $this->names());
    }

    /** A connection whose answer no longer names anybody takes its own credits and the people only they named. */
    public function testAnAnswerWithoutCreditsTakesItsOwnConnectionsCredits(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor')], self::NOW));
        self::assertTrue(self::ok($this->people()->holdsProviderCredits(1, self::CONNECTION)));
        self::assertFalse(self::ok($this->people()->holdsProviderCredits(1, 8)));

        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [], self::NOW));

        self::assertSame([], $this->credits(1));
        self::assertSame([], $this->names());
        self::assertFalse(self::ok($this->people()->holdsProviderCredits(1, self::CONNECTION)));
    }

    /**
     * A title TheTVDB and TMDB both credit keeps each provider's cast, and each pass replaces only its
     * own, so a second Deep Scan & Update of the unchanged title writes no credit row. Before, each
     * pass compared its answer with the other provider's rows, found them different, and replaced them,
     * so both casts were written again on every pass.
     */
    public function testEachProviderKeepsItsOwnCastAndAnUnchangedPassWritesNothing(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (8, 'tvdb-8', 'TVDB', 'thetvdb', 1), (9, 'tmdb-9', 'TMDB', 'themoviedb', 1)");
        $tvdb = [self::credit('Bryan Cranston', 'actor', 'Walter White', '11'), self::credit('Aaron Paul', 'actor', 'Jesse Pinkman', '12')];
        $tmdb = [self::credit('Aaron Paul', 'actor', 'Jesse Pinkman', '84497'), self::credit('Anna Gunn', 'actor', 'Skyler White', '134531'), self::credit('Vince Gilligan', 'writer', '', '66633')];

        self::assertSame(2, self::ok($this->people()->replaceProviderTitlePeople(1, 8, $tvdb, self::NOW)));
        self::assertSame(3, self::ok($this->people()->replaceProviderTitlePeople(1, 9, $tmdb, self::NOW)));
        $stored = $this->rows(1);
        self::assertSame([8, 8, 9, 9, 9], array_column($stored, 'provider_connection_id'), 'Each provider keeps its own cast, Aaron Paul credited once by each.');

        $changes = $this->db()->querySingle('SELECT total_changes()');
        self::assertSame(0, self::ok($this->people()->replaceProviderTitlePeople(1, 8, $tvdb, self::LATER)));
        self::assertSame(0, self::ok($this->people()->replaceProviderTitlePeople(1, 9, $tmdb, self::LATER)));
        self::assertSame($changes, $this->db()->querySingle('SELECT total_changes()'), 'A second pass over the unchanged title writes no credit row.');
        self::assertSame($stored, $this->rows(1));

        self::assertSame(1, self::ok($this->people()->replaceProviderTitlePeople(1, 8, [self::credit('Bryan Cranston', 'actor', 'Walter White', '11')], self::LATER)));
        self::assertSame([8, 9, 9, 9], array_column($this->rows(1), 'provider_connection_id'), "TheTVDB's changed answer replaces its own cast and leaves TMDB's alone.");
    }

    /**
     * The title shows the cast of its main provider, the first provider in Metadata Priority that
     * credits it, which is TheTVDB in the shipped order. A person's own choice of the title's first
     * source and a reordered Metadata Priority change which one that is, and a provider that credits
     * nobody gives way to the next, because TheTVDB knows no cast of many films TMDB knows one of.
     * TheTVDB's connection has the higher id here, so the rank of the provider decides, not the id.
     */
    public function testTheTitleShowsTheCastOfItsMainProvider(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (9, 'tmdb-9', 'TMDB', 'themoviedb', 1), (10, 'tvdb-10', 'TVDB', 'thetvdb', 1)");
        self::ok($this->people()->replaceProviderTitlePeople(1, 9, [self::credit('Anna Gunn', 'actor', 'Skyler White')], self::NOW));
        self::assertSame([['Anna Gunn', 'Skyler White']], $this->shown(1), 'TheTVDB credits nobody, so TMDB, the next provider, gives the cast.');

        self::ok($this->people()->replaceProviderTitlePeople(1, 10, [self::credit('Bryan Cranston', 'actor', 'Walter White')], self::NOW));
        self::assertSame([['Bryan Cranston', 'Walter White']], $this->shown(1), 'TheTVDB comes first in the shipped Metadata Priority.');
        self::assertSame([['Bryan Cranston', 'Walter White']], $this->shownAcrossTitles(1));

        $this->db()->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '" . self::NOW . "')");
        self::assertSame([['Anna Gunn', 'Skyler White']], $this->shown(1), 'A person chose TMDB as the first source of the title.');
        self::assertSame([['Anna Gunn', 'Skyler White']], $this->shownAcrossTitles(1));
        $this->db()->exec('DELETE FROM media_title_metadata_choices');

        $this->db()->exec("UPDATE app_settings SET setting_value = '[\"servarr\",\"nfo\",\"plex\",\"themoviedb\",\"thetvdb\",\"mediainfo\"]' WHERE setting_key = 'metadata.source_precedence'");
        self::assertSame([['Anna Gunn', 'Skyler White']], $this->shown(1), 'Metadata Priority puts TMDB ahead of TheTVDB.');
        self::assertSame([['Anna Gunn', 'Skyler White']], $this->shownAcrossTitles(1));

        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 9');
        self::assertSame([['Bryan Cranston', 'Walter White']], $this->shown(1), 'TMDB is off, so TheTVDB gives the cast.');
        self::assertSame([['Bryan Cranston', 'Walter White']], $this->shownAcrossTitles(1));
    }

    /** @return iterable<string, array{string}> */
    public static function storedPriorities(): iterable
    {
        yield 'TheTVDB not listed, TMDB first' => ['["themoviedb","servarr","nfo","plex"]'];
        yield 'TheTVDB not listed, nothing ahead of it listed' => ['["mediainfo","themoviedb"]'];
        yield 'TMDB not listed, after TheTVDB' => ['["servarr","nfo","plex","thetvdb","mediainfo"]'];
        yield 'TMDB not listed, TheTVDB first' => ['["thetvdb","servarr"]'];
        yield 'neither listed' => ['["servarr","nfo","plex","jellyfin","emby","mediainfo"]'];
        yield 'both listed, TMDB first' => ['["servarr","themoviedb","nfo","plex","thetvdb"]'];
        yield 'both listed, TheTVDB first' => ['["plex","thetvdb","servarr","themoviedb"]'];
    }

    /**
     * The main provider of a title's cast is the first provider in Metadata Priority as the merge
     * completes it, also when the stored order lacks a provider type, as an order saved before a
     * provider type was added does: the missing type goes right after the last listed source the
     * catalog ranks ahead of it, or last when none is listed, so the cast comes from the provider
     * whose name and poster the title shows.
     */
    #[DataProvider('storedPriorities')]
    public function testTheMainProviderIsTheFirstProviderInMetadataPriorityAsTheMergeCompletesIt(string $stored): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (9, 'tmdb-9', 'TMDB', 'themoviedb', 1), (10, 'tvdb-10', 'TVDB', 'thetvdb', 1)");
        self::ok($this->people()->replaceProviderTitlePeople(1, 9, [self::credit('Anna Gunn', 'actor', 'Skyler White')], self::NOW));
        self::ok($this->people()->replaceProviderTitlePeople(1, 10, [self::credit('Bryan Cranston', 'actor', 'Walter White')], self::NOW));
        $this->db()->exec("DELETE FROM app_settings WHERE setting_key = 'metadata.source_precedence'");
        $this->db()->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.source_precedence', '" . $stored . "')");

        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => Json::decodeArrayOrEmpty($stored)]));
        $first = array_values(array_filter(
            (new MetadataSourcePrecedence($settings, self::createStub(ResultHandler::class)))->resolve(),
            static fn(MetadataSource $source): bool => $source->isMetadataProvider(),
        ))[0]->value;
        $expected = $first === 'themoviedb' ? [['Anna Gunn', 'Skyler White']] : [['Bryan Cranston', 'Walter White']];

        self::assertSame($expected, $this->shown(1), 'The merge puts ' . $first . ' first.');
        self::assertSame($expected, $this->shownAcrossTitles(1));
    }

    public function testTheTitlesWithAnotherSourcesCreditAreFound(): void
    {
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor')], self::NOW));
        $plexPerson = $this->people()->findOrCreatePlexPerson('Edward Norton', 'plex-1', null);
        self::ok($this->people()->replaceTitlePeople(2, [['person_id' => $plexPerson, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], self::NOW));

        self::assertSame([2], self::ok($this->people()->titleIdsWithOtherCredits([1, 2, 3])));
    }

    /**
     * A Plex that is turned off gives its title no cast, so TMDB, which is on, writes its own cast beside
     * the Plex cast, and the title shows TMDB's cast while that Plex is off. A person both name, found by
     * name to be one person, is credited once by each. Turned on again, Plex outranks TMDB, so the title
     * shows Plex's cast, and both casts stay stored, so turning Plex off again brings TMDB's back.
     */
    public function testTheProvidersCastIsKeptBesideTheCastOfAPlexThatIsOffAndTheTitleShowsTheOneThatWins(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (4, 'plex-4', 'Plex', 'plex', 1), (9, 'tmdb-9', 'TMDB', 'themoviedb', 1)");
        $norton = $this->people()->findOrCreatePlexPerson('Edward Norton', 'plex-1', null);
        $pitt = $this->people()->findOrCreatePlexPerson('Brad Pitt', 'plex-2', null);
        $plexCast = [
            ['person_id' => $norton, 'role_kind' => 'actor', 'character_name' => 'The Narrator', 'sort_order' => 0],
            ['person_id' => $pitt, 'role_kind' => 'actor', 'character_name' => 'Tyler', 'sort_order' => 1],
        ];
        self::ok($this->people()->replaceTitlePeople(1, $plexCast, self::NOW, serverConnectionId: 4));
        self::assertSame([1], self::ok($this->people()->titleIdsWithOtherCredits([1])), 'Plex is on, so its cast is another source.');

        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 4');
        self::assertSame([], $this->shown(1), 'Plex is off, so the title shows no cast.');
        self::assertSame([], self::ok($this->people()->titleIdsWithOtherCredits([1])), 'The cast of a Plex that is off is no other source, so TMDB is asked for its own.');

        $written = self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [
            self::credit('Brad Pitt', 'actor', 'Tyler Durden', '287'),
            self::credit('Helena Bonham Carter', 'actor', 'Marla Singer', '1283'),
        ], self::NOW));

        self::assertSame(2, $written, 'TMDB writes its whole cast, Brad Pitt included, whom the Plex that is off credits too.');
        self::assertSame([['Brad Pitt', 'Tyler Durden'], ['Helena Bonham Carter', 'Marla Singer']], $this->shown(1));
        self::assertSame(4, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 1'), "Plex's cast stays stored.");

        $this->db()->exec('UPDATE connections SET enabled = 1 WHERE id = 4');
        self::assertSame([['Edward Norton', 'The Narrator'], ['Brad Pitt', 'Tyler']], $this->shown(1), 'Plex is on again and outranks TMDB.');

        $this->db()->exec('UPDATE connections SET enabled = 0 WHERE id = 4');
        self::assertSame([['Brad Pitt', 'Tyler Durden'], ['Helena Bonham Carter', 'Marla Singer']], $this->shown(1), "Plex is off again, and TMDB's cast is back.");
    }

    /**
     * Plex turned on again replaces TMDB's cast on its next Scan & Update, as it does any provider's,
     * and a plain pass keeps both, because a plain scan never replaces another source's cast.
     */
    public function testAPlexTurnedOnAgainReplacesTheProvidersCastOnARefreshOnly(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (4, 'plex-4', 'Plex', 'plex', 0), (9, 'tmdb-9', 'TMDB', 'themoviedb', 1)");
        $pitt = $this->people()->findOrCreatePlexPerson('Brad Pitt', 'plex-2', null);
        $plexCast = [['person_id' => $pitt, 'role_kind' => 'actor', 'character_name' => 'Tyler', 'sort_order' => 0]];
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at, server_connection_id)
            VALUES (1, {$pitt}, 'actor', 'Tyler', 0, '" . self::NOW . "', '" . self::NOW . "', 4)");
        self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Brad Pitt', 'actor', 'Tyler Durden'), self::credit('Meat Loaf', 'actor', 'Bob')], self::NOW));
        $this->db()->exec('UPDATE connections SET enabled = 1 WHERE id = 4');

        self::assertSame(0, self::ok($this->people()->replaceTitlePeople(1, $plexCast, self::NOW, false, 4)), 'A plain pass writes nothing.');
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 1'));

        self::ok($this->people()->replaceTitlePeople(1, $plexCast, self::NOW, true, 4));

        self::assertSame([['name' => 'Brad Pitt', 'role_kind' => 'actor', 'character_name' => 'Tyler', 'sort_order' => 0, 'provider_connection_id' => null, 'provider_person_id' => null, 'provider_photo_path' => null]], $this->credits(1));
    }

    /**
     * A Plex credit that names no connection, as one written before Tabularr recorded which Plex
     * wrote it for a title two Plex servers hold, always counts, so it is another source.
     */
    public function testAPlexCreditThatNamesNoConnectionIsAnotherSource(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (4, 'plex-4', 'Plex', 'plex', 0)");
        $pitt = $this->people()->findOrCreatePlexPerson('Brad Pitt', 'plex-2', null);
        $this->db()->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, server_connection_id)
            VALUES (1, {$pitt}, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', NULL), (2, {$pitt}, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', 4)");

        self::assertSame([1], self::ok($this->people()->titleIdsWithOtherCredits([1, 2])));
        self::assertSame(0, self::ok($this->people()->replaceProviderTitlePeople(1, self::CONNECTION, [self::credit('Meat Loaf', 'actor')], self::NOW)));
        self::assertSame(1, self::ok($this->people()->replaceProviderTitlePeople(2, self::CONNECTION, [self::credit('Meat Loaf', 'actor')], self::NOW)));
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function ok(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return array{name: string, role_kind: string, character_name: string, provider_person_id: string, provider_photo_path: string} */
    private static function credit(string $name, string $role, string $character = '', string $personId = '1', string $photo = ''): array
    {
        return ['name' => $name, 'role_kind' => $role, 'character_name' => $character, 'provider_person_id' => $personId, 'provider_photo_path' => $photo];
    }

    /** @return list<array<string, mixed>> */
    private function credits(int $titleId): array
    {
        $result = $this->db()->query(
            "SELECT p.name, m.role_kind, m.character_name, m.sort_order, m.provider_connection_id, m.provider_person_id, m.provider_photo_path
               FROM media_title_people m JOIN people p ON p.id = m.person_id
              WHERE m.media_title_id = {$titleId} ORDER BY m.role_kind, m.sort_order, p.name",
        );
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The actors a title shows and their characters, in billing order, through the rule every read
     * of a title's people applies.
     *
     * @return list<array{string, string}>
     */
    private function shown(int $titleId): array
    {
        $result = $this->db()->query(
            "SELECT p.name, m.character_name FROM media_title_people m JOIN people p ON p.id = m.person_id
              WHERE m.media_title_id = {$titleId} AND m.role_kind = 'actor' AND " . ConnectionInUseSql::creditCounts('m') . ' ORDER BY m.sort_order, m.id',
        );
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [Cast::toString($row['name']), Cast::toString($row['character_name'])];
        }

        return $rows;
    }

    /**
     * The actors a title shows, through the rule a read over many titles applies.
     *
     * @return list<array{string, string}>
     */
    private function shownAcrossTitles(int $titleId): array
    {
        $result = $this->db()->query(
            "SELECT p.name, m.character_name FROM media_title_people m JOIN people p ON p.id = m.person_id
              WHERE m.media_title_id = {$titleId} AND m.role_kind = 'actor' AND " . ConnectionInUseSql::creditCountsAcrossTitles('m') . ' ORDER BY m.sort_order, m.id',
        );
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [Cast::toString($row['name']), Cast::toString($row['character_name'])];
        }

        return $rows;
    }

    /**
     * Every stored credit of a title with its id and time, so a pass that rewrote one shows.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $titleId): array
    {
        $result = $this->db()->query("SELECT * FROM media_title_people WHERE media_title_id = {$titleId} ORDER BY provider_connection_id, id");
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<string> */
    private function names(): array
    {
        $result = $this->db()->query('SELECT name FROM people ORDER BY name');
        self::assertNotFalse($result);
        $names = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = Cast::toString($row['name']);
        }

        return $names;
    }
}
