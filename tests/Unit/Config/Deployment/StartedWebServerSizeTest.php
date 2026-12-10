<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\StartedWebServerSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StartedWebServerSizeTest extends TestCase
{
    public function testASizeThatARestartChangesIsSaidInAWholeSentence(): void
    {
        $started = StartedWebServerSize::fromServer([
            StartedWebServerSize::WORKERS_VARIABLE => '2',
            StartedWebServerSize::THREADS_VARIABLE => '4',
        ]);

        self::assertSame('Tabularr is running 2 web workers now, and runs 16 after it restarts.', $started->workersSentence(16));
        self::assertSame('Tabularr is running 4 PHP threads now, and runs 8 after it restarts.', $started->threadsSentence(8));
    }

    public function testOneWorkerIsNamedInTheSingular(): void
    {
        $started = StartedWebServerSize::fromServer([StartedWebServerSize::WORKERS_VARIABLE => '1']);

        self::assertSame('Tabularr is running 1 web worker now, and runs 4 after it restarts.', $started->workersSentence(4));
    }

    public function testASizeTheRestartKeepsSaysNothing(): void
    {
        $started = StartedWebServerSize::fromServer([
            StartedWebServerSize::WORKERS_VARIABLE => '16',
            StartedWebServerSize::THREADS_VARIABLE => '4',
        ]);

        self::assertNull($started->workersSentence(16));
        self::assertNull($started->threadsSentence(4));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function serversThatNameNoSize(): iterable
    {
        yield 'a server the Caddyfile did not start, such as php -S' => [[]];
        yield 'an empty value' => [[StartedWebServerSize::WORKERS_VARIABLE => '', StartedWebServerSize::THREADS_VARIABLE => '']];
        yield 'a value that is no number' => [[StartedWebServerSize::WORKERS_VARIABLE => 'two', StartedWebServerSize::THREADS_VARIABLE => '4x']];
        yield 'zero' => [[StartedWebServerSize::WORKERS_VARIABLE => '0', StartedWebServerSize::THREADS_VARIABLE => '0']];
    }

    /**
     * A server whose own numbers are not known says nothing, rather than guess them from the settings.
     *
     * @param array<string, mixed> $server
     */
    #[DataProvider('serversThatNameNoSize')]
    public function testAServerThatNamesNoSizeSaysNothing(array $server): void
    {
        $started = StartedWebServerSize::fromServer($server);

        self::assertNull($started->workers);
        self::assertNull($started->phpThreads);
        self::assertNull($started->workersSentence(16));
        self::assertNull($started->threadsSentence(8));
    }
}
