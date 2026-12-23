<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Process\InPlaceEdit;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\MatroskaHeaderKeeperFactory;

/** A run that writes into a person's own file where it stands is known to whoever would end it. */
final class InPlaceEditTest extends TestCase
{
    use PinsATemporaryDataRoot;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
    }

    public function testAnEditIsKnownWhileItRunsAndNotAfterIt(): void
    {
        self::assertDirectoryExists($this->runtime());
        self::assertFalse(InPlaceEdit::isUnderWay());

        [$alone, $beside] = InPlaceEdit::during(static fn(): array => [
            InPlaceEdit::isUnderWay(),
            // Another worker edits a file of its own at the same time.
            InPlaceEdit::during(static fn(): bool => InPlaceEdit::isUnderWay()),
        ]);

        self::assertTrue($alone);
        self::assertTrue($beside);
        self::assertFalse(InPlaceEdit::isUnderWay());
    }

    public function testAnEditOfAnMkvIsOne(): void
    {
        $this->runtime();
        $known = false;

        $result = MatroskaHeaderKeeperFactory::create()->edit($this->runtime() . '/none.mkv', static function () use (&$known): Result {
            $known = InPlaceEdit::isUnderWay();

            return Result::success();
        });

        self::assertTrue($result->isSuccess());
        self::assertTrue($known);
    }

    private function runtime(): string
    {
        $runtime = AppDataRoot::runtimeDir();
        if (!is_dir($runtime)) {
            mkdir($runtime, 0777, true);
        }

        return $runtime;
    }
}
