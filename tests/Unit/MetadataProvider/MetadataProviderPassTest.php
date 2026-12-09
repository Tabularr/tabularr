<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use PHPUnit\Framework\TestCase;

final class MetadataProviderPassTest extends TestCase
{
    public function testAPassRunsUntilTheNetworkFailureLimit(): void
    {
        $pass = new MetadataProviderPass();

        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT; $i++) {
            $pass->recordNetworkFailure();
        }
        self::assertFalse($pass->isOver());

        $pass->recordNetworkFailure();
        self::assertSame(MetadataProviderFailure::Unreachable, $pass->endedBy());
    }

    public function testAnAnswerStartsTheCountOver(): void
    {
        $pass = new MetadataProviderPass();

        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT; $i++) {
            $pass->recordNetworkFailure();
        }
        $pass->recordAnswer();
        $pass->recordNetworkFailure();

        self::assertFalse($pass->isOver());
    }

    public function testEveryAnswerIsCountedAndEach429OnItsOwn(): void
    {
        $pass = new MetadataProviderPass();

        $pass->recordAnswer(429);
        $pass->recordAnswer(429);
        $pass->recordAnswer();
        $pass->recordNetworkFailure();
        $pass->recordAnswer(404);

        self::assertSame(4, $pass->answers());
        self::assertSame(2, $pass->throttledAnswers());
    }

    /**
     * A pass saved by a lane that ends its process and read back by the lane that starts again
     * counts on from the same answers and runs, so a fifth failure in a row still ends it, and a
     * pass that ended stays ended.
     */
    public function testAPassReadBackFromItsSaveCountsOnFromTheSameRuns(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(429);
        $pass->recordAnswer();
        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT; $i++) {
            $pass->recordNetworkFailure();
        }

        $again = MetadataProviderPass::fromSaved(self::stored($pass->toSaved()));
        self::assertSame([2, 1, null, false], [$again->answers(), $again->throttledAnswers(), $again->endedBy(), $again->isOver()]);
        $again->recordNetworkFailure();
        self::assertSame(MetadataProviderFailure::Unreachable, $again->endedBy(), 'The run of failures went on across the save.');

        $ended = MetadataProviderPass::fromSaved(self::stored($again->toSaved()));
        self::assertTrue($ended->isOver());
        self::assertSame(MetadataProviderFailure::Unreachable, $ended->endedBy());
    }

    public function testARunOfServerErrorsGoesOnAcrossTheSave(): void
    {
        $pass = new MetadataProviderPass();
        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT; $i++) {
            $pass->recordAnswer(503);
        }

        $again = MetadataProviderPass::fromSaved(self::stored($pass->toSaved()));
        self::assertFalse($again->isOver());
        $again->recordAnswer(500);
        self::assertSame(MetadataProviderFailure::Unreachable, $again->endedBy(), 'The run of server errors went on across the save.');
    }

    public function testARunOfServerErrorsEndsThePassAsAProviderThatStoppedAnswering(): void
    {
        $pass = new MetadataProviderPass();

        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT; $i++) {
            $pass->recordAnswer(503);
        }
        self::assertFalse($pass->isOver(), 'One batch of titles the provider fails does not end the pass.');

        $pass->recordAnswer(500);
        self::assertSame(MetadataProviderFailure::Unreachable, $pass->endedBy());
    }

    public function testAnAnswerThatIsNoServerErrorStartsTheRunOfServerErrorsOver(): void
    {
        $pass = new MetadataProviderPass();

        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT; $i++) {
            $pass->recordAnswer(502);
        }
        // A 404 proves the provider answers, and a 429 says only that it is busy.
        $pass->recordAnswer(429);
        $pass->recordAnswer(404);
        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT; $i++) {
            $pass->recordAnswer(502);
        }

        self::assertFalse($pass->isOver());
    }

    /**
     * The failures that come while a run of server errors is open wait, so a run that ends the pass
     * counts against none of its titles, and a run that an answer breaks counts all of them.
     */
    public function testAFailureInARunOfServerErrorsCountsOnlyOnceTheRunIsBroken(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(500);
        self::assertSame([], $pass->failuresToCount([1, 2]), 'The run is open, so the failures wait.');
        $pass->recordAnswer(200);
        self::assertSame([1, 2, 3], $pass->failuresToCount([3]), 'An answer broke the run, so every held failure counts.');
        self::assertSame([], $pass->failuresToCount([]));
    }

    public function testARunOfServerErrorsThatEndsThePassCountsNoneOfItsFailures(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(500);
        self::assertSame([], $pass->failuresToCount([1, 2]));
        for ($i = 1; $i < SettingsRegistry::METADATA_PROVIDER_SERVER_ERROR_LIMIT; $i++) {
            $pass->recordAnswer(503);
        }
        self::assertSame(MetadataProviderFailure::Unreachable, $pass->endedBy());
        self::assertSame([], $pass->failuresToCount([3]));
        self::assertSame([], $pass->failuresToCount([], passEnds: true), 'Nothing is held for the end either.');
    }

    /** A pass that runs to its end with a run still open counts the failures it holds. */
    public function testThePassEndCountsTheFailuresOfARunThatDidNotEndIt(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(500);
        self::assertSame([], $pass->failuresToCount([4]));

        self::assertSame([4], $pass->failuresToCount([], passEnds: true));
    }

    /** A pass that another reason ends counts what it holds, as every failure counted before. */
    public function testAPassARefusedKeyEndsCountsTheFailuresItHolds(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(500);
        self::assertSame([], $pass->failuresToCount([5]));
        $pass->recordKeyRefused();

        self::assertSame([5, 6], $pass->failuresToCount([6]));
    }

    /** The held failures travel with the pass when a scan's provider lane saves it to wait. */
    public function testTheHeldFailuresGoOnAcrossTheSave(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordAnswer(500);
        $pass->failuresToCount([7, 8]);

        $resumed = MetadataProviderPass::fromSaved(self::stored($pass->toSaved()));
        $resumed->recordAnswer(200);
        self::assertSame([7, 8], $resumed->failuresToCount([]));
    }

    public function testARefusedKeyEndsThePassAndTheFirstReasonStays(): void
    {
        $pass = new MetadataProviderPass();

        $pass->recordKeyRefused();
        for ($i = 0; $i < SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT; $i++) {
            $pass->recordNetworkFailure();
        }
        $pass->recordAnswer();

        self::assertSame(MetadataProviderFailure::KeyRefused, $pass->endedBy());
    }

    /**
     * Sends a saved state through JSON and back, as runtime.db stores it.
     *
     * @param array<string, mixed> $saved
     *
     * @return array<mixed>
     */
    private static function stored(array $saved): array
    {
        $decoded = json_decode((string) json_encode($saved), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * A pass whose few requests all went unanswered says why before it reaches the count that ends
     * it, so a small library with a provider down still names the provider, and a pass that got an
     * answer does not.
     */
    public function testAPassWithNoAnswerSaysWhyBeforeItEnds(): void
    {
        $pass = new MetadataProviderPass();
        $pass->recordNetworkFailure(ConnectionFailure::Refused);

        self::assertFalse($pass->isOver());
        self::assertNull($pass->connectionFailure());
        self::assertSame(ConnectionFailure::Refused, $pass->unansweredFailure());

        $pass->recordAnswer();
        $pass->recordNetworkFailure(ConnectionFailure::Refused);
        self::assertNull($pass->unansweredFailure(), 'A provider that answered once is not named as down.');
    }
}
