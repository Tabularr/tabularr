<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MountMapResolver;
use App\ImageCache\IconCacheStore;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Presenters\MediaRowPresenterFactory;
use App\Web\Presenters\PathDisplay;
use App\Web\Services\IconAvailability;
use PHPUnit\Framework\TestCase;

final class MediaRowPresenterFactoryTest extends TestCase
{
    private function factory(bool $styledDividers = true): MediaRowPresenterFactory
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'ui.table_styled_dividers' ? $styledDividers : false,
        );
        $pathDisplay = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));

        return new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $pathDisplay,
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        );
    }

    public function testCreateReturnsPresenterWithNullOptionalDeps(): void
    {
        $presenter = $this->factory()->create(['mkv' => 'fa-film'], null, null);

        self::assertInstanceOf(MediaRowPresenter::class, $presenter);
    }

    public function testTheSearchQueryReachesTheFilenameCellAndAnEmptyOneMarksNothing(): void
    {
        $row = ['id' => 1, 'filename' => 'Winter Camp.mkv', 'file_extension' => 'mkv', 'exists' => true];

        self::assertStringContainsString(
            '<span class="filename-cell-text"><mark class="filename-match">Winter</mark> Camp.mkv</span>',
            $this->factory()->create([], null, null, 'winter')->renderCellFromMetadata('file.filename', $row, [], []),
        );
        self::assertStringNotContainsString(
            '<mark',
            $this->factory()->create([], null, null, '')->renderCellFromMetadata('file.filename', $row, [], []),
        );
    }

    public function testCreateReturnsFreshInstancePerCall(): void
    {
        $factory = $this->factory();

        $first  = $factory->create([], null, null);
        $second = $factory->create([], null, null);

        self::assertInstanceOf(MediaRowPresenter::class, $first);
        self::assertInstanceOf(MediaRowPresenter::class, $second);
        // Built per render. Never a shared/cached instance.
        self::assertNotSame($first, $second);
    }

    public function testCreateReadsStyledDividersFromConfigEachCall(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->expects(self::exactly(2))
            ->method('settingBool')
            ->with('ui.table_styled_dividers')
            ->willReturnOnConsecutiveCalls(true, false);
        $pathDisplay = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $factory = new MediaRowPresenterFactory(
            new LanguageUtils(),
            new ByteFormatter(),
            $pathDisplay,
            $config,
            new IconAvailability(new IconCacheStore($config, self::createStub(LoggerInterface::class))),
        );

        $metadata = ['audio.format' => [
            'row_key' => 'audio_formats',
            'display' => ['type' => 'text'],
            'default_format' => 'auto',
        ]];
        $row = ['id' => 1, 'audio_formats' => 'AAC | AC3'];

        $on = $factory->create([], null, null)->renderCellFromMetadata('audio.format', $row, $metadata, []);
        $off = $factory->create([], null, null)->renderCellFromMetadata('audio.format', $row, $metadata, []);

        self::assertStringContainsString('mv-sep', $on);
        self::assertSame('AAC | AC3', $off);
    }
}
