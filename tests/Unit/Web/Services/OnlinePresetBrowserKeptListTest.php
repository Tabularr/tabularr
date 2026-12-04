<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\Migration\PresetShapes;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\OnlinePresets\OnlinePresetListStore;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\UiPresetRepository;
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
 * Holds that a preset of the list a page shows is read from the kept list, whatever its age within the
 * month, so its details and its drawing on the library wait for no website.
 */
final class OnlinePresetBrowserKeptListTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_790_000_000;

    public function testAPresetOfAnOlderKeptListIsReadWithoutAskingTheWebsite(): void
    {
        $root = $this->createTemporaryDirectory('online-kept');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($root);
        $config->method('getDbDir')->willReturn('');
        $file = json_encode(['version' => 1, 'preset_type' => 'filter', 'name' => 'Shared', 'config' => ['rules' => [['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['HEVC']]]]], JSON_THROW_ON_ERROR);
        $entry = OnlinePresetEntry::fromList(['id' => '0000000a', 'kind' => 'filter', 'name' => 'Shared', 'number' => 1, 'file' => $file]);
        self::assertNotNull($entry);
        $readAt = self::NOW - 2 * SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS;
        self::assertTrue((new OnlinePresetListStore($config, new SpyLogger()))->write([$entry], $readAt, false));
        $down = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => ''];
        $http = new ScriptedHttpClient([$down, $down, $down]);
        $appDir = self::createStub(Config::class);
        $appDir->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $browser = new OnlinePresetBrowser(
            OnlinePresetsFactory::of($http, $config, new OnlinePresetSwitch([true])),
            new PresetTemplateRepository(self::createStub(Config::class), new SpyLogger()),
            new PresetFileReader(new PresetShapes(), null),
            new PresetSourceSeal($root . '/runtime/key'),
            new PresetCards(new StyleSampler(new PresetPreviewFactory()), FixedLibraryRegistry::withMusic()),
            self::createStub(UiPresetRepository::class),
            self::createStub(PresetSources::class),
            new IncludedTagSets($appDir, new SpyLogger()),
        );

        $first = $browser->listed('filter', '0000000a', self::NOW);
        $second = $browser->listed('filter', '0000000a', self::NOW);

        self::assertTrue($first->isSuccess() && $second->isSuccess(), 'A preset of the kept list was not found.');
        self::assertSame('Shared', $second->getValue()->name);
        self::assertSame([], $http->sent, 'Opening a preset of a list the page shows asked the website.');
    }
}
