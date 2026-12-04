<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\LifecycleSupervision;
use PHPUnit\Framework\TestCase;

/**
 * The gate that decides whether the power items are offered at all.
 *
 * Its failure direction matters more than its happy path: reading "supervised" when
 * nothing is watching means the UI promises a restart that will never happen, so
 * absence. And an empty value, which is how a launcher that sets the variable to
 * nothing presents itself. Must both read as "no".
 */
final class LifecycleSupervisionTest extends TestCase
{
    private string|false $originalValue = false;

    protected function setUp(): void
    {
        $this->originalValue = getenv(LifecycleSupervision::SUPERVISED_ENV);
        LifecycleSupervision::overrideForTests(null);
    }

    protected function tearDown(): void
    {
        LifecycleSupervision::overrideForTests(null);
        if ($this->originalValue === false) {
            putenv(LifecycleSupervision::SUPERVISED_ENV);
        } else {
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=' . $this->originalValue);
        }
    }

    public function testAnUnsetVariableMeansUnsupervised(): void
    {
        putenv(LifecycleSupervision::SUPERVISED_ENV);

        self::assertFalse(LifecycleSupervision::isSupervised());
    }

    public function testAnEmptyValueMeansUnsupervised(): void
    {
        putenv(LifecycleSupervision::SUPERVISED_ENV . '=');

        self::assertFalse(LifecycleSupervision::isSupervised());
    }

    public function testWhitespaceOnlyMeansUnsupervised(): void
    {
        putenv(LifecycleSupervision::SUPERVISED_ENV . '=   ');

        self::assertFalse(LifecycleSupervision::isSupervised());
    }

    /**
     * Presence is the signal, not a particular value: the POSIX and Windows wrappers
     * both set "1" today, but a future launcher spelling it "true" means the same thing
     * and must not silently disable the feature.
     */
    public function testAnyNonEmptyValueMeansSupervised(): void
    {
        foreach (['1', 'true', 'yes', 'docker-entrypoint'] as $value) {
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=' . $value);

            self::assertTrue(
                LifecycleSupervision::isSupervised(),
                sprintf('Value "%s" should read as supervised.', $value),
            );
        }
    }

    public function testTheTestOverrideWinsOverTheEnvironment(): void
    {
        putenv(LifecycleSupervision::SUPERVISED_ENV);
        LifecycleSupervision::overrideForTests(true);
        self::assertTrue(LifecycleSupervision::isSupervised());

        putenv(LifecycleSupervision::SUPERVISED_ENV . '=1');
        LifecycleSupervision::overrideForTests(false);
        self::assertFalse(LifecycleSupervision::isSupervised());
    }
}
