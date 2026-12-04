<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Factories;

use App\Config\Cli\RunOptions;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\ValueObjects\LibraryScanOptions;
use PHPUnit\Framework\TestCase;

final class LibraryOptionsFactoryTest extends TestCase
{
    public function testCreateReturnsLibraryScanOptions(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDefines')->willReturn([]);

        $factory = new LibraryOptionsFactory($runOptions);
        $result = $factory->create();

        $this->assertInstanceOf(LibraryScanOptions::class, $result);
    }
}
