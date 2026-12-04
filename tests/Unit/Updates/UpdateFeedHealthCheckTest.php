<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Health\HealthSeverity;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Updates\UpdateFeedHealthCheck;
use App\Updates\UpdateSettings;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The health issue that stands while the update feed is refused.
 */
final class UpdateFeedHealthCheckTest extends TestCase
{
    public function testARefusedFeedIsAnIssueThatCannotBeDismissed(): void
    {
        $issues = $this->check('The update feed is not signed.', 'https://example.test/updates.json')->issues();

        self::assertCount(1, $issues);
        self::assertSame(['updates.feed_refused', HealthSeverity::Warning, false, '/settings/status#updates'], [$issues[0]->key, $issues[0]->severity, $issues[0]->dismissable, $issues[0]->actionUrl]);
        self::assertStringStartsWith('The update feed is not signed. No update is offered or downloaded meanwhile.', $issues[0]->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function quiet(): iterable
    {
        yield 'an accepted feed' => ['', 'https://example.test/updates.json'];
        yield 'checks turned off since' => ['The update feed is not signed.', UpdateSettings::OFF];
        yield 'a source tree' => ['The update feed is not signed.', ''];
    }

    #[DataProvider('quiet')]
    public function testNothingIsReportedOtherwise(string $refusal, string $feed): void
    {
        self::assertSame([], $this->check($refusal, $feed)->issues());
    }

    private function check(string $refusal, string $feed): UpdateFeedHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn($feed);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(
            static fn(string $key): Result => Result::successWithArray($key === 'updates.state.feed_refusal' ? ['value' => $refusal] : []),
        );

        return new UpdateFeedHealthCheck(new UpdateSettings($config), new UpdateStateRepository($settings, new ResultHandler(new SpyLogger())));
    }
}
