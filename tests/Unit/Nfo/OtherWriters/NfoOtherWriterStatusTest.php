<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\OtherWriters;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyNfoSavers;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\ServiceVersionObserver;
use App\Connections\Registry\ServiceVersionObservers;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrMetadataClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrNfoWriter;
use App\Core\Health\HealthIssue;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Nfo\OtherWriters\Health\NfoOtherWriterHealthCheck;
use App\Nfo\OtherWriters\NfoOtherWriters;
use App\Nfo\OtherWriters\NfoOtherWriterScope;
use App\Nfo\OtherWriters\NfoOtherWriterStatus;
use App\Nfo\OtherWriters\NfoOtherWriterText;
use App\Nfo\OtherWriters\NfoOtherWriting;
use App\Nfo\Writing\NfoWriteOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\NfoWriterDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/** Sonarr and Radarr replace Tabularr's NFO files while their Kodi metadata is on, and Jellyfin and Emby while a library saves them. */
final class NfoOtherWriterStatusTest extends NfoWriterDatabaseTest
{
    /** @var list<string> the addresses asked */
    private array $asked = [];

    /** @var list<array<string, mixed>>|null what the media manager answers, null for one that is gone */
    private ?array $answer = [];

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SettableMonotonicClock();
    }

    /** @return \Iterator<string, array{bool, string, bool, bool}> */
    public static function settings(): \Iterator
    {
        yield 'as they come' => [false, 'seriesMetadata', true, false];
        yield 'the series on' => [true, 'seriesMetadata', true, true];
        yield 'the episodes on' => [true, 'episodeMetadata', true, true];
        yield 'the movies on' => [true, 'movieMetadata', true, true];
        yield 'its files off' => [true, 'seriesMetadata', false, false];
        yield 'only images on' => [true, 'seriesImages', true, false];
    }

    #[DataProvider('settings')]
    public function testTheSettingIsReadFromTheKodiConsumer(bool $enabled, string $field, bool $value, bool $writes): void
    {
        $this->answer = [
            ['implementation' => 'PlexMetadata', 'enable' => true, 'fields' => [['name' => 'seriesMetadata', 'value' => true]]],
            ['implementation' => 'XbmcMetadata', 'enable' => $enabled, 'fields' => [['name' => $field, 'value' => $value]]],
        ];

        self::assertSame($writes, self::value($this->consumer()->writings(self::sonarrConnection())) !== []);
        self::assertSame(['http://127.0.0.1:8989/api/v3/metadata'], $this->asked);
        self::assertSame(['sonarr', 'radarr', 'lidarr'], $this->consumer()->types());
    }

    /** @return \Iterator<string, array{bool, bool, bool}> */
    public static function lidarrSettings(): \Iterator
    {
        yield 'both files' => [true, true, true];
        yield 'album files' => [false, true, true];
        yield 'artist files alone, which Tabularr does not write' => [true, false, false];
    }

    /** The consumer as Lidarr 3.1.0.4875 answers it, on lab guest 399. */
    #[DataProvider('lidarrSettings')]
    public function testLidarrWritesWhereItsAlbumFilesAreOn(bool $artists, bool $albums, bool $writes): void
    {
        $this->answer = [['enable' => true, 'name' => 'Kodi (XBMC) / Emby', 'implementation' => 'XbmcMetadata', 'fields' => [
            ['order' => 0, 'name' => 'artistMetadata', 'label' => 'Artist Metadata', 'helpText' => 'artist.nfo', 'value' => $artists, 'type' => 'checkbox'],
            ['order' => 1, 'name' => 'albumMetadata', 'label' => 'Album Metadata', 'helpText' => 'album.nfo', 'value' => $albums, 'type' => 'checkbox'],
            ['order' => 2, 'name' => 'artistImages', 'label' => 'Artist Images', 'value' => true, 'type' => 'checkbox'],
            ['order' => 3, 'name' => 'albumImages', 'label' => 'Album Images', 'value' => true, 'type' => 'checkbox'],
        ]]];

        self::assertSame($writes, self::value($this->consumer()->writings(self::lidarrConnection())) !== []);
        self::assertSame(['http://127.0.0.1:8686/api/v1/metadata'], $this->asked);
    }

    public function testStatusNamesLidarrOnceTabularrWroteAnAlbumsFile(): void
    {
        $this->answer = [['implementation' => 'XbmcMetadata', 'enable' => true, 'fields' => [['name' => 'albumMetadata', 'value' => true]]]];
        $this->album();
        $this->exec("UPDATE connections SET config_key = 'lidarr-main' WHERE id = 6");
        $status = $this->consumerStatus(lidarr: true);
        $status->ask();
        self::assertSame([], new NfoOtherWriterHealthCheck($status)->issues(), 'Tabularr wrote no album file yet.');

        $this->insert('mediamanager_titles', ['media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light']);
        $target = self::value($this->targets()->album($this->album));
        self::assertNotNull($target);
        $this->write(self::value($this->writer()->plan($target, new NfoWriteOptions())));

        self::assertSame(['Lidarr Main writes NFO files too'], array_map(static fn(HealthIssue $issue): string => $issue->title, new NfoOtherWriterHealthCheck($this->consumerStatus(lidarr: true))->issues()));
        self::assertTrue($this->scope()->tabularrWroteOfKind(MediaKind::Music));
        self::assertFalse($this->scope()->tabularrWroteOfKind(MediaKind::Series));
    }

    public function testOneLineNamesWhoWritesForTheChosenFiles(): void
    {
        $this->answer = self::on();
        $text = new NfoOtherWriterText($this->consumerStatus(), $this->scope());
        $file = RowCast::int($this->db->querySingle('SELECT MIN(id) FROM media_files'));
        self::assertSame('', $text->ofChosen([], [$this->show]), 'Sonarr does not hold the series.');

        $this->sonarr();
        $line = "Sonarr Main writes NFO files for these files too, and can replace Tabularr's, which then leaves them alone. Turn it off there first, or leave these files to it.";
        foreach ([[[], [$this->show]], [[], [dirname($this->show)]], [[], [$this->show . '/Season 01']], [[$file], []]] as [$ids, $folders]) {
            self::assertSame($line, $text->ofChosen($ids, $folders));
        }
        self::assertSame('', $text->ofChosen([], [$this->movie]));
        $this->answer = [];
        self::assertSame('', $text->ofChosen([], [$this->show]));
        $this->answer = null;
        self::assertSame('', $text->ofChosen([], [$this->show]), 'One that does not answer says nothing.');
    }

    /** @return \Iterator<string, array{array<string, mixed>, bool}> */
    public static function savers(): \Iterator
    {
        yield 'on' => [['MetadataSavers' => ['Nfo'], 'SaveLocalMetadata' => false], true];
        yield 'in other letters' => [['MetadataSavers' => ['nfo']], true];
        yield 'off' => [['MetadataSavers' => [], 'SaveLocalMetadata' => true], false];
        yield 'another saver' => [['MetadataSavers' => ['Xml']], false];
        yield 'no list, saving beside the files' => [['SaveLocalMetadata' => true], true];
        yield 'no list, not saving' => [['SaveLocalMetadata' => false], false];
        yield 'no options' => [[], false];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('savers')]
    public function testALibraryOfJellyfinSaysWhetherItSavesThem(array $options, bool $saves): void
    {
        $libraries = [
            ['Name' => 'TV Shows', 'CollectionType' => 'tvshows', 'Locations' => ['/jf/tv', '/jf/anime'], 'LibraryOptions' => $options],
            ['Name' => 'Albums', 'CollectionType' => 'music', 'Locations' => ['/jf/music'], 'LibraryOptions' => ['MetadataSavers' => ['Nfo']]],
        ];
        $writings = self::value($this->saversOf($libraries)->writings(self::jellyfinConnection()));

        self::assertEquals($saves ? [new NfoOtherWriting('TV Shows', ['/media/tv', '/media/anime'])] : [], $writings);
        self::assertSame(['jellyfin', 'emby'], $this->saversOf([])->types());
    }

    public function testALibraryThatSavesThemIsNamedWhereItHoldsTheFiles(): void
    {
        $libraries = [['Name' => 'TV Shows', 'CollectionType' => 'tvshows', 'Locations' => [dirname($this->show)], 'LibraryOptions' => ['MetadataSavers' => ['Nfo']]]];
        $status = $this->consumerStatus($libraries);
        $text = new NfoOtherWriterText($status, $this->scope());
        $ids = array_map(RowCast::int(...), array_column($this->rows('SELECT id FROM media_files ORDER BY id'), 'id'));
        $line = "Attic (TV Shows) writes NFO files for these files too, and can replace Tabularr's, which then leaves them alone. Turn it off there first, or leave these files to it.";

        self::assertSame($line, $text->ofChosen([], [$this->show]));
        self::assertSame($line, $text->ofChosen([$ids[0]], []));
        self::assertSame($line, $text->ofChosen([], [dirname($this->show, 2)]), 'A folder above the library holds it.');
        self::assertSame('', $text->ofChosen([], [$this->movie]));
        self::assertSame('', $text->ofChosen([RowCast::int($this->db->querySingle('SELECT MAX(id) FROM media_files'))], []));

        self::assertSame([], new NfoOtherWriterHealthCheck($status)->issues(), 'Tabularr wrote nothing there yet.');
        $this->sonarr();
        $this->write($this->planSeries());
        self::assertSame(['Attic writes NFO files too'], array_map(static fn(HealthIssue $issue): string => $issue->title, new NfoOtherWriterHealthCheck($this->consumerStatus($libraries))->issues()));
    }

    public function testStatusSaysItOnlyWhileTabularrWritesFilesOfItsKind(): void
    {
        $this->answer = self::on();
        $status = $this->consumerStatus();
        $status->ask();
        self::assertSame([], new NfoOtherWriterHealthCheck($status)->issues());

        $this->sonarr();
        $this->write($this->planSeries());
        $issues = array_map(static fn(HealthIssue $issue): array => [$issue->key, $issue->title, $issue->fingerprint], new NfoOtherWriterHealthCheck($this->consumerStatus())->issues());
        self::assertSame([['nfo.written_twice', 'Sonarr Main writes NFO files too', 'sonarr-1']], $issues);
        self::assertCount(1, $this->asked, 'A health check asks no service.');

        // Sonarr that is away keeps the last answer, and one that answers otherwise takes it back.
        $this->answer = null;
        $status->ask();
        self::assertCount(1, new NfoOtherWriterHealthCheck($status)->issues());
        $this->answer = [];
        $status->ask();
        self::assertSame([], new NfoOtherWriterHealthCheck($status)->issues());
        self::assertSame([['properties_json' => '[]']], $this->rows("SELECT CASE properties_json WHEN '{}' THEN '[]' ELSE properties_json END AS properties_json FROM connections WHERE id = 1"));
    }

    public function testTheMonitorAsksOnceAnHourAndOnlyWhereTabularrWrites(): void
    {
        $this->answer = self::on();
        $status = $this->consumerStatus();
        $observers = new ServiceVersionObservers([$status, self::createStub(ServiceVersionObserver::class)]);
        $observers->observe(self::sonarrConnection(), '4.0');
        self::assertSame([], $this->asked);

        $this->sonarr();
        $this->write($this->planSeries());
        $observers->observe(self::sonarrConnection(), '4.0');
        $observers->observe(self::sonarrConnection(), '4.0');
        self::assertCount(1, $this->asked);
        $this->clock->advance(SettingsRegistry::NFO_CONSUMER_ASK_SECONDS);
        $observers->observe(self::sonarrConnection(), '4.0');
        self::assertCount(2, $this->asked);
        self::assertSame('[{"library":"","folders":[]}]', $this->rows("SELECT properties_json ->> '$." . ConnectionProperty::WritesNfo->value . "' AS writes FROM connections WHERE id = 1")[0]['writes']);
    }

    /** @return list<array<string, mixed>> */
    private static function on(): array
    {
        return [['implementation' => 'XbmcMetadata', 'enable' => true, 'fields' => [['name' => 'seriesMetadata', 'value' => true]]]];
    }

    /** @param list<array<string, mixed>>|null $libraries what Jellyfin answers */
    private function consumerStatus(?array $libraries = null, bool $lidarr = false): NfoOtherWriterStatus
    {
        return new NfoOtherWriterStatus(
            new NfoOtherWriters(['sonarr' => $this->consumer(), ...($lidarr ? ['lidarr' => $this->consumer()] : []), ...($libraries === null ? [] : ['jellyfin' => $this->saversOf($libraries)])]),
            StubConnectionRegistry::of([self::sonarrConnection(), ...($lidarr ? [self::lidarrConnection()] : []), self::jellyfinConnection(), new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'key', '', [])]),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
            $this->scope(),
            $this->clock,
            new ResultHandler($this->logger),
        );
    }

    private function scope(): NfoOtherWriterScope
    {
        return new NfoOtherWriterScope($this->main, $this->logger, $this->factory, new ResultHandler($this->logger));
    }

    /** @param list<array<string, mixed>> $libraries */
    private function saversOf(array $libraries): JellyfinFamilyNfoSavers
    {
        $client = self::createStub(JellyfinFamilyApiClient::class);
        $client->method('getLibraries')->willReturn(Result::successWithArray($libraries));

        return new JellyfinFamilyNfoSavers($client, StubConnectionRegistry::of([self::jellyfinConnection()]), new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()));
    }

    private static function jellyfinConnection(): Connection
    {
        return new Connection('jellyfin-1', 'Attic', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'key', '', [['remote' => '/jf', 'local' => '/media']]);
    }

    private function consumer(): ServarrNfoWriter
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $this->asked[] = $url;

            return ['ok' => $this->answer !== null, 'status' => $this->answer === null ? 500 : 200, 'body' => $this->answer === null ? '' : json_encode($this->answer, JSON_THROW_ON_ERROR), 'error' => null, 'content_type' => 'application/json'];
        });

        return new ServarrNfoWriter(new ServarrMetadataClient($this->logger, $http, new ServarrFetchFailureTracker()), new ServarrConnectionContextFactory(StubConnectionRegistry::of([self::sonarrConnection(), self::lidarrConnection()])));
    }

    private static function lidarrConnection(): Connection
    {
        return new Connection('lidarr-main', 'Lidarr Main', 'lidarr', true, '127.0.0.1', 8686, false, '', 'key', '', []);
    }

    private static function sonarrConnection(): Connection
    {
        return new Connection('sonarr-1', 'Sonarr Main', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key', '', []);
    }
}
