<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Tags\PlexRemoteTagGateway;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Tags\ServarrRemoteTagGateway;
use App\Core\Http\HttpClient;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Remote\RemoteTagConnectionResolver;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Http\ConnectionHttpFixture;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagStorageTest;

/** Pins mirror failure retries through the real gateways and fake HTTP. */
final class TitleTagPushRetryHttpTest extends TitleTagStorageTest
{
    /** @return iterable<string, array{string, RemoteTagOperation}> */
    public static function operations(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'plex'] as $provider) {
            yield $provider . ' add' => [$provider, RemoteTagOperation::Add];
            yield $provider . ' remove' => [$provider, RemoteTagOperation::Remove];
        }
    }

    /** A mirror failure retries the same remote membership request before clearing the intent. */
    #[DataProvider('operations')]
    public function testRetryRepeatsTheMembershipRequest(string $provider, RemoteTagOperation $operation): void
    {
        $isPlex = $provider === 'plex';
        $present = $isPlex ? '["Keep"]' : '[1]';
        $before = $operation === RemoteTagOperation::Add ? '[]' : $present;
        $after = $operation === RemoteTagOperation::Add ? $present : '[]';
        $this->exec("UPDATE connections SET type = '{$provider}', config_key = '{$provider}' WHERE id = 1");
        $this->exec("UPDATE tag_owed_pushes SET operation = '{$operation->value}'");
        if ($isPlex) {
            $this->exec("UPDATE tag_mappings SET remote_key = 'Keep', remote_name = 'Keep' WHERE id = 1");
            $this->exec("INSERT INTO mediaserver_titles
                (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, labels_json, created_at, updated_at)
                VALUES (10, 1, 'plex', '10', '4', 'series', '{$before}', '2026-01-01', '2026-01-01')");
            $this->refuseWrite('mediaserver_titles', 'UPDATE');
        } else {
            // The app answers `keep` for tag 1, so the link was made on that name.
            $this->exec("UPDATE tag_mappings SET remote_name = 'keep' WHERE id = 1");
            $this->exec("UPDATE mediamanager_titles SET tags_json = '{$before}'");
            $this->refuseWrite('mediamanager_titles', 'UPDATE');
        }
        $http = new ConnectionHttpFixture(self::createStub(HttpClient::class), $isPlex ? [
            ConnectionHttpFixture::response('', 200),
        ] : [
            ConnectionHttpFixture::response('[{"id":1,"label":"keep"}]'),
            ConnectionHttpFixture::response('', 202),
            // The retry reads the tag list again, because a push compares the name the app answers now.
            ConnectionHttpFixture::response('[{"id":1,"label":"keep"}]'),
            ConnectionHttpFixture::response('', 202),
        ]);
        $connections = StubConnectionRegistry::withTypes($provider);
        // The row holds no id of its provider, so the app is asked where it holds the item, and holds it at the title's folder.
        $holder = self::createStub(ServarrTitleHolder::class);
        $holder->method('whereHeld')->willReturnCallback(
            static fn(mixed $context, int $itemId, array $titlePaths): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(array_fill_keys(array_keys($titlePaths), null)),
        );
        $drainer = new TitleTagPushDrainer(
            $this->main,
            $this->logger,
            $this->factory,
            $this->owedPushes,
            new RemoteTagGatewayRegistry(\App\Kernel\Definitions\ConnectionsDefinitions::keyedByType([
                new ServarrRemoteTagGateway(
                    new ServarrConnectionContextFactory($connections),
                    new ServarrTagClient($http->logger, $http->http, new ServarrFetchFailureTracker()),
                    $holder,
                    self::createStub(\App\Connections\Servarr\Clients\ServarrItemClient::class),
                ),
                new PlexRemoteTagGateway(new PlexApiClient($http->logger, $http->http)),
            ], static fn(\App\Library\TitleTags\Remote\RemoteTagGateway $gateway): array => $gateway->types())),
            new RemoteTagConnectionResolver($this->main, $this->logger, $this->factory, $connections),
            new TitleTagSatelliteMirror($this->main, $this->logger, $this->factory),
            $this->transaction,
            new ResultHandler($this->logger),
            new \Tests\Support\StubMediaServerPause(),
            \Tests\Support\RemoteTagPushFixture::satellites($this->main, $this->logger),
        );

        self::assertSame(['sent' => 0, 'failed' => 1, 'held' => 0], self::assertSucceeded($drainer->drain(10)));
        $pending = $this->rows('SELECT attempts, last_error FROM tag_owed_pushes');
        self::assertCount(1, $pending);
        self::assertSame(1, $pending[0]['attempts']);
        self::assertSame(ReaderMessage::DATABASE_ERROR, $pending[0]['last_error']);
        $satelliteSql = $isPlex
            ? 'SELECT labels_json AS membership FROM mediaserver_titles WHERE media_title_id = 10'
            : 'SELECT tags_json AS membership FROM mediamanager_titles WHERE media_title_id = 10';
        self::assertSame([['membership' => $before]], $this->rows($satelliteSql));

        $this->exec('DROP TRIGGER refuse_write');
        $this->exec("UPDATE tag_owed_pushes SET available_at = '2000-01-01'");
        self::assertSame(['sent' => 1, 'failed' => 0, 'held' => 0], self::assertSucceeded($drainer->drain(10)));
        self::assertSame([], $this->rows('SELECT * FROM tag_owed_pushes'));
        self::assertSame([['membership' => $after]], $this->rows($satelliteSql));
        $writes = array_values(array_filter($http->requests, static fn(array $request): bool => $request[0] !== 'get'));
        self::assertCount(2, $writes);
        self::assertSame($writes[0], $writes[1]);
        if ($isPlex) {
            self::assertSame('PUT', $writes[0][1]);
            self::assertIsString($writes[0][2]);
            $parameter = $operation === RemoteTagOperation::Add ? 'label%5B0%5D.tag.tag=Keep' : 'label%5B%5D.tag.tag-=Keep';
            self::assertStringContainsString($parameter, $writes[0][2]);
            self::assertCount(2, $http->requests);
            return;
        }

        $idsKey = match ($provider) {
            'sonarr' => 'seriesIds',
            'radarr' => 'movieIds',
            default => 'artistIds',
        };
        self::assertSame('put', $writes[0][0]);
        self::assertSame([$idsKey => [10], 'tags' => [1], 'applyTags' => $operation->value], $writes[0][3]);
        self::assertCount(4, $http->requests);
    }
}
