<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Services\SubtitleManager\SubtitleViewState;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

final class SubtitleViewStateTest extends TestCase
{
    public function testReadsEveryRememberedField(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnMap([
            ['subtitle_manager.show_external', true],
            ['subtitle_manager.show_embedded', false],
            ['subtitle_manager.show_image_based', true],
            ['subtitle_manager.preview_collapsed', false],
            ['subtitle_manager.auto_scroll', true],
        ]);
        $config->method('settingString')->willReturnMap([
            ['subtitle_manager.language', 'ES'],
            ['subtitle_manager.columns', 'status,flags,bogus'],
            ['subtitle_manager.video_size', 'small'],
            ['subtitle_manager.cover_video_size', 'huge'],
        ]);

        self::assertSame(
            ['external' => true, 'embedded' => false, 'image_based' => true, 'preview_collapsed' => false, 'auto_scroll' => true, 'language' => 'es', 'columns' => ['flags', 'status'], 'video_size' => 'small', 'cover_video_size' => ''],
            $this->state($config, self::createStub(AppSettingsRepository::class))->read(),
        );
    }

    public function testAStoredLanguageThatIsNotACodeReadsAsEveryLanguage(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([
            ['subtitle_manager.language', '<script>'],
            ['subtitle_manager.columns', ''],
            ['subtitle_manager.video_size', ''],
            ['subtitle_manager.cover_video_size', ''],
        ]);

        $read = $this->state($config, self::createStub(AppSettingsRepository::class))->read();

        self::assertSame('', $read['language']);
        self::assertSame([], $read['columns']);
    }

    public function testWritesEachFieldToItsOwnKeyInItsOwnForm(): void
    {
        $writes = [];
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::exactly(8))->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$writes): Result {
            $writes[] = [$key, $value];

            return Result::successWithBool(true);
        });
        $state = $this->state(self::createStub(Config::class), $settings);

        self::assertTrue($state->write('embedded', '0')->isSuccess());
        self::assertTrue($state->write('preview_collapsed', '1')->isSuccess());
        self::assertTrue($state->write('language', 'pt-BR')->isSuccess());
        self::assertTrue($state->write('language', '??')->isSuccess());
        self::assertTrue($state->write('columns', 'cues, language ,nothing')->isSuccess());
        self::assertTrue($state->write('video_size', 'large')->isSuccess());
        self::assertTrue($state->write('cover_video_size', 'hidden')->isSuccess());
        self::assertTrue($state->write('auto_scroll', '0')->isSuccess());

        self::assertSame([
            ['subtitle_manager.show_embedded', '0'],
            ['subtitle_manager.preview_collapsed', '1'],
            ['subtitle_manager.language', 'pt-br'],
            ['subtitle_manager.language', '??'],
            ['subtitle_manager.columns', 'language,cues'],
            ['subtitle_manager.video_size', 'large'],
            ['subtitle_manager.cover_video_size', 'hidden'],
            ['subtitle_manager.auto_scroll', '0'],
        ], $writes);
    }

    public function testRefusesAnUnknownFieldASwitchThatIsNotOneOrZeroAndAnUnknownSize(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::never())->method('upsertRaw');
        $state = $this->state(self::createStub(Config::class), $settings);

        self::assertTrue($state->write('theme', 'dark')->isFailure());
        self::assertTrue($state->write('external', 'yes')->isFailure());
        self::assertTrue($state->write('video_size', 'huge')->isFailure());
        self::assertTrue($state->write('cover_video_size', '')->isFailure());
    }

    private function state(Config $config, AppSettingsRepository $settings): SubtitleViewState
    {
        return new SubtitleViewState($config, $settings, new ResultHandler(FileTransferFactory::silentLogger()));
    }
}
