<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Platform\HostPlatform;
use App\Web\Presenters\RestartEffect;
use PHPUnit\Framework\TestCase;

final class RestartEffectTest extends TestCase
{
    /** Windows ends the task workers on a restart, and every other platform keeps them. */
    public function testWhatARestartDoesToRunningTasks(): void
    {
        self::assertSame('Running tasks are interrupted.', RestartEffect::onTasks(HostPlatform::Windows));
        self::assertSame('Running tasks keep going.', RestartEffect::onTasks(HostPlatform::Linux));
        self::assertSame('Running tasks keep going.', RestartEffect::onTasks(HostPlatform::MacOs));
    }

    /**
     * A page that offers its own Restart button says which restart keeps the tasks, because a
     * systemctl restart, a package upgrade, or an applied update ends every running task.
     */
    public function testARestartButtonSaysThatOnlyItsOwnRestartKeepsTheTasks(): void
    {
        self::assertSame(
            'Restarting with the Restart button on the right keeps running tasks going.',
            RestartEffect::onTasksFromButton(HostPlatform::Linux, 'the Restart button on the right'),
        );
        self::assertSame(
            'Restarting with the Restart button on the right keeps running tasks going.',
            RestartEffect::onTasksFromButton(HostPlatform::MacOs, 'the Restart button on the right'),
        );
        self::assertSame(
            'Restarting with the Restart button on the right interrupts running tasks, as every restart does.',
            RestartEffect::onTasksFromButton(HostPlatform::Windows, 'the Restart button on the right'),
        );
    }
}
