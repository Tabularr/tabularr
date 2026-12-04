<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Web\Controllers\MediaDetailController;
use App\Web\Presenters\TitleBackdrop;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The detail panel's band reads its images through the `ui.show_banner_in_detail` setting. The
 * order itself is TitleBackdropTest's.
 */
final class MediaDetailControllerArtworkTest extends TestCase
{
    private const array DETAIL = [
        'kind'   => 'movie',
        'banner' => '/art/banner.jpg',
        'fanart' => '/art/fanart.jpg',
        'poster' => '/art/poster.jpg',
    ];

    public function testTheBannerSettingLeadsWithTheBanner(): void
    {
        self::assertSame(['/art/banner.jpg', '/art/fanart.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER], $this->backdropUrls('banner'));
    }

    public function testTheFanartSettingLeadsWithTheFanart(): void
    {
        self::assertSame(['/art/fanart.jpg', '/art/banner.jpg', '/art/poster.jpg', TitleBackdrop::PLACEHOLDER], $this->backdropUrls('fanart'));
    }

    /** A band with no background shows the placeholder, which the None setting draws. */
    public function testTheNoneSettingDrawsThePlaceholder(): void
    {
        self::assertSame([TitleBackdrop::PLACEHOLDER], $this->backdropUrls('none'));
    }

    /** An unset setting reads the registry's default, which draws the banner first. */
    public function testAnUnsetSettingReadsTheDefault(): void
    {
        self::assertSame('/art/banner.jpg', $this->backdropUrls(null)[0] ?? '');
    }

    /** @return list<string> */
    private function backdropUrls(?string $setting): array
    {
        $controller = (new ReflectionClass(MediaDetailController::class))->newInstanceWithoutConstructor();
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray($setting === null ? [] : ['value' => $setting]));
        (new \ReflectionProperty(MediaDetailController::class, 'appSettingsRepository'))->setValue($controller, $settings);
        $backdrop = (new ReflectionMethod(MediaDetailController::class, 'backdrop'))->invoke($controller, self::DETAIL);

        self::assertInstanceOf(TitleBackdrop::class, $backdrop);

        return array_column($backdrop->candidates, 'url');
    }
}
