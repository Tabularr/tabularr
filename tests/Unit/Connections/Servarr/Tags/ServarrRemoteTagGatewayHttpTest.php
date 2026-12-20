<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Tags;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Tags\ServarrRemoteTagGateway;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture;
use Tests\Support\StubConnectionRegistry;

/**
 * Pins tag outcomes through the real client and a scripted HTTP transport.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrRemoteTagGatewayHttpTest extends TestCase
{
    public function testSharedRolesReadOneNameListPerSnapshotAndNamesRefreshOnTheNextRead(): void
    {
        $detail = '[{"id":1,"label":"one","indexerIds":[7,8],"seriesIds":[]},{"id":2,"label":"two","indexerIds":[7],"seriesIds":[]}]';
        $fixture = $this->fixture([
            ConnectionHttpFixture::response($detail), ConnectionHttpFixture::response('[]'),
            ConnectionHttpFixture::response('[{"id":7,"name":"Old"}]'),
            ConnectionHttpFixture::response($detail), ConnectionHttpFixture::response('[]'),
            ConnectionHttpFixture::response('[{"id":7,"name":"New"}]'),
        ]);
        $gateway = $this->gateway($fixture);

        $first = $gateway->readSnapshot($this->target());
        $second = $gateway->readSnapshot($this->target());

        self::assertTrue($first->isSuccess());
        self::assertTrue($second->isSuccess());
        self::assertSame([['id' => 7, 'name' => 'Old'], ['id' => 8, 'name' => '']], $first->getValue()->roles[1]['indexer']);
        self::assertSame([['id' => 7, 'name' => 'New']], $second->getValue()->roles[2]['indexer']);
        self::assertCount(6, $fixture->requests);
    }

    public function testNamesAreReadOncePerUsedRoleAndAFailureKeepsMembership(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('[{"id":1,"label":"one","indexerIds":[7,8],"seriesIds":[101]},{"id":2,"label":"two","indexerIds":[7],"seriesIds":[]}]'),
            ConnectionHttpFixture::response('[]'),
            ConnectionHttpFixture::response('', 500),
        ]);

        $read = $this->gateway($fixture)->readSnapshot($this->target());

        self::assertTrue($read->isSuccess());
        self::assertSame([1 => ['101'], 2 => []], $read->getValue()->membership);
        self::assertSame([
            1 => ['indexer' => [['id' => 7, 'name' => ''], ['id' => 8, 'name' => '']]],
            2 => ['indexer' => [['id' => 7, 'name' => '']]],
        ], $read->getValue()->roles);
        self::assertCount(3, $fixture->requests);
        self::assertCount(1, $fixture->diagnostics());
    }

    #[DataProvider('creationLabels')]
    public function testCreateUsesTheTrimmedKeyOrFallbackLabel(string $key, string $label): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('[]'),
            ConnectionHttpFixture::response('{"id":208}', 201),
            ConnectionHttpFixture::response('[{"id":208,"label":"ANIME"}]'),
        ]);
        $result = $this->gateway($fixture)->ensureRemoteTag($this->target(), $key, $label);

        self::assertSame([true, '208', 'anime', [
            ['get', 'http://servarr.test/api/v3/tag', null],
            ['post', 'http://servarr.test/api/v3/tag', ['label' => 'Anime']],
            ['get', 'http://servarr.test/api/v3/tag', null],
        ]], [$result->isSuccess(), ...$this->identity($result), $this->requests($fixture)]);
    }

    /** @return array<string, array{string, string}> */
    public static function creationLabels(): array
    {
        return ['key' => [' Anime ', 'ignored'], 'label' => [' ', ' Anime ']];
    }

    /** An existing label resolves without a create request. */
    public function testReuseAvoidsCreatingAnExistingTag(): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response('[{"id":208,"label":"anime"}]')]);
        $result = $this->gateway($fixture)->ensureRemoteTag($this->target(), ' Anime ', 'ignored');

        self::assertSame(
            [true, '208', 'Anime', [['get', 'http://servarr.test/api/v3/tag', null]]],
            [$result->isSuccess(), ...$this->identity($result), $this->requests($fixture)],
        );
    }

    /** A cached tag list that misses an id or a label is read again once before the tag counts as gone. */
    public function testAStaleCachedTagListIsReadAgainOnAMiss(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('[{"id":208,"label":"anime"}]'),
            ConnectionHttpFixture::response('[{"id":208,"label":"anime"},{"id":209,"label":"dub"}]'),
            ConnectionHttpFixture::response('[{"id":208,"label":"anime"},{"id":209,"label":"dub"},{"id":210,"label":"sub"}]'),
        ]);
        $gateway = $this->gateway($fixture);

        $first = $gateway->ensureRemoteTag($this->target(), '208', '');
        $byId = $gateway->ensureRemoteTag($this->target(), '209', '');
        $byLabel = $gateway->ensureRemoteTag($this->target(), 'Sub', '');
        $cached = $gateway->ensureRemoteTag($this->target(), '209', '');

        self::assertSame(
            [['208', 'anime'], ['209', 'dub'], ['210', 'Sub'], ['209', 'dub'], 3],
            [$this->identity($first), $this->identity($byId), $this->identity($byLabel), $this->identity($cached), count($this->requests($fixture))],
        );
    }

    /** An app that does not answer its tag list is reported as unreachable, not as missing the tag. */
    public function testAnUnansweredTagListIsNotAMissingTag(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('', 0, 'Connection refused'),
            ConnectionHttpFixture::response('', 0, 'Connection refused'),
        ]);
        $gateway = $this->gateway($fixture);

        $byId = $gateway->ensureRemoteTag($this->target(), '208', '');
        $byLabel = $gateway->ensureRemoteTag($this->target(), 'Anime', '');

        self::assertSame(
            [[false, 'Test did not answer its tag list.'], [false, 'Test did not answer its tag list.'], ['get', 'get']],
            [[$byId->isSuccess(), $byId->getMessage()], [$byLabel->isSuccess(), $byLabel->getMessage()], array_column($this->requests($fixture), 0)],
        );
    }

    /** A failed catalog refresh uses the normalized requested label. */
    public function testCreationFallsBackToLowercaseWhenTheRefreshCannotReadTheLabel(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('[]'),
            ConnectionHttpFixture::response('{"id":208}', 201),
            ConnectionHttpFixture::response('', 0, 'Operation timed out'),
        ]);
        $result = $this->gateway($fixture)->ensureRemoteTag($this->target(), 'Anime', '');

        self::assertSame([true, '208', 'anime'], [$result->isSuccess(), ...$this->identity($result)]);
    }

    /** @param HttpResponse $response */
    #[DataProvider('writeFailures')]
    public function testCreationFailurePropagatesWithoutAnIdentity(array $response): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response('[]'), $response]);
        $result = $this->gateway($fixture)->ensureRemoteTag($this->target(), 'Anime', '');

        self::assertSame([false, null, null, 2], [$result->isSuccess(), ...$this->identity($result), count($fixture->requests)]);
    }

    /** @return array<string, array{HttpResponse}> */
    public static function writeFailures(): array
    {
        return [
            'refusal' => [ConnectionHttpFixture::response('{"message":"Forbidden"}', 403)],
            'timeout' => [ConnectionHttpFixture::response('', 0, 'Operation timed out')],
        ];
    }

    /** @param HttpResponse $response */
    #[DataProvider('writeFailures')]
    public function testFailedChunkAndRetriesAcceptNoTitles(array $response): void
    {
        $fixture = $this->fixture([$response]);
        $result = $this->gateway($fixture)->apply($this->target(), new RemoteTagIdentity('208', 'anime'), [
            new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '102', null, null),
        ], RemoteTagOperation::Remove);
        $value = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame([true, [], true, [
            ['put', 'http://servarr.test/api/v3/series/editor', ['seriesIds' => [101, 102], 'tags' => [208], 'applyTags' => 'remove']],
            ['put', 'http://servarr.test/api/v3/series/editor', ['seriesIds' => [101], 'tags' => [208], 'applyTags' => 'remove']],
            ['put', 'http://servarr.test/api/v3/series/editor', ['seriesIds' => [102], 'tags' => [208], 'applyTags' => 'remove']],
        ]], [$result->isSuccess(), $value?->acceptedTitleIds, str_contains($value->error ?? '', '2 of 2'), $this->requests($fixture)]);
    }

    /**
     * The editor's answer decides what a title kept, the way Sonarr 4.0.19 and Radarr 6.3.0
     * answered in the lab on 2026-10-22.
     *
     * @param list<int> $reverted
     * @param list<array{int, string, list<string>}> $reported
     */
    #[DataProvider('editorAnswers')]
    public function testTheEditorAnswerReportsWhatEachTitleKept(RemoteTagOperation $operation, string $body, array $reverted, array $reported): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response($body, 202)]);
        $result = $this->gateway($fixture)->apply($this->target(), new RemoteTagIdentity('208', 'dont-encode'), [
            new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '102', null, null),
        ], $operation);
        $value = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame(
            [true, [10, 11], null, $reverted, $reported, 1],
            [$result->isSuccess(), $value?->acceptedTitleIds, $value?->error, $value?->revertedTitleIds, self::states($value->reported ?? []), count($fixture->requests)],
        );
    }

    /** @return array<string, array{RemoteTagOperation, string, list<int>, list<array{int, string, list<string>}>}> */
    public static function editorAnswers(): array
    {
        return [
            'reverted remove' => [RemoteTagOperation::Remove, '[{"id":101,"tags":[3,208]},{"id":102,"tags":[3]}]', [10], [[10, '101', ['3', '208']], [11, '102', ['3']]]],
            'stripped add' => [RemoteTagOperation::Add, '[{"id":102,"tags":[208]},{"id":101,"tags":[]}]', [10], [[10, '101', []], [11, '102', ['208']]]],
            'kept add' => [RemoteTagOperation::Add, '[{"id":101,"tags":[208]},{"id":102,"tags":[5,208]}]', [], [[10, '101', ['208']], [11, '102', ['5', '208']]]],
            'empty body' => [RemoteTagOperation::Add, '', [], []],
            'one item answered' => [RemoteTagOperation::Remove, '[{"id":102,"tags":[208]}]', [11], [[11, '102', ['208']]]],
        ];
    }

    /** A chunk retried one id at a time still reports what each landed title kept. */
    public function testARetriedChunkReportsTheStateOfEachLandedItem(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('{"message":"Expected query to return 2 rows but returned 1"}', 500),
            ConnectionHttpFixture::response('[{"id":101,"tags":[]}]', 202),
            ConnectionHttpFixture::response('{"message":"Expected query to return 1 rows but returned 0"}', 500),
        ]);
        $result = $this->gateway($fixture)->apply($this->target(), new RemoteTagIdentity('208', 'dont-encode'), [
            new RemoteTagItem(10, '101', null, null), new RemoteTagItem(11, '999', null, null),
        ], RemoteTagOperation::Add);
        $value = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame(
            [true, [10], true, [10], [[10, '101', []]], 'warning'],
            [$result->isSuccess(), $value?->acceptedTitleIds, str_contains($value->error ?? '', '1 of 2'), $value?->revertedTitleIds, self::states($value->reported ?? []), $result->getLogLevel()->value],
        );
    }

    /** A complete snapshot uses the membership field belonging to its product. */
    #[DataProvider('products')]
    public function testSnapshotUsesTheProductMembershipAndSkipsInvalidCatalogRows(string $type, string $idsKey): void
    {
        $body = json_encode([
            ['id' => 208, 'label' => ' anime ', $idsKey => [101, '102'], 'wrongIds' => [999]],
            ['id' => 209, 'label' => 'empty', $idsKey => []],
            ['id' => 0, 'label' => 'invalid'], ['id' => 210, 'label' => ' '],
        ], JSON_THROW_ON_ERROR);
        $fixture = $this->fixture([ConnectionHttpFixture::response($body), ConnectionHttpFixture::response('[]')]);
        $result = $this->gateway($fixture)->readSnapshot($this->target($type));
        $value = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame(
            [true, [['208', 'anime'], ['209', 'empty']], [208 => ['101', '102'], 209 => []], true],
            [$result->isSuccess(), array_map(static fn(RemoteTagIdentity $tag): array => [$tag->key, $tag->label], $value->catalog ?? []), $value?->membership, $value?->complete],
        );
    }

    /**
     * Tag detail and rules use recorded shapes. Setting lists contain named and unnamed resources.
     */
    #[DataProvider('labDetails')]
    public function testSnapshotReadsRolesRulesAndSettingNamesThroughEachProduct(string $type, string $version, string $detail, string $rules): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response($detail), ConnectionHttpFixture::response($rules),
            ConnectionHttpFixture::response('[{"id":1,"name":"No x265"},{"id":2}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"Indexer"}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"Client"}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"Notify"}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"List"}]'),
        ]);

        $result = $this->gateway($fixture)->readSnapshot($this->target($type));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            3 => ['release_profile' => [['id' => 1, 'name' => 'No x265'], ['id' => 2, 'name' => '']],
                'delay_profile' => [['id' => 2, 'name' => '']], 'indexer' => [['id' => 1, 'name' => 'Indexer']],
                'download_client' => [['id' => 1, 'name' => 'Client']], 'notification' => [['id' => 1, 'name' => 'Notify']],
                'import_list' => [['id' => 1, 'name' => 'List']]],
            1 => ['auto_tag_rule' => [['id' => 1, 'name' => '']]],
            4 => [],
        ], $result->getValue()->roles);
        self::assertEquals([new RemoteAutoTagRule(1, 'ATM removes', true, [1])], $result->getValue()->rules);
        self::assertSame([
            ['get', "http://servarr.test/api/$version/tag/detail", null],
            ['get', "http://servarr.test/api/$version/autotagging", null],
            ['get', "http://servarr.test/api/$version/releaseprofile", null],
            ['get', "http://servarr.test/api/$version/indexer", null],
            ['get', "http://servarr.test/api/$version/downloadclient", null],
            ['get', "http://servarr.test/api/$version/notification", null],
            ['get', "http://servarr.test/api/$version/importlist", null],
        ], $this->requests($fixture));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function labDetails(): iterable
    {
        $rules = '[{"id":1,"name":"ATM removes","removeTagsAutomatically":true,"tags":[1],"specifications":[{"name":"genre",'
            . '"implementation":"GenreSpecification","negate":false,"required":false,"fields":[{"name":"value","value":["Comedy"]}]}]}]';
        foreach (['sonarr' => ['v3', 'restrictionIds', 'seriesIds'], 'radarr' => ['v3', 'releaseProfileIds', 'movieIds'], 'lidarr' => ['v1', 'restrictionIds', 'artistIds']] as $type => [$version, $profiles, $items]) {
            $detail = sprintf(
                '[{"label":"atm-roles","delayProfileIds":[2],"importListIds":[1],"notificationIds":[1],"%1$s":[2,1],"indexerIds":[1],"downloadClientIds":[1],"autoTagIds":[],"%2$s":[],"id":3},'
                . '{"label":"atm-rule","delayProfileIds":[],"importListIds":[],"notificationIds":[],"%1$s":[],"indexerIds":[],"downloadClientIds":[],"autoTagIds":[1],"%2$s":[],"id":1},'
                . '{"label":"atm-plain","delayProfileIds":[],"importListIds":[],"notificationIds":[],"%1$s":[],"indexerIds":[],"downloadClientIds":[],"autoTagIds":[],"%2$s":[],"id":4}]',
                $profiles,
                $items,
            );
            yield $type => [$type, $version, $detail, $rules];
        }
    }

    /**
     * Sonarr 3.0.10, Radarr 3.2.2 and Lidarr 1.0.2 answer `/autotagging` with 404 and leave
     * the newer fields out of `/tag/detail`. Their rules are none, and their roles are the
     * fields they have.
     */
    public function testAnAppWithoutAutoTaggingHasNoRules(): void
    {
        $fixture = $this->fixture([
            ConnectionHttpFixture::response('[{"label":"atm-roles","delayProfileIds":[2],"notificationIds":[1],"restrictionIds":[1],"importListIds":[1],"movieIds":[],"id":3}]'),
            ConnectionHttpFixture::response('{"message":"NotFound"}', 404),
            ConnectionHttpFixture::response('', 404),
            ConnectionHttpFixture::response('[{"id":1,"required":"x265","tags":[3]}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"Notify"}]'),
            ConnectionHttpFixture::response('[{"id":1,"name":"List"}]'),
        ]);

        $result = $this->gateway($fixture)->readSnapshot($this->target('radarr'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([3 => ['release_profile' => [['id' => 1, 'name' => '']], 'delay_profile' => [['id' => 2, 'name' => '']],
            'notification' => [['id' => 1, 'name' => 'Notify']], 'import_list' => [['id' => 1, 'name' => 'List']]]], $result->getValue()->roles);
        self::assertSame([], $result->getValue()->rules);
        self::assertSame([], $fixture->diagnostics());
    }

    /** @param HttpResponse $response */
    #[DataProvider('writeFailures')]
    public function testARulesReadThatFailsKeepsTheSnapshotAndLogsAWarning(array $response): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response('[{"id":3,"label":"roles","seriesIds":[7]}]'), $response]);

        $result = $this->gateway($fixture)->readSnapshot($this->target());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue()->rules);
        self::assertSame([3 => ['7']], $result->getValue()->membership);
        self::assertCount(1, $fixture->diagnostics());
        self::assertStringContainsString(' GET http://servarr.test/api/v3/autotagging: ', $fixture->diagnostics()[0]);
    }

    /** @return array<string, array{string, string}> */
    public static function products(): array
    {
        return ['sonarr' => ['sonarr', 'seriesIds'], 'radarr' => ['radarr', 'movieIds'], 'lidarr' => ['lidarr', 'artistIds']];
    }

    /** @param HttpResponse $response */
    #[DataProvider('writeFailures')]
    public function testSnapshotFailureDoesNotBecomeAnEmptyCompleteSnapshot(array $response): void
    {
        $fixture = $this->fixture([$response]);
        $result = $this->gateway($fixture)->readSnapshot($this->target());

        self::assertSame([false, 'command_failure'], [$result->isSuccess(), $result->getSubtype()?->value]);
    }

    /** An unsupported product cannot read or write remote tags. */
    public function testUnsupportedConnectionsRefuseEveryOperationWithoutHttp(): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response()]);
        $gateway = $this->gateway($fixture);
        $target = $this->target('plex');
        $results = [
            $gateway->ensureRemoteTag($target, 'anime', ''),
            $gateway->apply($target, new RemoteTagIdentity('208', 'anime'), [], RemoteTagOperation::Add),
            $gateway->readSnapshot($target),
        ];

        self::assertSame([[false, false, false], []], [array_map(static fn(Result $result): bool => $result->isSuccess(), $results), $fixture->requests]);
    }

    /** @param list<RemoteTagItem> $items */
    #[DataProvider('emptyItems')]
    public function testEmptyOrInvalidRemoteIdsMakeNoWrite(array $items): void
    {
        $fixture = $this->fixture([ConnectionHttpFixture::response()]);
        $result = $this->gateway($fixture)->apply($this->target(), new RemoteTagIdentity('208', 'anime'), $items, RemoteTagOperation::Add);

        self::assertSame([true, [], []], [$result->isSuccess(), $result->isSuccess() ? $result->getValue()->acceptedTitleIds : null, $fixture->requests]);
    }

    /** @return array<string, array{list<RemoteTagItem>}> */
    public static function emptyItems(): array
    {
        return ['empty' => [[]], 'invalid' => [[new RemoteTagItem(10, '0', null, null), new RemoteTagItem(11, '-1', null, null)]]];
    }

    /** @param list<HttpResponse> $responses */
    private function fixture(array $responses): ConnectionHttpFixture
    {
        return new ConnectionHttpFixture(self::createStub(HttpClient::class), $responses);
    }

    /** Builds the gateway with the real tag client and scripted transport. */
    private function gateway(ConnectionHttpFixture $fixture): ServarrRemoteTagGateway
    {
        $failures = new ServarrFetchFailureTracker();

        return new ServarrRemoteTagGateway(
            new ServarrConnectionContextFactory(StubConnectionRegistry::empty()),
            new ServarrTagClient($fixture->logger, $fixture->http, $failures),
            self::createStub(ServarrTitleHolder::class),
            self::createStub(ServarrItemClient::class),
            $failures,
        );
    }

    /** Supplies an isolated connection identity for the requested product. */
    private function target(string $type = 'sonarr'): RemoteTagConnection
    {
        return new RemoteTagConnection(1, 'arr', 'Test', $type, 'http://servarr.test', 'key');
    }

    /**
     * @param Result<RemoteTagIdentity> $result
     * @return array{?string, ?string}
     */
    private function identity(Result $result): array
    {
        $value = $result->isSuccess() ? $result->getValue() : null;
        return [$value?->key, $value?->label];
    }

    /**
     * @param list<RemoteTagItemState> $states
     * @return list<array{int, string, list<string>}>
     */
    private static function states(array $states): array
    {
        $out = array_map(static fn(RemoteTagItemState $state): array => [$state->mediaTitleId, $state->remoteId, $state->tagKeys], $states);
        sort($out);

        return $out;
    }

    /** @return list<array<mixed>> */
    private function requests(ConnectionHttpFixture $fixture): array
    {
        return array_map(static fn(array $request): array => [$request[0], $request[1], $request[0] === 'get' ? null : $request[3]], $fixture->requests);
    }
}
