<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\ImageCache\IconCacheStore;
use App\MediaTable\Presets\UiPreset;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Services\IconAvailability;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What a row draws when the icon a style names is not on this machine.
 *
 * Measured on an offline Debian 13 lab guest: a style whose icon had never been fetched
 * rendered a mask with nothing behind it on all 942 rows, which is a 14 px gap with no
 * glyph, no broken-image mark and no tooltip. The row also lost the Font Awesome file-type
 * icon it had before the style, because that is drawn only when the decoration carries no
 * icon of its own, so applying the style made the row worse than leaving it alone.
 *
 * A CSS mask raises no load event, so no client-side fallback is possible and the decision
 * is the server's.
 */
final class MediaRowPresenterIconFallbackTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ICONIFY_HOST = 'api.iconify.design';

    /** One `.mkv` row, which {@see SettingsRegistry::FILE_ICON_DEFAULT_MAP} draws as a video file. */
    private const array ROW = ['id' => 1, 'filename' => 'movie.mkv', 'file_extension' => 'mkv', 'exists' => true];

    private IconCacheStore $store;
    private IconAvailability $availability;

    protected function setUp(): void
    {
        $dataDir = $this->createTemporaryDirectory('iconfallback');

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dataDir);
        $config->method('getDbDir')->willReturn($dataDir);

        $this->store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        $this->availability = new IconAvailability($this->store);
    }

    /**
     * The defect. The row falls back to the file-type icon it had before the style, and it
     * emits no wrap, because an empty 14 px wrap is the gap itself.
     */
    public function testAnUndeliverableIconLeavesTheFilenameRowItsFileTypeIcon(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->filenameCell($this->availability);

        self::assertStringNotContainsString('style-deco-icon-mask', $html, 'a mask with nothing behind it');
        self::assertStringNotContainsString('style-deco-icon-wrap', $html, 'an empty wrap is the 14 px gap');
        self::assertStringContainsString('fa-file-video', $html, 'the row lost its own file-type icon');
    }

    /** The style still colors the text. Only the icon falls back. */
    public function testTheRestOfTheDecorationSurvivesTheFallback(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->filenameCell($this->availability);

        self::assertStringContainsString('style-deco', $html);
        self::assertStringContainsString('--style-deco-text-color:#dc2626', $html);
    }

    /**
     * An icon fetched while the machine had a connection keeps rendering from the cache
     * under the data root, which was measured in the same cell. The fallback must not
     * reach it.
     */
    public function testACachedIconStillDrawsAndStillReplacesTheFileTypeIcon(): void
    {
        $this->store->storeBody(
            IconCacheStore::iconKey('iconify', 'mdi', 'rocket'),
            '<svg/>',
            'image/svg+xml',
        );
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->filenameCell($this->availability);

        self::assertStringContainsString('/ui/icons/iconify/mdi/rocket', $html);
        self::assertStringContainsString('style-deco-icon-wrap', $html);
        self::assertStringNotContainsString('fa-file-video', $html);
    }

    /**
     * A catalog that answers 404 is reachable and has nothing, which paints the same blank
     * mask by a different route.
     */
    public function testAnIconTheCatalogHasNoneOfFallsBackToo(): void
    {
        $this->store->storeMiss(IconCacheStore::iconKey('iconify', 'mdi', 'rocket'));

        $html = $this->filenameCell($this->availability);

        self::assertStringNotContainsString('style-deco-icon-mask', $html);
        self::assertStringContainsString('fa-file-video', $html);
    }

    /**
     * Only the filename column has a file-type icon to fall back to. Everywhere else the
     * decoration draws no icon and no placeholder, because a substitute nobody chose is a
     * different icon rather than a missing one.
     */
    public function testAnOrdinaryColumnDrawsNoIconAndNoPlaceholder(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->audioFormatCell($this->availability);

        self::assertStringNotContainsString('style-deco-icon-mask', $html);
        self::assertStringNotContainsString('style-deco-icon-wrap', $html);
        self::assertStringNotContainsString('fa-', $html, 'no substitute glyph anywhere else');
        self::assertStringContainsString('style-deco', $html, 'the rest of the decoration stays');
        self::assertStringContainsString('EAC3', $html);
    }

    public function testIconOnlyKeepsTheValueWhenTheIconCannotRender(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->audioFormatCell($this->availability, true);

        self::assertStringNotContainsString('data-style-icon-only', $html);
        self::assertStringContainsString('EAC3', $html);
    }

    public function testIconOnlyKeepsTheFilenameWhenTheIconCannotRender(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->filenameCell($this->availability, true);

        self::assertStringNotContainsString('data-style-icon-only', $html);
        self::assertStringContainsString('movie.mkv', $html);
        self::assertStringContainsString('fa-file-video', $html);
    }

    /**
     * A renderer with no data root behind it assumes every icon draws, which is what a
     * caller outside a request gets.
     */
    public function testWithoutAnAvailabilityTheMaskIsEmittedAsBefore(): void
    {
        $this->store->markHostDown(self::ICONIFY_HOST);

        $html = $this->filenameCell(null);

        self::assertStringContainsString('/ui/icons/iconify/mdi/rocket', $html);
    }

    /** The filename column's own metadata entry, which is what puts it on the styled path. */
    private function filenameCell(?IconAvailability $availability, bool $iconOnly = false): string
    {
        return $this->presenter('file', 'filename', 'movie.mkv', $availability, $iconOnly)
            ->renderCellFromMetadata(
                'file.filename',
                self::ROW,
                ['file.filename' => [
                    'key'            => 'file.filename',
                    'row_key'        => 'filename',
                    'display'        => ['type' => 'text'],
                    'default_format' => 'auto',
                ]],
                [],
            );
    }

    private function audioFormatCell(?IconAvailability $availability, bool $iconOnly = false): string
    {
        return $this->presenter('audio', 'format', 'EAC3', $availability, $iconOnly)
            ->renderCellFromMetadata(
                'audio.format',
                ['id' => 1, 'col_audio_format' => 'EAC3'],
                ['audio.format' => [
                    'key'            => 'audio.format',
                    'row_key'        => 'col_audio_format',
                    'display'        => ['type' => 'text'],
                    'default_format' => 'auto',
                ]],
                [],
            );
    }

    /** A preset holding one rule: this value wears an Iconify icon the machine has never fetched. */
    private function presenter(
        string $source,
        string $field,
        string $value,
        ?IconAvailability $availability,
        bool $iconOnly = false,
    ): MediaRowPresenter {
        $preset = new UiPreset(
            id       : 1,
            type     : 'style',
            name     : 'Rocket',
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'styles' => [[
                'id'         => 'rocket',
                'enabled'    => true,
                'columns'    => [['source' => $source, 'field' => $field]],
                'operator'   => 'eq',
                'values'     => [$value],
                'decoration' => [
                    'icon'        => 'mdi-rocket',
                    'iconColor'   => '',
                    'borderColor' => '',
                    'textColor'   => '#dc2626',
                    'iconOnly'    => $iconOnly,
                ],
            ]]],
            createdAt: '',
            updatedAt: '',
        );

        $evaluator = new StyleEvaluator(
            [$preset],
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );

        return new MediaRowPresenter(
            SettingsRegistry::FILE_ICON_DEFAULT_MAP,
            null,
            $evaluator,
            new LanguageUtils(),
            new ByteFormatter(),
            null,
            true,
            $availability,
        );
    }
}
