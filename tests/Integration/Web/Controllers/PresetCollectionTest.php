<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MediaTable\Presets\PresetSource;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\OnlinePresetController;
use App\Web\Controllers\PresetFlowController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\PresetSourceSeal;
use Override;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * A collection: one review for its presets of every kind, from its link, Send All, or Copy All's file, and
 * what each already saved here says of its version. Nothing is saved by a review.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class PresetCollectionTest extends ControllerDatabaseTest
{
    private const string COLLECTION = 'c0ffee12';

    private ScriptedHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new ScriptedHttpClient([]);
        parent::setUp();
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '0')->isSuccess());
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function definitionOverrides(): array
    {
        return [HttpClient::class => $this->http];
    }

    public function testACollectionsLinkIsReviewedWholeWithOnlinePresetsOff(): void
    {
        $this->http->answerNext($this->collection([
            ['a1b2c3d4', 'filter', SamplePresets::filter('Only Remuxes', ['remux'])],
            ['b1b2c3d4', 'style', SamplePresets::style()],
            ['d1b2c3d4', 'filter', SamplePresets::file('filter', 'Moods', ['rules' => [['source' => 'title', 'field' => 'mood', 'operator' => 'eq', 'values' => ['calm']]]])],
        ]));
        $response = $this->linked('https://presets.tabularr.com/c/' . self::COLLECTION . '/a-4k-hdr-library');

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['A 4K HDR library', 'okapi-example', 0], [$this->responseValue($response, 'data.collection.name'), $this->responseValue($response, 'data.collection.author'), $this->responseValue($response, 'data.collection.number')], 'The website gives a collection no version.');
        self::assertSame(['filter', 'style', 'filter'], array_column((array) $this->responseValue($response, 'data.members'), 'kind'));
        self::assertSame(['new', 'new', 'new'], array_column(array_column((array) $this->responseValue($response, 'data.members'), 'saved'), 'state'));
        self::assertSame('', $this->responseValue($response, 'data.members.0.refused'));
        self::assertStringContainsString('mood', Cast::toString($this->responseValue($response, 'data.members.2.refused')));
        self::assertTrue($this->service(PresetSourceSeal::class)->holds(PresetSource::claimed($this->responseValue($response, 'data.members.0.source')) ?? self::fail('No source.'), Cast::toString($this->responseValue($response, 'data.members.0.fingerprint')), Cast::toString($this->responseValue($response, 'data.members.0.seal'))));
        self::assertSame(['https://presets.tabularr.com/api/2/collections/c0ffee12.json'], array_column($this->http->sent, 'url'));
        self::assertSame(0, $this->userPresets());
    }

    /** A tag set of a collection is listed with what it holds, for the Title Tags page to import, and the review saves nothing of it. */
    public function testACollectionsTagSetIsListedWithWhatItHolds(): void
    {
        $this->http->answerNext($this->collection([
            ['a1b2c3d4', 'filter', SamplePresets::filter('Only Remuxes', ['remux'])],
            ['e1b2c3d4', 'tag_set', SamplePresets::tagSet('Format Marks')],
            ['f1b2c3d4', 'tag_set', '{"version": 1, "preset_type": "tag_set", "name": "Broken", "config": {"tags": "x"}}'],
        ]));
        $response = $this->linked('https://presets.tabularr.com/c/' . self::COLLECTION);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['filter', 'tag_set', 'tag_set'], array_column((array) $this->responseValue($response, 'data.members'), 'kind'));
        self::assertSame('Member e1b2c3d4', $this->responseValue($response, 'data.members.1.entry.name'));
        self::assertSame('', $this->responseValue($response, 'data.members.1.refused'), 'A tag set this version reads was refused.');
        self::assertSame('2 tags in Video, 2 rules, which arrive turned off', $this->responseValue($response, 'data.members.1.summary'));
        self::assertNotSame('', $this->responseValue($response, 'data.members.2.refused'), 'A tag set this version cannot read was not refused.');
        self::assertSame(0, $this->userPresets());
    }

    public function testATagSetInCopyAllsFileIsListedAsATagSet(): void
    {
        $file = (string) json_encode(['version' => 1, 'collection' => ['id' => self::COLLECTION, 'name' => 'A 4K HDR library'], 'presets' => [
            json_decode(SamplePresets::column(), true),
            json_decode(SamplePresets::tagSet('Format Marks'), true),
            json_decode(SamplePresets::tagSet('Broken Marks', config: ['category' => 'Video']), true),
        ]]);
        $response = $this->service(PresetFlowController::class)->checkCollectionFile($this->post(['file' => $file]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['column', 'tag_set', 'tag_set'], array_column((array) $this->responseValue($response, 'data.members'), 'kind'));
        self::assertSame(['', ''], array_slice(array_column((array) $this->responseValue($response, 'data.members'), 'refused'), 0, 2));
        self::assertSame('Format Marks', $this->responseValue($response, 'data.members.1.name'));
        self::assertNotSame('', $this->responseValue($response, 'data.members.2.refused'));
        self::assertSame('Broken Marks', $this->responseValue($response, 'data.members.2.name'), 'A refused tag set is listed with no name.');
        self::assertSame('2 tags in Video, 2 rules, which arrive turned off', $this->responseValue($response, 'data.members.1.summary'));
        self::assertSame([], $this->http->sent);
    }

    /** Send All's address can be opened by any page too, so its page learns here whether to ask the person first. */
    public function testACollectionsAddressThatOpenedByItselfAsksTheWebsiteNothing(): void
    {
        $arrived = fn(): Response => $this->service(OnlinePresetController::class)->collection($this->post(['link' => 'https://presets.tabularr.com/c/' . self::COLLECTION, 'arrival' => '1']));

        self::assertSame([200, ['ask_first' => true]], [$arrived()->getStatusCode(), $this->responseValue($arrived(), 'data')]);
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '1')->isSuccess());
        self::assertSame(['ask_first' => false], $this->responseValue($arrived(), 'data'));
        self::assertSame([], $this->http->sent, 'The website was asked before the person agreed.');
    }

    public function testEachMemberSaysWhatIsSavedOfItHere(): void
    {
        $file = SamplePresets::filter('Only Remuxes', ['remux']);
        $this->http->answerNext($this->collection([['a1b2c3d4', 'filter', $file]], 3), $this->collection([['a1b2c3d4', 'filter', $file]], 3));
        $first = $this->linked('https://presets.tabularr.com/c/' . self::COLLECTION);
        $saved = $this->save($first, 0);

        $again = $this->linked('https://presets.tabularr.com/c/' . self::COLLECTION);
        self::assertSame(['same', $saved, 'Saved'], [$this->responseValue($again, 'data.members.0.saved.state'), $this->responseValue($again, 'data.members.0.saved.preset_id'), $this->responseValue($again, 'data.members.0.saved.preset_name')]);
    }

    public function testCopyAllsFileIsReviewedHereAndAsksNothing(): void
    {
        $file = (string) json_encode(['version' => 1, 'collection' => ['id' => self::COLLECTION, 'name' => 'A 4K HDR library', 'author' => 'okapi-example', 'description' => 'What I use.', 'number' => 2], 'presets' => [
            (array) json_decode(SamplePresets::filter('Only Remuxes', ['remux']), true) + ['source' => ['id' => 'a1b2c3d4', 'author' => 'okapi-example', 'license' => 'CC0 1.0', 'number' => 1]],
            json_decode(SamplePresets::column(), true),
            'not a preset',
        ]]);
        $response = $this->service(PresetFlowController::class)->checkCollectionFile($this->post(['file' => $file]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['filter', 'column', ''], array_column((array) $this->responseValue($response, 'data.members'), 'kind'));
        self::assertSame(['', '', 'This file is not a Media Table preset.'], array_column((array) $this->responseValue($response, 'data.members'), 'refused'));
        self::assertSame('', $this->responseValue($response, 'data.members.0.seal'));
        self::assertSame([], $this->http->sent);
    }

    /** Copy All on the website names the author as `by`, and its texts are a stranger's, cleaned as the website's answer is. */
    public function testCopyAllsFileNamesItsAuthorAndShowsOnlyVisibleText(): void
    {
        $file = (string) json_encode(['version' => 1, 'collection' => ['id' => self::COLLECTION, 'name' => "A 4K \u{202E}HDR library", 'by' => "okapi\u{200B}-example", 'url' => 'https://presets.tabularr.com/c/' . self::COLLECTION], 'presets' => [
            json_decode(SamplePresets::column(), true),
        ]]);
        $response = $this->service(PresetFlowController::class)->checkCollectionFile($this->post(['file' => $file]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['A 4K HDR library', 'okapi-example'], [$this->responseValue($response, 'data.collection.name'), $this->responseValue($response, 'data.collection.author')]);
        self::assertSame(0, $this->responseValue($response, 'data.collection.number'), 'The review names a version the website never gave the collection.');
    }

    /** A collection's text past the limit is refused by its size before it is decoded. */
    public function testACollectionPastTheLimitIsRefusedByItsSize(): void
    {
        $file = (string) json_encode(['version' => 1, 'collection' => ['name' => 'Big'], 'presets' => [json_decode(SamplePresets::column(), true)]]);
        $response = $this->service(PresetFlowController::class)->checkCollectionFile($this->post(['file' => $file . str_repeat(' ', 3 * 1024 * 1024 - strlen($file))]));

        self::assertSame(422, $response->getStatusCode(), $response->getBody());
        self::assertSame('The collection is 3.00 MB, and a collection takes at most 2.00 MB.', $this->responseValue($response, 'error'));
    }

    public function testATextThatIsNoCollectionIsRefused(): void
    {
        foreach (['{}', '[]', 'not json', (string) json_encode(['collection' => ['name' => 'x'], 'presets' => 'x'])] as $file) {
            self::assertSame(422, $this->service(PresetFlowController::class)->checkCollectionFile($this->post(['file' => $file]))->getStatusCode(), $file);
        }
        self::assertSame(302, $this->received('c0ffee12')->getStatusCode());
        // The Media Table at /media, because a new install sends its home page to Setup's Welcome, which opens no review.
        self::assertSame('/media#collection-review=c0ffee12', $this->received('c0ffee12')->getHeaders()['Location'] ?? '');
        self::assertSame('/', $this->received('nope')->getHeaders()['Location'] ?? '');
    }

    private function received(string $id): Response
    {
        return $this->service(OnlinePresetController::class)->receivedCollection((new Request('GET', '/presets/import/collection/' . $id, [], [], [], []))->withRouteParams(['id' => $id]));
    }

    private function linked(string $link): Response
    {
        return $this->service(OnlinePresetController::class)->collection($this->post(['link' => $link]));
    }

    /** Saves one member as the review's Save All does, and answers its id. */
    private function save(Response $review, int $member): string
    {
        $config = (array) $this->responseValue($review, "data.members.{$member}.config");
        $response = $this->service(MediaTablePresetController::class)->saveFilterPreset($this->post([
            'name' => 'Saved', 'preset_id' => '', 'rules_json' => (string) json_encode($config['rules'] ?? []), 'additional_files' => Cast::toString($config['additional_files'] ?? ''),
            'source_json' => (string) json_encode($this->responseValue($review, "data.members.{$member}.source")),
            'source_fingerprint' => Cast::toString($this->responseValue($review, "data.members.{$member}.fingerprint")),
            'source_seal' => Cast::toString($this->responseValue($review, "data.members.{$member}.seal")),
        ]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Cast::toString($this->responseValue($response, 'data.saved_preset_id'));
    }

    private function userPresets(): int
    {
        return Cast::toInt($this->db->querySingle('SELECT COUNT(*) FROM ui_presets WHERE is_system = 0'));
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/media/presets/online/collection', [], [], $body, ['Accept' => 'application/json']);
    }

    /**
     * @param list<array{string, string, string}> $members
     * @return HttpResponse
     */
    private function collection(array $members, int $number = 1): array
    {
        $presets = array_map(static fn(array $member): array => ['id' => $member[0], 'kind' => $member[1], 'name' => 'Member ' . $member[0], 'category' => 'Video', 'description' => '', 'words' => '', 'author' => 'okapi-example', 'license' => 'CC BY 4.0', 'number' => $number, 'file' => $member[2]], $members);

        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['version' => 2, 'collection' => ['id' => self::COLLECTION, 'name' => 'A 4K HDR library', 'description' => 'What I use.', 'author' => 'okapi-example', 'login' => 'okapi-example', 'presets' => array_column($members, 0), 'url' => '/c/' . self::COLLECTION . '/a-4k-hdr-library'], 'presets' => $presets]), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
    }
}
