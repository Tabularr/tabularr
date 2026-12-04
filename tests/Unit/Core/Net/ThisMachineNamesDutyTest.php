<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\ThisMachineNamesDuty;
use App\Core\Net\ThisMachineNamesFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The background runner asks the resolver for this computer's names and keeps the answer for every request. */
final class ThisMachineNamesDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheFirstPassRunsAtOnceAndTheNextAfterFiveMinutes(): void
    {
        $clock = new SettableMonotonicClock();
        $answers = [['host.lab'], ['host.home.lab']];
        $asked = 0;
        $file = $this->file();
        $duty = new ThisMachineNamesDuty($file, $clock, static function () use (&$answers, &$asked): ?array {
            $asked++;

            return array_shift($answers);
        });

        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['host.lab'], $file->names());
        self::assertSame(300, $duty->secondsUntilNextTick());
        $clock->advance(299.0);
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(1, $asked);
        $clock->advance(1.0);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(['host.home.lab'], $file->names());
    }

    /** A pass the resolver did not answer keeps the name found last, so it stays in use while the resolver is away. */
    public function testAPassTheResolverDidNotAnswerKeepsTheNamesFoundLast(): void
    {
        $clock = new SettableMonotonicClock();
        $answers = [['host.lab'], null, []];
        $file = $this->file();
        $duty = new ThisMachineNamesDuty($file, $clock, static function () use (&$answers): ?array {
            return array_shift($answers);
        });

        self::assertTrue($duty->tick()->isSuccess());
        $clock->advance(300.0);
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(['host.lab'], $file->names());
        $clock->advance(300.0);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([], $file->names(), 'A resolver that answers with no full name takes the old one away.');
    }

    public function testAFileTheRunnerHasNotWrittenOrThatIsNoListHoldsNoNames(): void
    {
        $folder = $this->createTemporaryDirectory('machine-names');
        $file = new ThisMachineNamesFile($folder . '/runtime/' . ThisMachineNamesFile::FILE_NAME);
        self::assertSame([], $file->names());
        self::assertTrue($file->write(['host.lab']), 'The runtime folder is made when it is missing.');
        self::assertSame(['host.lab'], $file->names());
        file_put_contents($folder . '/runtime/' . ThisMachineNamesFile::FILE_NAME, '{"not": "a list"');
        self::assertSame([], $file->names());
    }

    private function file(): ThisMachineNamesFile
    {
        return new ThisMachineNamesFile($this->createTemporaryDirectory('machine-names') . '/' . ThisMachineNamesFile::FILE_NAME);
    }
}
