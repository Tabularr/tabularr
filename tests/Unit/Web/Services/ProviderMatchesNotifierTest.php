<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Services\ProviderMatchesNotifier;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Services/ProviderMatchesNotifier.php
 * The one event a decision on Metadata Matches publishes on the topic every page reads.
 */
final class ProviderMatchesNotifierTest extends TestCase
{
    public function testAChangePublishesTheMatchesEventOnTheTasksTopic(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())
            ->method('publishEvent')
            ->with(MercureTopics::tasks(), self::isInstanceOf(ProviderMatchesChangedEvent::class))
            ->willReturn(Result::success());

        (new ProviderMatchesNotifier($publisher, new ResultHandler(self::createStub(LoggerInterface::class))))->changed();
    }

    public function testAFailedPublishIsLoggedAndNeverThrown(): void
    {
        $publisher = self::createConfiguredStub(MercurePublisher::class, ['publishEvent' => Result::dependencyFailure('The hub is away.')]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method(self::anything());

        (new ProviderMatchesNotifier($publisher, new ResultHandler($logger)))->changed();
    }
}
