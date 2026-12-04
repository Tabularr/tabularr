<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetSource;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\OnlinePresetController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Security\PresetSourceSeal;
use App\Web\Services\IncludedPresets;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * Online Presets through its endpoints: the list, a preview as Import would read it, the save with its
 * source, and the switch.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class OnlinePresetControllerTest extends ControllerDatabaseTest
{
    private const string ID = 'a1b2c3d4';

    private ScriptedHttpClient $http;

    private Response $last;

    protected function setUp(): void
    {
        $this->http = new ScriptedHttpClient([]);
        parent::setUp();
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '1')->isSuccess());
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function definitionOverrides(): array
    {
        return [HttpClient::class => $this->http];
    }

    public function testTheListLeavesOutWhatComesWithThisVersion(): void
    {
        $this->script($this->list([
            ['id' => IncludedPresets::id('filter', 'hdr-metadata'), 'author' => 'Tabularr'],
            ['id' => self::ID],
            ['id' => '00000009', 'kind' => 'style'],
        ]));
        $response = $this->listed('filter');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([self::ID], array_column((array) $this->responseValue($response, 'data.presets'), 'id'));
        self::assertSame('https://presets.tabularr.com/p/a1b2c3d4', $this->responseValue($response, 'data.presets.0.url'));
        self::assertSame(['quality, hdr'], $this->responseValue($response, 'data.presets.0.keywords'));
        self::assertTrue($this->responseValue($response, 'data.kept'));
        $this->listed('column');
        $this->listed('style');
        self::assertCount(1, $this->http->sent, 'A builder asked for the list again.');
    }

    /** The website's build makes an id of the kind and the file's name, and the list is narrowed by the same. */
    public function testAnIncludedPresetsIdIsTheWebsites(): void
    {
        $build = (string) file_get_contents(__DIR__ . '/../../../../presets/src/Preview/CatalogBuilder.php');

        self::assertStringContainsString("substr(hash('sha256', \$template['kind']->value . '/' . \$template['id']), 0, 8)", $build);
        self::assertSame(substr(hash('sha256', 'filter/hdr-metadata'), 0, 8), IncludedPresets::id('filter', 'hdr-metadata'));
    }

    public function testAPreviewIsWhatImportWouldTakeInWords(): void
    {
        $this->script($this->preset('filter', SamplePresets::filter('Only Remuxes', ['remux'])));
        $response = $this->previewed('filter');

        self::assertSame('', $this->responseValue($response, 'data.refused'));
        self::assertSame('release', $this->responseValue($response, 'data.config.rules.0.source'));
        self::assertSame([], $this->responseValue($response, 'data.notes'));
        self::assertStringStartsWith('The preset was made with', $this->text($response, 'data.made_with'));
        self::assertSame('Shows the files that meet this condition:', $this->responseValue($response, 'data.words.lead'));
        self::assertStringContainsString('Quality Name contains “remux”', $this->text($response, 'data.words.lines.0.text'));
        self::assertSame(['id' => self::ID, 'author' => 'marlowe-example', 'license' => 'CC BY 4.0', 'number' => 2, 'changed' => false, 'description' => 'It finds.', 'category' => 'Video', 'words' => 'quality, hdr'], $this->responseValue($response, 'data.source'));
        self::assertTrue($this->service(PresetSourceSeal::class)->holds(PresetSource::claimed($this->responseValue($response, 'data.source')) ?? self::fail('The source is none.'), $this->text($response, 'data.fingerprint'), $this->text($response, 'data.seal')));
        self::assertSame(0, $this->userPresets(), 'A preview saved a preset.');
    }

    /** A pasted link or Send asks for that one preset with Online Presets off, and the review is Online's. */
    public function testAPastedLinkIsReviewedWithOnlinePresetsOff(): void
    {
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '0')->isSuccess());
        $this->script($this->preset('filter', SamplePresets::filter('Only Remuxes', ['remux'])), $this->preset('filter', SamplePresets::filter('Only Remuxes', ['remux'])));

        foreach (['filter', ''] as $type) {
            $response = $this->linked($type, ' https://presets.tabularr.com/p/' . self::ID . '/only-remuxes?from=x ');
            self::assertSame(200, $response->getStatusCode(), $response->getBody());
            self::assertSame(['filter', true, ''], [$this->responseValue($response, 'data.kind'), $this->responseValue($response, 'data.named'), $this->responseValue($response, 'data.refused')]);
            self::assertSame(['description' => 'It finds.', 'category' => 'Video', 'words' => 'quality, hdr'], array_intersect_key((array) $this->responseValue($response, 'data.source'), ['description' => 1, 'category' => 1, 'words' => 1]));
            self::assertTrue($this->service(PresetSourceSeal::class)->holds(PresetSource::claimed($this->responseValue($response, 'data.source')) ?? self::fail('The source is none.'), $this->text($response, 'data.fingerprint'), $this->text($response, 'data.seal')));
        }
        self::assertSame(array_fill(0, 2, 'https://presets.tabularr.com/api/2/presets/a1b2c3d4.json'), array_column($this->http->sent, 'url'));
        self::assertFileDoesNotExist($this->root . '/cache/online-presets.json');
        self::assertSame(0, $this->userPresets(), 'A review saved a preset.');
    }

    /**
     * The address Send to My Tabularr opens can be opened by any page, so the page it opens first learns here
     * whether to ask the person, which asks the website nothing with Online Presets on or off.
     */
    public function testAnAddressThatOpenedByItselfAsksTheWebsiteNothing(): void
    {
        $arrived = fn(): Response => $this->last = $this->service(OnlinePresetController::class)->link($this->post(['type' => '', 'link' => 'https://presets.tabularr.com/p/' . self::ID, 'arrival' => '1']));

        self::assertSame([200, ['ask_first' => false]], [$arrived()->getStatusCode(), $this->responseValue($this->last, 'data')]);
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '0')->isSuccess());
        self::assertSame([200, ['ask_first' => true]], [$arrived()->getStatusCode(), $this->responseValue($this->last, 'data')]);
        self::assertSame([], $this->http->sent, 'The website was asked before the person agreed.');
        self::assertSame(422, $this->service(OnlinePresetController::class)->link($this->post(['type' => '', 'link' => 'https://example.com/p/' . self::ID, 'arrival' => '1']))->getStatusCode());
    }

    /** A tag set sent from the website goes to the Title Tags page's own review, with its file as the website gave it. */
    public function testASentTagSetIsHandedToTheTitleTagsPage(): void
    {
        $set = '{"version":1,"preset_type":"tag_set","name":"Home Theater Formats"}';
        $this->script($this->preset('tag_set', $set), $this->preset('tag_set', $set));

        $sent = $this->linked('', 'https://presets.tabularr.com/p/' . self::ID);
        self::assertSame(200, $sent->getStatusCode(), $sent->getBody());
        self::assertSame(['tag_set', $set, ''], [$this->responseValue($sent, 'data.kind'), $this->responseValue($sent, 'data.file'), $this->responseValue($sent, 'data.seal')]);

        $inABuilder = $this->linked('filter', 'https://presets.tabularr.com/p/' . self::ID);
        self::assertSame(422, $inABuilder->getStatusCode());
        self::assertStringContainsString('Title Tags', $this->text($inABuilder, 'error'));
    }

    public function testATextThatIsNoPresetsLinkAsksNothing(): void
    {
        foreach (['https://presets.tabularr.com/submit', 'https://example.com/p/a1b2c3d4', 'http://presets.tabularr.com/p/a1b2c3d4', '{"name": "x"}', ''] as $text) {
            $response = $this->linked('filter', $text);
            self::assertSame([422, false], [$response->getStatusCode(), $this->responseValue($response, 'ok')], $text);
        }
        self::assertSame(400, $this->linked('rename', 'https://presets.tabularr.com/p/' . self::ID)->getStatusCode());
        self::assertSame([], $this->http->sent);
    }

    public function testALinkToAPresetOfAnotherKindIsRefusedInThatBuilder(): void
    {
        $this->script($this->preset('style', SamplePresets::style()));

        self::assertSame([502, 'unreadable'], [$this->linked('filter', 'https://presets.tabularr.com/p/' . self::ID)->getStatusCode(), $this->responseValue($this->last, 'problem')]);
    }

    /**
     * Send to My Tabularr opens a page here, which saves nothing and asks nothing until the person's review. It opens
     * the Media Table at /media, because a new install sends its home page to Setup's Welcome, which opens no review.
     */
    public function testWhatSendToMyTabularrOpensAsksAndSavesNothing(): void
    {
        $controller = $this->service(OnlinePresetController::class);
        $opened = static fn(string $id): Response => $controller->received((new Request('GET', '/presets/import/' . $id, [], [], [], []))->withRouteParams(['id' => $id]));

        self::assertSame([302, '/media#preset-review=' . self::ID], [$opened(self::ID)->getStatusCode(), $opened(self::ID)->getHeaders()['Location'] ?? '']);
        foreach (['A1B2C3D4', '../../x', 'a1b2c3d4"><script>', ''] as $id) {
            self::assertSame('/', $opened($id)->getHeaders()['Location'] ?? '', $id);
        }
        self::assertSame([], $this->http->sent);
        self::assertSame(0, $this->userPresets());
    }

    public function testThatANamedPresetWasSavedIsToldWithOnlinePresetsOff(): void
    {
        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '0')->isSuccess());
        $this->script(['ok' => true, 'status' => 204, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => '']);
        $controller = $this->service(OnlinePresetController::class);

        self::assertFalse($this->responseValue($controller->saved($this->post(['id' => self::ID])), 'data.told'));
        self::assertTrue($this->responseValue($controller->saved($this->post(['id' => self::ID, 'named' => '1'])), 'data.told'));
        self::assertCount(1, $this->http->sent);
    }

    /** The daily list says which saved preset has a newer version, so knowing it asks nothing more. */
    public function testTheListSaysWhichVersionIsTheLatestAndOffAsksNothing(): void
    {
        $this->script($this->list([['id' => self::ID, 'number' => 3, 'updated' => '2026-11-22', 'note' => 'Adds HDR Vivid.']]));
        $controller = $this->service(OnlinePresetController::class);

        $response = $controller->newer($this->post(['type' => 'filter']));
        self::assertSame(['number' => 3, 'updated' => '2026-11-22', 'note' => 'Adds HDR Vivid.'], $this->responseValue($response, 'data.versions.' . self::ID));
        $controller->newer($this->post(['type' => 'filter']));
        self::assertCount(1, $this->http->sent, 'Each look at the versions asked again.');

        self::assertTrue($this->service(AppSettingsRepository::class)->upsertRaw(OnlinePresets::SETTING, '0')->isSuccess());
        self::assertSame([], $this->responseValue($controller->newer($this->post(['type' => 'filter'])), 'data.versions'));
        self::assertCount(1, $this->http->sent);
    }

    /** See What Changed reads the newer version from the list's file when it has one, and asks for it when not. */
    public function testTheUpdateReviewSaysWhatChangesAndWhetherYouChangedIt(): void
    {
        $two = SamplePresets::filter('Only Remuxes', ['remux']);
        $this->script($this->preset('filter', $two, ['number' => 2]));
        $preview = $this->previewed('filter');
        $saved = $this->savedPreset('filter', $preview);

        $three = SamplePresets::filter('Only Remuxes', ['remux', 'bdremux']);
        $this->script($this->list([['id' => self::ID, 'number' => 3, 'note' => 'Adds BD remuxes.', 'file' => $three]]));
        $response = $this->service(OnlinePresetController::class)->update($this->post(['type' => 'filter', 'preset_id' => $saved]));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame([2, 3, 'Adds BD remuxes.', false], [$this->responseValue($response, 'data.from_number'), $this->responseValue($response, 'data.source.number'), $this->responseValue($response, 'data.note'), $this->responseValue($response, 'data.mine_changed')]);
        self::assertSame(['added', 'removed'], array_column((array) $this->responseValue($response, 'data.changes'), 'change'));
        self::assertTrue($this->service(PresetSourceSeal::class)->holds(PresetSource::claimed($this->responseValue($response, 'data.source')) ?? self::fail('No source.'), $this->text($response, 'data.fingerprint'), $this->text($response, 'data.seal')));
        self::assertCount(2, $this->http->sent, 'The list held the file, and the website was asked for it.');

        // A list without the file: the one preset is asked for.
        $this->resetList();
        $this->script($this->list([['id' => self::ID, 'number' => 3]]), $this->preset('filter', $three, ['number' => 3]));
        $response = $this->service(OnlinePresetController::class)->update($this->post(['type' => 'filter', 'preset_id' => $saved]));
        self::assertSame(['added', 'removed'], array_column((array) $this->responseValue($response, 'data.changes'), 'change'));
        self::assertSame('https://presets.tabularr.com/api/2/presets/a1b2c3d4.json', $this->http->sent[3]['url'] ?? null);
    }

    public function testAPresetFromNowhereHasNoUpdate(): void
    {
        $controller = $this->service(MediaTablePresetController::class);
        $saved = $controller->saveFilterPreset($this->post(['name' => 'Mine', 'preset_id' => '', 'rules_json' => '[]', 'additional_files' => '']));
        $id = Cast::toString($this->responseValue($saved, 'data.saved_preset_id'));

        foreach (['', '999999', $id] as $presetId) {
            self::assertSame(404, $this->service(OnlinePresetController::class)->update($this->post(['type' => 'filter', 'preset_id' => $presetId]))->getStatusCode(), $presetId);
        }
        self::assertSame([], $this->http->sent);
    }

    public function testAPartThisVersionLacksIsNamedAndLeftOut(): void
    {
        $this->script($this->preset('column', SamplePresets::file('column', 'Wide', [['key' => 'file.filename', 'enabled' => true], ['key' => 'title.from_later', 'enabled' => true]])));
        $response = $this->previewed('column');

        self::assertSame(['Column 2: “title.from_later” is not a column this version knows. The column was left out.'], $this->responseValue($response, 'data.notes'));
        self::assertCount(1, (array) $this->responseValue($response, 'data.config'));
        self::assertTrue($this->responseValue($response, 'data.source.changed'), 'One that lost a part reads as its author made it.');
        self::assertTrue($this->service(PresetSourceSeal::class)->holds(PresetSource::claimed($this->responseValue($response, 'data.source')) ?? self::fail('The source is none.'), $this->text($response, 'data.fingerprint'), $this->text($response, 'data.seal')));
    }

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach (PresetFileReader::KINDS as $kind) {
            yield $kind => [$kind];
        }
    }

    /** A save stores another shape than a browser posts, which must not read as an edit of any preset. */
    #[DataProvider('kinds')]
    public function testEveryPresetSavedAsItWasPreviewedIsTheWebsites(string $kind): void
    {
        $stored = [];
        foreach ($this->service(PresetTemplateRepository::class)->listTemplates($kind)->getValue() as $template) {
            $this->script($this->preset($kind, (string) json_encode(PresetFile::of($kind, $template['name'], $template['config']))));
            $preview = $this->previewed($kind);
            self::assertSame(['', []], [$this->responseValue($preview, 'data.refused'), $this->responseValue($preview, 'data.notes')], $template['id']);
            $stored[$template['id']] = $this->savedSource($kind, $preview);
        }

        self::assertNotSame([], $stored);
        self::assertSame([], array_filter($stored, static fn(mixed $source): bool => !is_array($source) || $source['origin'] !== 'online' || $source['changed'] !== false));
    }

    public function testTheBrowsersOtherRequestsDoNotWaitForTheWebsite(): void
    {
        $before = session_save_path();
        session_save_path($this->createTemporaryDirectory('sessions'));
        $answers = [$this->list([['id' => self::ID]]), $this->preset('filter', SamplePresets::filter()), ['ok' => true, 'status' => 204, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => '']];
        try {
            foreach ([fn(): Response => $this->listed('filter'), fn(): Response => $this->previewed('filter'), fn(): Response => $this->service(OnlinePresetController::class)->saved($this->post(['id' => self::ID]))] as $ask) {
                self::assertTrue(@session_start(['use_cookies' => false, 'cache_limiter' => '']));
                $this->script(array_shift($answers) ?? self::fail('No answer is left.'));
                self::assertSame(200, $ask()->getStatusCode());
                self::assertSame(PHP_SESSION_NONE, session_status(), 'The session’s lock was held while the website was asked.');
            }
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
            session_id('');
            session_save_path((string) $before);
        }
    }

    public function testAPresetWithPartsThatImportRefusesComesInWithoutThem(): void
    {
        $style = static fn(array $decoration): array => ['enabled' => true, 'columns' => [['source' => 'release', 'field' => 'quality_name']], 'operator' => 'contains', 'values' => ['remux'], 'when' => [], 'decoration' => $decoration];
        $this->script($this->preset('style', (string) json_encode(['version' => 1, 'preset_type' => 'style', 'name' => 'Loud', 'config' => ['version' => 2, 'styles' => [
            $style(['textColor' => 'red;background:url(https://example.com/x)', 'fillColor' => 'style-red']),
            $style(['icon' => 'https://example.com/x.svg', 'fillColor' => 'style-red']),
        ]]])));
        $response = $this->previewed('style');

        self::assertSame('', $this->responseValue($response, 'data.refused'));
        self::assertStringNotContainsString('example.com', (string) json_encode([$this->responseValue($response, 'data.config'), $this->responseValue($response, 'data.words')], JSON_UNESCAPED_SLASHES));
        self::assertCount(2, (array) $this->responseValue($response, 'data.notes'));
        self::assertSame([true, 'online'], [(($source = $this->savedSource('style', $response)) ?? [])['changed'] ?? null, $source['origin'] ?? null]);
    }

    public function testAFilterThatWouldLoseARuleIsRefusedAndShowsNothing(): void
    {
        $this->script($this->preset('filter', SamplePresets::file('filter', 'Moods', ['rules' => [
            ['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => ['remux']],
            ['source' => 'title', 'field' => 'mood', 'operator' => 'eq', 'values' => ['calm']],
        ]])));
        $response = $this->previewed('filter');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('mood', $this->text($response, 'data.refused'));
        self::assertSame([], $this->responseValue($response, 'data.config'));
        self::assertNull($this->responseValue($response, 'data.words'));
    }

    public function testAFileOfAnotherKindOrFormatIsRefused(): void
    {
        foreach ([SamplePresets::style(), 'not json', '{"version": 99, "preset_type": "filter", "name": "x", "config": {"rules": []}}', '[]'] as $file) {
            $this->script($this->preset('filter', $file));
            self::assertNotSame('', $this->responseValue($this->previewed('filter'), 'data.refused'), $file);
        }
        $this->script($this->preset('style', SamplePresets::style()));
        self::assertSame([502, 'unreadable'], [$this->previewed('filter')->getStatusCode(), $this->responseValue($this->last, 'problem')]);
    }

    public function testWhatAStrangerWroteIsDataInEveryAnswer(): void
    {
        $evil = '"><img src=x onerror=alert(1)>';
        $this->script($this->list([['id' => self::ID, 'name' => $evil, 'author' => $evil, 'description' => $evil]]), $this->preset('filter', SamplePresets::filter($evil, [$evil]), ['name' => $evil]));

        foreach ([$this->listed('filter'), $this->previewed('filter')] as $response) {
            self::assertStringStartsWith('application/json', $response->getHeaders()['Content-Type'] ?? '');
        }
    }

    public function testEachProblemIsNamedForTheBuilder(): void
    {
        $this->script(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_COULDNT_RESOLVE_HOST, 'content_type' => ''], ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => 'text/html']);

        $response = $this->listed('filter');
        self::assertSame([502, 'unreached', true, OnlinePresetProblem::Unreached->sentence()], [$response->getStatusCode(), $this->responseValue($response, 'problem'), $this->responseValue($response, 'passing'), $this->responseValue($response, 'error')]);
        self::assertContains($this->responseValue($response, 'retry_in'), [59, 60], 'The failed read did not say that Tabularr waits a minute from now.');
        $again = $this->listed('filter');
        self::assertSame(['unreached', true], [$this->responseValue($again, 'problem'), $this->responseValue($again, 'passing')], 'The wait did not say what failed.');
        self::assertContains($this->responseValue($again, 'retry_in'), [58, 59, 60], 'The wait did not say when Tabularr asks again.');
        self::assertCount(1, $this->http->sent, 'Try Again during the wait asked the website.');
        $response = $this->previewed('filter');
        self::assertSame(['gone', false], [$this->responseValue($response, 'problem'), $this->responseValue($response, 'passing')]);
    }

    public function testABuildersTypeIsOneOfThree(): void
    {
        foreach (['', 'tracks', 'rename', 'filter/..'] as $type) {
            self::assertSame(400, $this->listed($type)->getStatusCode());
            self::assertSame(400, $this->previewed($type)->getStatusCode());
        }
        self::assertSame([], $this->http->sent);
    }

    public function testTurningItOffThroughEitherSaveRemovesTheListAndStopsTheRequests(): void
    {
        $settings = $this->service(SettingsSaveController::class);
        foreach ([
            fn(): Response => $settings->save($this->post(['key' => OnlinePresets::SETTING, 'value' => '0'])),
            fn(): Response => $settings->saveMediaTablePage($this->post([OnlinePresets::SETTING => '0'])),
        ] as $turnOff) {
            self::assertSame(200, $settings->save($this->post(['key' => OnlinePresets::SETTING, 'value' => '1']))->getStatusCode());
            $this->script($this->list([['id' => self::ID]]));
            $this->listed('filter');
            self::assertFileExists($this->root . '/cache/online-presets.json');

            self::assertSame(200, $turnOff()->getStatusCode());
            self::assertFileDoesNotExist($this->root . '/cache/online-presets.json');
            $this->http->sent = [];
            $response = $this->listed('filter');
            self::assertSame([409, 'off'], [$response->getStatusCode(), $this->responseValue($response, 'problem')]);
            self::assertSame('off', $this->responseValue($this->previewed('filter'), 'problem'));
            self::assertSame([], $this->http->sent);
        }
    }

    public function testTheWebsiteIsToldOfASaveAndItsAnswerDecidesNothing(): void
    {
        $this->script(['ok' => true, 'status' => 204, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => ''], ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => '']);
        foreach ([true, false] as $isTold) {
            $response = $this->service(OnlinePresetController::class)->saved($this->post(['id' => self::ID]));
            self::assertSame([200, true, $isTold], [$response->getStatusCode(), $this->responseValue($response, 'ok'), $this->responseValue($response, 'data.told')]);
        }
        self::assertSame('https://presets.tabularr.com/api/2/presets/a1b2c3d4/saved', $this->http->sent[0]['url']);
    }

    public function testAPresetThatIsGoneIsMarkedInTheList(): void
    {
        $this->script($this->list([['id' => self::ID]]), ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => 'application/json']);
        self::assertFalse($this->responseValue($this->listed('filter'), 'data.presets.0.gone'));

        $response = $this->previewed('filter');
        self::assertSame(['gone', 'This preset is no longer on presets.tabularr.com.'], [$this->responseValue($response, 'problem'), $this->responseValue($response, 'error')]);
        self::assertTrue($this->responseValue($this->listed('filter'), 'data.presets.0.gone'));
    }

    private function text(Response $response, string $path): string
    {
        return Cast::toString($this->responseValue($response, $path));
    }

    /**
     * What is stored of a preview that is saved as the builder saves it.
     *
     * @return array<string, mixed>|null
     */
    private function savedSource(string $kind, Response $preview): ?array
    {
        $config = json_decode((string) json_encode($this->responseValue($preview, 'data.config')), true);
        self::assertIsArray($config);
        $fields = ['name' => 'Saved', 'preset_id' => '', 'source_json' => (string) json_encode($this->responseValue($preview, 'data.source')), 'source_fingerprint' => $this->text($preview, 'data.fingerprint'), 'source_seal' => $this->text($preview, 'data.seal')];
        $controller = $this->service(MediaTablePresetController::class);
        $response = match ($kind) {
            'column' => $controller->saveColumnPreset($this->post(['columns_json' => (string) json_encode($config)] + $fields)),
            'filter' => $controller->saveFilterPreset($this->post(['rules_json' => (string) json_encode($config['rules'] ?? []), 'additional_files' => Cast::toString($config['additional_files'] ?? '')] + $fields)),
            default  => $controller->saveStylePreset($this->post(['config_json' => (string) json_encode($config)] + $fields)),
        };
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var array<string, mixed>|null */
        return json_decode(Cast::toString($this->db->querySingle('SELECT source_json FROM ui_presets WHERE id = ' . Cast::toInt($this->responseValue($response, 'data.saved_preset_id')))), true);
    }

    /** The id of a preview that is saved as the builder saves it. */
    private function savedPreset(string $kind, Response $preview): string
    {
        $config = json_decode((string) json_encode($this->responseValue($preview, 'data.config')), true);
        self::assertIsArray($config);
        $fields = ['name' => 'Saved', 'preset_id' => '', 'source_json' => (string) json_encode($this->responseValue($preview, 'data.source')), 'source_fingerprint' => $this->text($preview, 'data.fingerprint'), 'source_seal' => $this->text($preview, 'data.seal')];
        $response = $this->service(MediaTablePresetController::class)->saveFilterPreset($this->post(['rules_json' => (string) json_encode($config['rules'] ?? []), 'additional_files' => Cast::toString($config['additional_files'] ?? '')] + $fields));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame($kind, 'filter');

        return Cast::toString($this->responseValue($response, 'data.saved_preset_id'));
    }

    private function resetList(): void
    {
        @unlink($this->root . '/cache/online-presets.json');
    }

    private function userPresets(): int
    {
        return Cast::toInt($this->db->querySingle('SELECT COUNT(*) FROM ui_presets WHERE is_system = 0'));
    }

    private function listed(string $type): Response
    {
        return $this->last = $this->service(OnlinePresetController::class)->list($this->post(['type' => $type]));
    }

    private function linked(string $type, string $link): Response
    {
        return $this->last = $this->service(OnlinePresetController::class)->link($this->post(['type' => $type, 'link' => $link]));
    }

    private function previewed(string $type): Response
    {
        return $this->last = $this->service(OnlinePresetController::class)->preview($this->post(['type' => $type, 'id' => self::ID]));
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/media/presets/online', [], [], $body, ['Accept' => 'application/json']);
    }

    /** @param HttpResponse ...$responses */
    private function script(array ...$responses): void
    {
        $this->http->answerNext(...array_values($responses));
    }

    /**
     * @param list<array<string, mixed>> $presets
     * @return HttpResponse
     */
    private function list(array $presets): array
    {
        return self::answer(['version' => 1, 'presets' => array_map(static fn(array $preset): array => $preset + self::entry('filter'), $presets)]);
    }

    /**
     * @param array<string, mixed> $entry
     * @return HttpResponse
     */
    private function preset(string $kind, string $file, array $entry = []): array
    {
        return self::answer(['version' => 2, 'preset' => ['file' => $file] + $entry + self::entry($kind)]);
    }

    /** @return array<string, mixed> */
    private static function entry(string $kind): array
    {
        return ['id' => self::ID, 'kind' => $kind, 'name' => 'Only Remuxes', 'category' => 'Video', 'description' => 'It finds.', 'words' => 'quality, hdr', 'author' => 'marlowe-example', 'license' => 'CC BY 4.0', 'number' => 2, 'made_with' => 'Tabularr 0.1.0-beta'];
    }

    /**
     * @param array<string, mixed> $data
     * @return HttpResponse
     */
    private static function answer(array $data): array
    {
        return ['ok' => true, 'status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json; charset=utf-8'];
    }
}
