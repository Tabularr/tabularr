<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\FfiSupply;
use PHPUnit\Framework\TestCase;

/**
 * FFI is reported for the server only where the PHP the render runs on has it.
 */
final class FfiSupplyTest extends TestCase
{
    public function testFfiLoadedInTheRenderIsAvailable(): void
    {
        self::assertTrue(FfiSupply::detect(loadedHere: true)->available);
    }

    public function testARuntimeWithoutFfiHasNone(): void
    {
        self::assertFalse(FfiSupply::detect(loadedHere: false)->available);
    }
}
