<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\CliViewerTurn;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CliViewerTurnTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testOneReadAtATime(): void
    {
        $path = $this->createTemporaryDirectory('cli-viewer') . '/' . CliViewerTurn::FILE_NAME;
        $first = new CliViewerTurn($path);
        $second = new CliViewerTurn($path);

        self::assertTrue($first->take());
        self::assertFalse($second->take());

        $first->release();
        self::assertTrue($second->take());
        $second->release();
    }

    public function testALockThatCannotBeOpenedLetsTheReadRun(): void
    {
        $turn = new CliViewerTurn($this->createTemporaryDirectory('cli-viewer') . '/missing/' . CliViewerTurn::FILE_NAME);

        self::assertTrue($turn->take());
        $turn->release();
        self::assertTrue($turn->take());
    }
}
