<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Merge;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\PeopleRepository;
use App\Library\Identity\TitleCastEcho;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Owed\OwedWorkLedger;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Support\MediaServerProviderEcho;
use App\MetadataProvider\MetadataProviderIdChanges;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * Tabularr's Plex sync reads back what its own metadata provider sent Plex, so in a library whose agent
 * holds the provider the Plex source gives none of the fields the provider sends. A value whose source
 * went then leaves Tabularr, and Plex at its next refresh, instead of living on as Plex's.
 */
#[CoversClass(MediaServerProviderEcho::class)]
#[CoversClass(MetadataMergeService::class)]
#[CoversClass(TitleCastEcho::class)]
#[CoversClass(ProviderAgentLibraries::class)]
#[CoversClass(MediaServerTitleRepository::class)]
final class PlexProviderEchoTest extends NfoWriterDatabaseTest
{
    /**
     * TMDB's date went to Plex through the provider, and Plex's sync read it back. Once the title is no
     * longer on TMDB, the date Plex shows is still TMDB's, so it is no source of its own and leaves.
     */
    public function testAValueTheProviderSentLeavesWithItsSource(): void
    {
        $this->plexEchoes();
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'release_date' => '2002-09-20', 'tagline' => 'The TMDB line.']);
        $this->merged();
        self::assertSame(['2002-09-20', 'The TMDB line.'], $this->dateAndTagline());

        $this->exec('DELETE FROM metadataprovider_titles');
        $this->merged();

        self::assertSame([null, null], $this->dateAndTagline(), 'Plex only holds what the provider sent it.');
    }

    /**
     * Every field the provider sends gives nothing, of the show, its season, and its episode, and the ids
     * and ratings still count. Once the library's agent no longer holds the provider, Plex's text counts.
     */
    public function testOnlyTheFieldsTheProviderSendsAreAnEcho(): void
    {
        $this->plexAlone();
        $this->exec("UPDATE connections SET properties_json = json_object('" . ConnectionProperty::ProviderAgentLibraries->value . "', json_array('1')) WHERE id = 2");
        $this->merged();
        $echo = $this->table();

        self::assertSame([78874, 1437], $echo['ids'], "The agent's primary provider matched the item, so its ids are Plex's own.");
        self::assertSame(9.1, $echo['title']['rating_imdb']);
        foreach (['tagline', 'original_title', 'release_date', 'studio', 'certification', 'summary_id'] as $field) {
            self::assertNull($echo['title'][$field], $field);
        }
        self::assertSame(['name' => null, 'summary_id' => null], $echo['volume']);
        self::assertSame([null, null, null], [$echo['entry']['name'], $echo['entry']['release_date'], $echo['entry']['summary_id']]);

        $this->exec("UPDATE connections SET properties_json = '{}' WHERE id = 2");
        $this->merged();
        $plex = $this->table();

        self::assertSame(['Plex Firefly', 'Out here.', 'The First', 'Plex Serenity', '2002-12-20'], [$plex['title']['title'], $plex['title']['tagline'], $plex['volume']['name'], $plex['entry']['name'], $plex['entry']['release_date']]);
    }

    /** A library whose agent does not hold the provider, and another connection's library of the same id, keep their text. */
    public function testOnlyTheLibrariesWhoseAgentHoldsTheProviderAreEchoes(): void
    {
        $this->plexAlone();
        $this->exec("UPDATE connections SET properties_json = json_object('" . ConnectionProperty::ProviderAgentLibraries->value . "', json_array('2')) WHERE id = 2");
        $this->exec("UPDATE connections SET properties_json = json_object('" . ConnectionProperty::ProviderAgentLibraries->value . "', json_array('1')) WHERE id = 3");
        $this->merged();

        self::assertSame('Out here.', $this->dateAndTagline()[1]);
    }

    /** The cast Plex wrote in such a library repeats the provider's credits, so a provider may answer for the cast again. */
    public function testTheCastOfSuchALibraryIsAnEcho(): void
    {
        $this->plexEchoes();
        $this->credit('actor', 'Nathan Fillion', 'Mal');
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);

        self::assertSame(1, $this->rows('SELECT ' . TitleCastEcho::predicate('1') . ' AS echo')[0]['echo']);
        self::assertSame([], self::value($people->titleIdsWithOtherCredits([1])), 'A provider may answer for the cast.');

        $this->exec("UPDATE connections SET properties_json = '{}' WHERE id = 2");
        self::assertSame(0, $this->rows('SELECT ' . TitleCastEcho::predicate('1') . ' AS echo')[0]['echo']);
        self::assertSame([1], self::value($people->titleIdsWithOtherCredits([1])));
    }

    /**
     * Only the items of a media server connection that is on decide whether a title's cast is an echo,
     * because a server that is off gives the title no cast. A second Plex whose library holds its own
     * cast stops the echo while it is on and no longer while it is off, and an echo of a Plex that is
     * off is no echo, because its cast counts no more.
     */
    public function testOnlyTheItemsOfAServerThatIsOnDecideWhetherTheCastIsAnEcho(): void
    {
        $this->plexEchoes();
        $this->insert('connections', ['id' => 8, 'config_key' => 'plex-8', 'name' => 'Second Plex', 'type' => 'plex']);
        $this->insert('mediaserver_titles', ['id' => 6, 'media_title_id' => 1, 'connection_id' => 8, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'q', 'guid' => 'plex://show/1', 'title' => 'Firefly']);
        $echo = fn(): mixed => $this->rows('SELECT ' . TitleCastEcho::predicate('1') . ' AS echo')[0]['echo'];

        self::assertSame(0, $echo(), 'The second Plex holds its own cast of the title.');

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 8');
        self::assertSame(1, $echo(), 'The second Plex is off, so the one that is on decides.');

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 8');
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertSame(0, $echo());

        $this->exec('DELETE FROM mediaserver_titles WHERE connection_id = 8');
        self::assertSame(0, $echo(), 'The only Plex that holds the title is off, so its cast is no echo.');
    }

    /**
     * Plex shows in such a library the credits the provider sent, so a read of Plex keeps a provider's
     * credits rather than put Plex's copy of them in their place, which would leave them out of the next
     * answer and lose them at Plex's next refresh. Outside such a library Plex's cast replaces them.
     */
    public function testAReadOfSuchALibraryKeepsAProvidersCredits(): void
    {
        $this->plexEchoes();
        $this->credit('actor', 'Nathan Fillion', 'Mal', 4);
        $this->insert('people', ['id' => 300, 'name' => 'Gina Torres']);
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        $plex = [['person_id' => 300, 'role_kind' => 'actor', 'character_name' => 'Zoe', 'sort_order' => 0]];

        self::value($people->replaceTitlePeople(1, $plex, '2026-11-30 10:00:00'));
        self::assertSame([['Nathan Fillion', 4]], $this->cast(), 'The provider\'s credits stay.');

        $this->exec("UPDATE connections SET properties_json = '{}' WHERE id = 2");
        self::value($people->replaceTitlePeople(1, $plex, '2026-11-30 10:00:00'));
        self::assertSame([['Gina Torres', null]], $this->cast());
    }

    /**
     * Where Plex reads the NFO files Tabularr wrote, Plex's cast is the NFO's, which held the provider's
     * credits, so a read of Plex in a refresh keeps them too rather than put Plex's copy in their place,
     * which the provider's next pass would only put back. A Plex item that does not echo the NFO file
     * lets Plex's cast replace them, as anywhere else.
     */
    public function testAReadOfAnItemThatEchoesTheNfoKeepsAProvidersCredits(): void
    {
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => 'plex://show/1', 'title' => 'Firefly']);
        $this->insert('mediaserver_title_nfo_echoes', ['server_row_id' => 5]);
        $this->credit('actor', 'Nathan Fillion', 'Mal', 4);
        $this->insert('people', ['id' => 300, 'name' => 'Gina Torres']);
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        $plex = [['person_id' => 300, 'role_kind' => 'actor', 'character_name' => 'Zoe', 'sort_order' => 0]];

        self::value($people->replaceTitlePeople(1, $plex, '2026-11-30 10:00:00'));
        self::assertSame([['Nathan Fillion', 4]], $this->cast(), 'The provider\'s credits stay, because Plex\'s cast is the NFO\'s.');

        $this->exec('DELETE FROM mediaserver_title_nfo_echoes WHERE server_row_id = 5');
        self::value($people->replaceTitlePeople(1, $plex, '2026-11-30 10:00:00'));
        self::assertSame([['Gina Torres', null]], $this->cast());
    }

    /** @return list<list<mixed>> each credit's person and the provider connection that wrote it */
    private function cast(): array
    {
        return array_map(array_values(...), $this->rows('SELECT p.name, t.provider_connection_id FROM media_title_people t JOIN people p ON p.id = t.person_id WHERE t.media_title_id = 1 ORDER BY p.name'));
    }

    /**
     * A reading of the server that finds a library whose agent newly holds the provider keeps it on the
     * connection, owes the merge of each title in it, and owes the providers its credits, because Plex's
     * cast there no longer answers for them. The same reading again changes nothing, and a library that
     * leaves owes the merge again, because Plex's text there counts once more.
     */
    public function testAKeptLibraryOwesTheMergesOfItsTitles(): void
    {
        $this->plexAlone();
        $idChanges = $this->createMock(MetadataProviderIdChanges::class);
        $idChanges->expects(self::once())->method('castLost')->with([1]);
        $kept = $this->kept($idChanges, []);
        $plex = new Connection('plex-1', 'Plex', 'plex', true, 'plex.local', 32400, false, '', '', '');

        $kept->record($plex, ['1', '1']);
        self::assertSame(['plex-1' => ['1']], $kept->held());
        self::assertSame([[1, 1]], $this->owed());

        $kept->record($plex, ['1']);
        self::assertSame([[1, 1]], $this->owed(), 'The same reading changes nothing.');

        $kept->record($plex, []);
        self::assertSame([], $kept->held());
        self::assertSame([[1, 2]], $this->owed());
    }

    /**
     * Add to Plex reads the server again once it has given libraries their agent, and keeps what it
     * found as a sync would, so a decision on Metadata Matches reaches them before the next sync.
     */
    public function testAReadingOfTheServerKeepsTheLibrariesItFound(): void
    {
        $this->plexAlone();
        $kept = $this->kept(self::createStub(MetadataProviderIdChanges::class), ['1']);
        $plex = new Connection('plex-1', 'Plex', 'plex', true, 'plex.local', 32400, false, '', '', '');

        self::assertSame(['1'], $kept->read($plex)->getValue());
        self::assertSame(['plex-1' => ['1']], $kept->held());
        self::assertSame([[1, 1]], $this->owed());

        $jellyfin = new Connection('jellyfin-1', 'Jellyfin', 'jellyfin', true, 'jellyfin.local', 8096, false, '', '', '');
        self::assertSame([], $kept->read($jellyfin)->getValue(), 'A server that cannot take the provider holds it in no library.');
    }

    /** @param list<string> $onTheServer the library keys whose agent holds the provider on the server */
    private function kept(MetadataProviderIdChanges $idChanges, array $onTheServer): ProviderAgentLibraries
    {
        $setup = self::createStub(MediaServerProviderSetup::class);
        $setup->method('types')->willReturn(['plex']);
        $setup->method('agentLibraries')->willReturn(Result::successWithArray($onTheServer));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://plex');

        return new ProviderAgentLibraries(
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), new ConnectionDataClearRepository($this->main, $this->logger, $this->factory)),
            new MediaServerTitleRepository($this->main, $this->factory, $this->logger),
            new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            $idChanges,
            $registry,
            new MediaServerProviderSetups(['plex' => $setup]),
            new ResultHandler($this->logger),
        );
    }

    /** @return list<list<mixed>> each owed title and its generation */
    private function owed(): array
    {
        return array_map(array_values(...), $this->rows('SELECT media_title_id, generation FROM owed_title_merges ORDER BY media_title_id'));
    }

    /** Plex's row of the show, in library 1, whose agent holds the provider. */
    private function plexEchoes(): void
    {
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => 'plex://show/1', 'title' => 'Firefly', 'originally_available_at' => '2002-09-20', 'tagline' => 'The TMDB line.']);
        $this->exec("UPDATE connections SET properties_json = json_object('" . ConnectionProperty::ProviderAgentLibraries->value . "', json_array('1')) WHERE id = 2");
    }

    /** Everything Plex gives of a series, its season, and an episode, with no other source. */
    private function plexAlone(): void
    {
        $this->insert('mediaserver_titles', [
            'id' => 1, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 't', 'guid' => 'plex://show/1',
            'title' => 'Plex Firefly', 'originally_available_at' => '2002-09-20', 'year' => 2002, 'content_rating' => 'TV-14', 'genres_json' => '["Western","Drama"]', 'studio' => 'FOX',
            'rating_imdb' => 9.1, 'tvdb_id' => 78874, 'tmdb_id' => 1437,
            'summary_id' => $this->summary('A crew takes any job.'), 'tagline' => 'Out here.', 'original_title' => 'Firefly Original',
        ]);
        $this->insert('mediaserver_volumes', ['id' => 1, 'media_volume_id' => 11, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 's', 'guid' => 'plex://season/1', 'title' => 'The First', 'summary_id' => $this->summary('All of it.')]);
        $this->insert('mediaserver_entries', ['id' => 1, 'media_entry_id' => 21, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e', 'guid' => 'plex://episode/1', 'title' => 'Plex Serenity', 'originally_available_at' => '2002-12-20', 'summary_id' => $this->summary('They leave.')]);
    }

    /** @return array{mixed, mixed} */
    private function dateAndTagline(): array
    {
        $row = $this->rows('SELECT d.release_date, d.tagline FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id WHERE mt.id = 1')[0];

        return [$row['release_date'], $row['tagline']];
    }

    /** @return array{title: array<string, mixed>, volume: array<string, mixed>, entry: array<string, mixed>, ids: list<mixed>} */
    private function table(): array
    {
        return [
            'title'  => $this->rows('SELECT t.title, t.release_year, d.* FROM media_titles t JOIN media_title_details d ON d.media_title_id = t.id WHERE t.id = 1')[0],
            'volume' => $this->rows('SELECT name, summary_id FROM media_volumes WHERE id = 11')[0],
            'entry'  => $this->rows('SELECT name, release_date, summary_id FROM media_entries WHERE id = 21')[0],
            'ids'    => array_values($this->rows('SELECT tvdb_id, tmdb_id FROM media_titles WHERE id = 1')[0]),
        ];
    }
}
