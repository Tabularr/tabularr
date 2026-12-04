<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\InputNulByteRefusals;
use App\Core\Models\LogLevel;
use App\Core\Utils\NulByteSweep;
use PHPUnit\Framework\TestCase;

/**
 * The refusals a request's sweeps leave are held until the kernel takes them, and a process that
 * never takes them holds a bounded list.
 *
 * Mirrors: src/Core/Http/InputNulByteRefusals.php
 */
final class InputNulByteRefusalsTest extends TestCase
{
    protected function setUp(): void
    {
        InputNulByteRefusals::take();
    }

    public function testRefusalsAreHeldUntilTheyAreTakenOnce(): void
    {
        InputNulByteRefusals::hold(NulByteSweep::of(['a' => "x\0", 'b' => 'y'], 'A field'));
        InputNulByteRefusals::hold(NulByteSweep::of(['c' => 'z'], 'A field'));

        $taken = InputNulByteRefusals::take();

        self::assertCount(1, $taken);
        self::assertStringStartsWith('A field at `a`, x\0,', $taken[0]->getMessage());
        self::assertSame([], InputNulByteRefusals::take());
    }

    public function testRefusalsPastTheMostHeldAreCountedInOneMoreLine(): void
    {
        $texts = array_fill(0, InputNulByteRefusals::MOST_HELD + 5, "x\0");
        InputNulByteRefusals::hold(NulByteSweep::of($texts, 'A field'));

        $taken = InputNulByteRefusals::take();

        self::assertCount(InputNulByteRefusals::MOST_HELD + 1, $taken);
        $last = $taken[InputNulByteRefusals::MOST_HELD];
        self::assertSame(LogLevel::Warning, $last->getLogLevel());
        self::assertStringStartsWith('5 more texts with a NUL byte were left out', $last->getMessage());
        self::assertSame([], InputNulByteRefusals::take());
    }
}
