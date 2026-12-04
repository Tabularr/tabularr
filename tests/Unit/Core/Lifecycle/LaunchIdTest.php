<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\LaunchId;
use PHPUnit\Framework\TestCase;

/**
 * The launch id is only useful if it is the SAME within one run and DIFFERENT across two,
 * and if absence reads as "cannot tell" rather than as a change. Everything here is one of
 * those three properties.
 *
 * @see \App\Core\Lifecycle\LaunchId
 */
final class LaunchIdTest extends TestCase
{
    private string|false $previousEnv = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = getenv(LaunchId::LAUNCH_ID_ENV);
        LaunchId::overrideForTests(null);
    }

    protected function tearDown(): void
    {
        LaunchId::overrideForTests(null);
        if ($this->previousEnv === false) {
            putenv(LaunchId::LAUNCH_ID_ENV);
        } else {
            putenv(LaunchId::LAUNCH_ID_ENV . '=' . $this->previousEnv);
        }
        parent::tearDown();
    }

    public function testReadsTheValueTheSupervisorExported(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV . '=9f1c2ab34de5');

        self::assertSame('9f1c2ab34de5', LaunchId::current());
    }

    /**
     * An unsupervised run exports nothing. The overlay treats '' as "no information" and
     * falls back to its down-then-up rule, so this must not become a fabricated value.
     */
    public function testAbsentVariableIsEmpty(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV);

        self::assertSame('', LaunchId::current());
    }

    public function testExplicitlyEmptyVariableIsEmpty(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV . '=');

        self::assertSame('', LaunchId::current());
    }

    /**
     * A supervisor that exports a trailing newline means the same launch as one that does
     * not. Without the trim the id would differ from itself between two polls of the same
     * server only if the whitespace changed - but more importantly, a whitespace-only
     * value must read as absent rather than as a real id that never matches.
     */
    public function testWhitespaceIsTrimmedAndAWhitespaceOnlyValueIsEmpty(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV . "=  abc123\n");
        self::assertSame('abc123', LaunchId::current());

        putenv(LaunchId::LAUNCH_ID_ENV . "=   \n");
        self::assertSame('', LaunchId::current());
    }

    /**
     * Stability within a run is the property the comparison depends on: two polls of the
     * same server must never look like a restart.
     */
    public function testIsStableAcrossRepeatedReads(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV . '=stable-value');

        self::assertSame(LaunchId::current(), LaunchId::current());
    }

    public function testOverrideWinsOverTheEnvironmentAndNullRestoresIt(): void
    {
        putenv(LaunchId::LAUNCH_ID_ENV . '=from-env');

        LaunchId::overrideForTests('forced');
        self::assertSame('forced', LaunchId::current());

        LaunchId::overrideForTests(null);
        self::assertSame('from-env', LaunchId::current());
    }
}
