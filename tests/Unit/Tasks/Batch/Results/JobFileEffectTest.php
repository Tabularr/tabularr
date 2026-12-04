<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the persisted effect independently of resolution accounting. */
final class JobFileEffectTest extends TestCase
{
    /** @return iterable<string, array{ProcessOutcome, JobFileEffect|null}> */
    public static function outcomes(): iterable
    {
        yield 'deferred' => [ProcessOutcome::deferred(), JobFileEffect::Deferred];
        yield 'changed' => [ProcessOutcome::changed(), JobFileEffect::Changed];
        yield 'dry run' => [ProcessOutcome::wouldChange(), JobFileEffect::WouldChange];
        yield 'matched' => [ProcessOutcome::matched(), null];
        yield 'evaluated' => [ProcessOutcome::evaluated(), null];
        yield 'skipped' => [ProcessOutcome::skipped(), null];
        yield 'failed' => [ProcessOutcome::failed(), null];
    }

    #[DataProvider('outcomes')]
    public function testOutcomeEffects(ProcessOutcome $outcome, ?JobFileEffect $effect): void
    {
        self::assertSame($effect, JobFileEffect::fromOutcome($outcome));
    }
}
