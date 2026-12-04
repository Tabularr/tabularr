<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Tasks\Triggers\TriggerOutcome;
use PHPUnit\Framework\TestCase;

/** Trigger labels describe the receipt while stored outcomes retain their identity. */
final class TriggerOutcomeTest extends TestCase
{
    public function testACreatedRunIsLabeledAcceptedAndStoredAsQueued(): void
    {
        self::assertSame('Accepted', TriggerOutcome::Queued->label());
        self::assertSame('queued', TriggerOutcome::Queued->value);
    }
}
