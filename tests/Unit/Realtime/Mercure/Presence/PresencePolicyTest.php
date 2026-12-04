<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Presence;

use App\Realtime\Mercure\Presence\PresencePolicy;
use App\Realtime\Mercure\Presence\PresenceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see PresencePolicy::permitsPublish}. The full 2×3 decision matrix that
 * decides whether a publish is allowed for a resolved presence state.
 *
 * Both policies agree on the authoritative answers (publish when Present, skip when
 * Absent) and differ only on Unknown: FailOpen publishes, FailClosed skips.
 */
final class PresencePolicyTest extends TestCase
{
    /**
     * @param PresenceState $state
     */
    #[DataProvider('decisions')]
    public function testPermitsPublish(PresencePolicy $policy, PresenceState $state, bool $expected): void
    {
        self::assertSame($expected, $policy->permitsPublish($state));
    }

    /**
     * @return array<string, array{PresencePolicy, PresenceState, bool}>
     */
    public static function decisions(): array
    {
        return [
            // Both policies publish on a known-present subscriber…
            'open + present'    => [PresencePolicy::FailOpen,   PresenceState::Present, true],
            'closed + present'  => [PresencePolicy::FailClosed, PresenceState::Present, true],
            // …and both suppress on a known-absent one.
            'open + absent'     => [PresencePolicy::FailOpen,   PresenceState::Absent,  false],
            'closed + absent'   => [PresencePolicy::FailClosed, PresenceState::Absent,  false],
            // They diverge only on Unknown.
            'open + unknown'    => [PresencePolicy::FailOpen,   PresenceState::Unknown, true],
            'closed + unknown'  => [PresencePolicy::FailClosed, PresenceState::Unknown, false],
        ];
    }
}
