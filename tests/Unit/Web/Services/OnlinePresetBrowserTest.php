<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\PresetBrowser\PresetBrowser;
use App\Web\PresetBrowser\PresetCards;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\StyleSampler;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Security\PresetSourceSeal;
use App\Web\Services\OnlinePresetBrowser;
use App\Web\Services\PresetSources;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OnlinePresetsFactory;
use Tests\Support\OnlinePresetSwitch;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * Holds what Online shows of the website's list: each preset's card and standing, read from the list
 * alone, and the details of one with no request when the list carries its file.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class OnlinePresetBrowserTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private ScriptedHttpClient $http;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('online-browser');
    }

    /**
     * @param list<array<string, mixed>> $presets
     * @param HttpResponse ...$more
     */
    private function browser(array $presets, array ...$more): OnlinePresetBrowser
    {
        $list = ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 1, 'presets' => $presets], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $this->http = new ScriptedHttpClient([$list, ...array_values($more)]);
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $config->method('getDbDir')->willReturn('');

        return new OnlinePresetBrowser(
            OnlinePresetsFactory::of($this->http, $config, new OnlinePresetSwitch([true])),
            new PresetTemplateRepository(self::createStub(Config::class), new SpyLogger()),
            new PresetFileReader(new PresetShapes(), null),
            new PresetSourceSeal($this->root . '/runtime/key'),
            new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic()),
            self::createStub(UiPresetRepository::class),
            self::createStub(PresetSources::class),
            self::tagSets(),
        );
    }

    private static function tagSets(): IncludedTagSets
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));

        return new IncludedTagSets($config, new SpyLogger());
    }

    /**
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function filter(string $id, string $field, array $more = []): array
    {
        $file = json_encode(['version' => 1, 'preset_type' => 'filter', 'name' => 'Shared ' . $id, 'config' => ['rules' => [['source' => 'video', 'field' => $field, 'operator' => 'eq', 'values' => ['HEVC']]]]], JSON_THROW_ON_ERROR);

        return ['id' => $id, 'kind' => 'filter', 'name' => 'Shared ' . $id, 'category' => 'Video', 'description' => '', 'words' => '', 'author' => 'okapi-example', 'license' => 'CC BY 4.0',
            'number' => 2, 'published' => '2026-09-26', 'updated' => date('Y-m-d'), 'rating' => ['count' => 38, 'average' => 4.7, 'order' => 4.5], 'saves' => 298, 'file' => $file] + $more;
    }

    public function testEachPresetCarriesItsCardAndStandingFromTheListAlone(): void
    {
        $listed = $this->browser([self::filter('00000001', 'format'), self::filter('00000002', 'no_such_field')])->list('filter', time());

        self::assertTrue($listed->isSuccess());
        [$good, $refused] = $listed->getValue()['presets'];
        self::assertSame(['count' => 38, 'average' => 4.7, 'order' => 4.5], $good['standing']);
        self::assertSame([298, '2026-09-26', true], [$good['saves'], $good['published'], $good['recent']]);
        $rule = Cast::toStringKeyedArray(Cast::toList(Cast::toStringKeyedArray($good['card'])['rules'] ?? null)[0] ?? null);
        self::assertSame('Video Format', $rule['field'] ?? null);
        self::assertSame('', $good['refused']);
        self::assertSame('https://presets.tabularr.com/p/00000001', $good['page']);
        self::assertNotSame('', $refused['refused'], 'A preset this version cannot read is not said so.');
        self::assertNull($refused['card']);
        self::assertCount(1, $this->http->sent, 'Drawing the cards asked the website.');
    }

    /** Building a card takes milliseconds, and 1,500 of them took 12 seconds a request, so they are built once for each list. */
    public function testTheCardsAreBuiltOnceForAListAndKeptBesideIt(): void
    {
        $browser = $this->browser([self::filter('00000001', 'format'), self::filter('00000002', 'no_such_field')]);
        $now = 1_790_000_000;
        self::assertTrue($browser->list('filter', $now)->isSuccess());
        self::assertCount(1, glob($this->root . '/cache/online-presets-cards-*.json') ?: [], 'The cards were not kept beside the list.');
        $this->markKeptCard();

        $again = $browser->list('filter', $now + 60);

        self::assertTrue($again->isSuccess());
        [$good, $refused] = $again->getValue()['presets'];
        self::assertSame('As kept', self::ruleField($good), 'The cards were built again for the same list.');
        self::assertNotSame('', $refused['refused']);
        self::assertNull($refused['card']);
        self::assertCount(1, $this->http->sent);
    }

    public function testTheCardsOfAnEarlierListOrAnotherBuildAreBuiltAgain(): void
    {
        $list = ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 1, 'presets' => [self::filter('00000001', 'format')]], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $browser = $this->browser([self::filter('00000001', 'format')], $list);
        $now = 1_790_000_000;
        self::assertTrue($browser->list('filter', $now)->isSuccess());

        $this->markKeptCard('Tabularr 0.0.1 abc');
        self::assertSame('Video Format', self::ruleField($browser->list('filter', $now + 60)->getValue()['presets'][0]), 'Cards another build made were shown.');

        $this->markKeptCard();
        self::assertSame('Video Format', self::ruleField($browser->list('filter', $now + SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS)->getValue()['presets'][0]), 'The cards of the list before were shown.');
        self::assertCount(2, $this->http->sent);
    }

    public function testTheKeptCardsGoWithTheList(): void
    {
        self::assertTrue($this->browser([self::filter('00000001', 'format')])->list('filter', time())->isSuccess());
        self::assertNotSame([], glob($this->root . '/cache/online-presets-cards-*.json') ?: []);
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $config->method('getDbDir')->willReturn('');

        self::assertTrue(OnlinePresetsFactory::of(new ScriptedHttpClient([]), $config)->forget());

        self::assertSame([], glob($this->root . '/cache/online-presets*') ?: []);
    }

    /** Writes another field into the kept card of the first filter, and another build when one is given. */
    private function markKeptCard(string $build = ''): void
    {
        $path = $this->root . '/cache/online-presets-cards-filter.json';
        self::assertFileExists($path);
        $kept = Cast::toStringKeyedArray(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
        $marked = array_replace_recursive($kept, ['cards' => ['00000001' => ['card' => ['rules' => [['field' => 'As kept']]]]]], $build === '' ? [] : ['build' => $build]);
        file_put_contents($path, json_encode($marked, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $browsed */
    private static function ruleField(array $browsed): mixed
    {
        return Cast::toStringKeyedArray(Cast::toList(Cast::toStringKeyedArray($browsed['card'])['rules'] ?? null)[0] ?? null)['field'] ?? null;
    }

    public function testAListSaysHowLongItIsKeptWithoutAskingSoAPageReadsItAgainAfter(): void
    {
        $browser = $this->browser([self::filter('00000001', 'format')]);
        $now = 1_790_000_000;

        $read = $browser->list('filter', $now);
        $later = $browser->list('filter', $now + 3600);
        $over = $browser->list('filter', $now + SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS - 1);

        self::assertTrue($read->isSuccess() && $later->isSuccess() && $over->isSuccess());
        self::assertSame(SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS, $read->getValue()['fresh_for'] ?? null, 'The list does not say how long it is kept.');
        self::assertSame(SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS - 3600, $later->getValue()['fresh_for'] ?? null);
        self::assertSame(1, $over->getValue()['fresh_for'] ?? null);
        self::assertCount(1, $this->http->sent, 'A kept list asked the website again.');
    }

    public function testThePresetsDetailsAskNothingWhenTheListHasItsFile(): void
    {
        $online = $this->browser([self::filter('00000001', 'format')]);
        $cards = new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic());
        $browser = new PresetBrowser(new PresetTemplateRepository(self::createStub(Config::class), new SpyLogger()), $cards, $online, self::tagSets());

        $details = $browser->onlineDetails('filter', '00000001', time());

        self::assertTrue($details->isSuccess());
        self::assertSame(1, $details->getValue()['details']['size']);
        self::assertSame(self::filter('00000001', 'format')['file'], $details->getValue()['details']['file'], 'The File tab shows a file this install wrote in place of the author’s.');
        self::assertNull($details->getValue()['preview']);
        self::assertCount(1, $this->http->sent);
    }

    /** Import of an Online tag set reads the file its details hold, which names the release its author made it with. */
    public function testATagSetsDetailsHoldTheWebsitesOwnFile(): void
    {
        $included = Cast::toStringKeyedArray(json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/templates/tag_set/starter-rules.json'), true, 64, JSON_THROW_ON_ERROR));
        $file = json_encode(['version' => 1, 'made_with' => '0.1.0', 'preset_type' => 'tag_set', 'name' => 'Shared Rules', 'config' => IncludedTagSets::fileOf($included)['config']], JSON_THROW_ON_ERROR);
        $entry = ['kind' => 'tag_set', 'name' => 'Shared Rules', 'file' => $file] + self::filter('00000001', 'format');
        $browser = new PresetBrowser(new PresetTemplateRepository(self::createStub(Config::class), new SpyLogger()), new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic()), $this->browser([$entry]), self::tagSets());

        $details = $browser->onlineDetails('tag_set', '00000001', time());

        self::assertTrue($details->isSuccess(), $details->getMessage());
        self::assertSame($file, $details->getValue()['details']['file'], 'The details hold a file this install wrote in place of the author’s.');
        self::assertCount(1, $this->http->sent);
    }

    public function testAListWithoutTheFileAsksForThePresetOnceAndHandsItToImport(): void
    {
        $entry = self::filter('00000001', 'format');
        $preset = ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 2, 'preset' => $entry], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $online = $this->browser([['file' => ''] + $entry], $preset);
        $browser = new PresetBrowser(new PresetTemplateRepository(self::createStub(Config::class), new SpyLogger()), new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic()), $online, self::tagSets());

        $details = $browser->onlineDetails('filter', '00000001', time());

        self::assertTrue($details->isSuccess());
        self::assertSame(1, $details->getValue()['details']['size']);
        self::assertSame('00000001', $details->getValue()['preview']['source']['id'] ?? null);
        self::assertCount(2, $this->http->sent);
    }
}
