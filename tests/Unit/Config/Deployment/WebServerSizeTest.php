<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\WebServerSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What decides the web workers and the PHP threads. */
final class WebServerSizeTest extends TestCase
{
    /** @return iterable<string, array{int, int, ?string, ?string, int, int, bool, bool, int}> */
    public static function sizes(): iterable
    {
        yield 'the settings' => [2, 4, null, null, 2, 4, false, false, 0];
        yield 'a variable wins over the workers' => [2, 4, '6', null, 6, 4, true, false, 0];
        yield 'a variable wins over the threads' => [2, 12, null, '5', 2, 5, false, true, 0];
        yield 'both variables' => [2, 4, '8', '2', 8, 2, true, true, 0];
        yield 'an empty variable is none' => [3, 4, '', ' ', 3, 4, false, false, 0];
        yield 'spaces around a number' => [2, 4, ' 4 ', null, 4, 4, true, false, 0];
        yield 'a word is ignored' => [3, 4, 'many', null, 3, 4, false, false, 1];
        yield 'too many workers are ignored' => [3, 4, '33', null, 3, 4, false, false, 1];
        yield 'zero workers are ignored' => [3, 4, '0', null, 3, 4, false, false, 1];
        yield 'a signed number is ignored' => [3, 4, '+4', null, 3, 4, false, false, 1];
        yield 'one thread is ignored' => [3, 4, null, '1', 3, 4, false, false, 1];
        yield 'a hand edit past the bounds is held to them' => [99, 1, null, null, 32, 2, false, false, 0];
        yield 'no workers in config.json are one' => [0, 4, null, null, 1, 4, false, false, 0];
    }

    #[DataProvider('sizes')]
    public function testTheVariablesWinOverTheSettings(
        int $workersSetting,
        int $threadsSetting,
        ?string $workersVariable,
        ?string $threadsVariable,
        int $workers,
        int $threads,
        bool $workersFromEnvironment,
        bool $threadsFromEnvironment,
        int $notes,
    ): void {
        $size = WebServerSize::from($workersSetting, $threadsSetting, $workersVariable, $threadsVariable);

        self::assertSame($workers, $size->workers);
        self::assertSame($threads, $size->phpThreads);
        self::assertSame($workersFromEnvironment, $size->workersFromEnvironment);
        self::assertSame($threadsFromEnvironment, $size->threadsFromEnvironment);
        self::assertCount($notes, $size->notes);
    }

    public function testANoteNamesTheVariableAndWhatIsUsed(): void
    {
        self::assertSame(
            ['TABULARR_WEB_WORKERS is "99", which is not a whole number from 1 to 32, so the Web Workers setting is used.'],
            WebServerSize::from(2, 4, '99', null)->notes,
        );
    }
}
