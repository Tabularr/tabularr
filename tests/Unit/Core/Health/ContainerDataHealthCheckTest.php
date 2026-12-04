<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Core\Health\ContainerDataHealthCheck;
use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Lifecycle\StartedContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A container whose data goes with it has one error row, and every other install has none. */
final class ContainerDataHealthCheckTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ContainerData::ENV);
        putenv(ContainerRuntime::ENV);
        putenv(StartedContainer::ID_ENV);
    }

    /** @return iterable<string, array{string}> */
    public static function quietValues(): iterable
    {
        yield 'no container' => [''];
        yield 'a mount' => ['=kept'];
        yield 'a table it could not read' => ['=unknown'];
    }

    #[DataProvider('quietValues')]
    public function testItSaysNothing(string $value): void
    {
        putenv(ContainerData::ENV . $value);

        self::assertSame([], (new ContainerDataHealthCheck())->issues());
    }

    public function testDataThatGoesWithTheContainerIsAStickyError(): void
    {
        putenv(ContainerData::ENV . '=anonymous');

        $issues = (new ContainerDataHealthCheck())->issues();

        self::assertCount(1, $issues);
        self::assertSame(ContainerDataHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
        self::assertSame('Data folder on a volume without a name', $issues[0]->title);
        self::assertFalse($issues[0]->dismissable);
        self::assertStringContainsString('Copy the data out before you change anything else', $issues[0]->message);
        self::assertContains('docker compose stop', $issues[0]->commands);
    }

    public function testTheContainersOwnLayerIsNotMounted(): void
    {
        putenv(ContainerData::ENV . '=unmounted');

        $issues = (new ContainerDataHealthCheck())->issues();

        self::assertCount(1, $issues);
        self::assertSame('Data folder not mounted', $issues[0]->title);
    }

    /** Memory is copied out while Tabularr runs, and nothing asks to download a backup, which Tabularr cannot do. */
    public function testMemoryHasItsOwnTitleAndCopiesWhileItRuns(): void
    {
        putenv(ContainerData::ENV . '=memory');

        $issues = (new ContainerDataHealthCheck())->issues();

        self::assertCount(1, $issues);
        self::assertSame('Data folder kept in memory', $issues[0]->title);
        self::assertStringStartsWith('docker exec tabularr cp -a ', $issues[0]->commands[0]);
        self::assertStringNotContainsString('download', $issues[0]->message);
    }

    /** A container from Docker Desktop's Run button is given the steps that name it, on Settings → Status too. */
    public function testARunButtonContainerIsGivenItsOwnSteps(): void
    {
        putenv(ContainerData::ENV . '=anonymous');
        putenv(ContainerRuntime::ENV . '=docker-desktop');
        putenv(StartedContainer::ID_ENV . '=6349f15d0ae8');

        $issues = (new ContainerDataHealthCheck())->issues();

        self::assertCount(1, $issues);
        self::assertSame('docker stop 6349f15d0ae8', $issues[0]->commands[0]);
        self::assertStringContainsString("Docker Desktop's Run button", $issues[0]->message);
        self::assertNotContains('docker compose stop', $issues[0]->commands);
    }
}
