<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Realtime\Mercure\Events\TopbarPagesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\Feature;
use App\Web\Services\TopbarPagesNotifier;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Services/TopbarPagesNotifier.php
 * Which settings count as a feature's switch, and the one event a changed switch publishes on the topic every page reads.
 */
final class TopbarPagesNotifierTest extends TestCase
{
    /**
     * The switches of a feature with a page change which pages the top bar shows, and the wrong
     * episode guard's two switches change what Metadata Matches counts there while matching is off,
     * so each of them counts. Online Presets changes nothing the bar shows.
     */
    public function testEverySwitchThatChangesTheTopBarCountsAndNoOtherSettingDoes(): void
    {
        foreach (Feature::cases() as $feature) {
            foreach ($feature->switches() as $switch) {
                self::assertSame($feature !== Feature::OnlinePresets, TopbarPagesNotifier::isTopbarSwitch($switch->key), $switch->key);
            }
        }
        self::assertTrue(TopbarPagesNotifier::isTopbarSwitch(ShownEpisodeKind::Another->setting()));
        self::assertTrue(TopbarPagesNotifier::isTopbarSwitch(ShownEpisodeKind::Unmatched->setting()));

        self::assertFalse(TopbarPagesNotifier::isTopbarSwitch('new_subtitles.enabled.extra'));
        self::assertFalse(TopbarPagesNotifier::isTopbarSwitch('minimum_log_level'));
        self::assertFalse(TopbarPagesNotifier::isTopbarSwitch(''));
    }

    public function testAChangePublishesTheTopbarEventOnTheTasksTopic(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())
            ->method('publishEvent')
            ->with(MercureTopics::tasks(), self::isInstanceOf(TopbarPagesChangedEvent::class))
            ->willReturn(Result::success());

        (new TopbarPagesNotifier($publisher, new ResultHandler(self::createStub(LoggerInterface::class))))->changed();
    }

    public function testAFailedPublishIsLoggedAndNeverThrown(): void
    {
        $publisher = self::createConfiguredStub(MercurePublisher::class, ['publishEvent' => Result::dependencyFailure('The hub is away.')]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method(self::anything());

        (new TopbarPagesNotifier($publisher, new ResultHandler($logger)))->changed();
    }
}
