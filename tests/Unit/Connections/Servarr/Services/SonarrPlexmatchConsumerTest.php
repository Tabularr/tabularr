<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrMetadataClient;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\SonarrPlexmatchConsumer;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaManager\PlexmatchConsumers;
use App\MediaManager\PlexmatchWarnings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;

/** Sonarr's Plex metadata replaces the app's file only when both of its switches are on. */
final class SonarrPlexmatchConsumerTest extends TestCase
{
    use AssertsResults;

    private string $asked = '';

    /** @return iterable<string, array{bool, string, bool, bool}> */
    public static function settings(): iterable
    {
        yield 'as Sonarr 4 and 5 come' => [false, 'seriesPlexMatchFile', true, false];
        yield 'the consumer on' => [true, 'seriesPlexMatchFile', true, true];
        yield 'its file off' => [true, 'seriesPlexMatchFile', false, false];
        yield 'only the episodes on' => [true, 'episodeMappings', true, false];
    }

    #[DataProvider('settings')]
    public function testTheFileIsWrittenWhenBothAreOn(bool $enabled, string $field, bool $value, bool $writes): void
    {
        $consumer = $this->consumer([
            ['implementation' => 'XbmcMetadata', 'enable' => true, 'fields' => [['name' => 'seriesPlexMatchFile', 'value' => true]]],
            ['implementation' => 'PlexMetadata', 'enable' => $enabled, 'fields' => [['name' => $field, 'value' => $value]]],
        ]);

        self::assertSame($writes, self::assertSucceeded($consumer->writesPlexmatch(self::connection())));
        self::assertSame('http://127.0.0.1:8989/api/v3/metadata', $this->asked);
        self::assertSame(['sonarr'], $consumer->types());
    }

    public function testTheWarningNamesTheConnectionAndWhereItIsTurnedOff(): void
    {
        $on = [['implementation' => 'PlexMetadata', 'enable' => true, 'fields' => [['name' => 'seriesPlexMatchFile', 'value' => true]]]];

        self::assertSame(
            ['Sonarr Main writes .plexmatch files too, and replaces Tabularr\'s at its next refresh. Turn Series Plex Match File off in Sonarr under ' . SettingsPath::Metadata->value . '.'],
            $this->warnings($on),
        );
        self::assertSame([], $this->warnings([]));
        self::assertSame([], $this->warnings(null), 'A Sonarr that does not answer says nothing.');
    }

    /**
     * @param list<array<string, mixed>>|null $consumers
     * @return list<string>
     */
    private function warnings(?array $consumers): array
    {
        return (new PlexmatchWarnings(
            new PlexmatchConsumers(['sonarr' => $this->consumer($consumers)]),
            StubConnectionRegistry::of([self::connection(), new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'key', '', [])]),
            new ResultHandler(new SpyLogger()),
        ))->all();
    }

    /** @param list<array<string, mixed>>|null $consumers null for a Sonarr that is gone */
    private function consumer(?array $consumers): SonarrPlexmatchConsumer
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($consumers): array {
            $this->asked = $url;

            return ['ok' => $consumers !== null, 'status' => $consumers === null ? 500 : 200, 'body' => $consumers === null ? '' : json_encode($consumers, JSON_THROW_ON_ERROR), 'error' => null, 'content_type' => 'application/json'];
        });

        return new SonarrPlexmatchConsumer(new ServarrMetadataClient(new SpyLogger(), $http, new ServarrFetchFailureTracker()), new ServarrConnectionContextFactory(StubConnectionRegistry::of([self::connection()])));
    }

    private static function connection(): Connection
    {
        return new Connection('sonarr-1', 'Sonarr Main', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key', '', []);
    }
}
