<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\ContainerRuntime;
use PHPUnit\Framework\TestCase;

/** Pins the value `deploy/docker/entrypoint.sh` exports and how an unknown one reads. */
final class ContainerRuntimeTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ContainerRuntime::ENV);
    }

    public function testNothingExportedIsNoRuntime(): void
    {
        putenv(ContainerRuntime::ENV);

        self::assertNull(ContainerRuntime::current());
    }

    public function testTheEntrypointsValueNamesDockerDesktop(): void
    {
        $entrypoint = file_get_contents(dirname(__DIR__, 4) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($entrypoint);
        self::assertStringContainsString(
            ContainerRuntime::ENV . '=' . ContainerRuntime::DockerDesktop->value . "\n",
            $entrypoint,
        );

        putenv(ContainerRuntime::ENV . '=docker-desktop');

        self::assertSame(ContainerRuntime::DockerDesktop, ContainerRuntime::current());
    }

    public function testTheEntrypointsValuesNamePodman(): void
    {
        $entrypoint = file_get_contents(dirname(__DIR__, 4) . '/deploy/docker/entrypoint.sh');
        self::assertIsString($entrypoint);
        foreach ([ContainerRuntime::Podman, ContainerRuntime::PodmanSlirp4netns] as $runtime) {
            self::assertStringContainsString(ContainerRuntime::ENV . '=' . $runtime->value . "\n", $entrypoint);

            putenv(ContainerRuntime::ENV . '=' . $runtime->value);
            self::assertSame($runtime, ContainerRuntime::current());
        }
    }

    public function testAnUnknownValueIsNoRuntime(): void
    {
        putenv(ContainerRuntime::ENV . '=something-else');

        self::assertNull(ContainerRuntime::current());
    }
}
