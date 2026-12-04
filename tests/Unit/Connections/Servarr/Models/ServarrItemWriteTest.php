<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrItemWrite;
use App\Connections\Servarr\Models\ServarrValidationError;
use PHPUnit\Framework\TestCase;

final class ServarrItemWriteTest extends TestCase
{
    public function testAnAcceptedWriteCarriesTheAnsweredRecord(): void
    {
        $write = ServarrItemWrite::accepted(['id' => 5, 'monitored' => false]);

        self::assertTrue($write->isAccepted());
        self::assertSame(['id' => 5, 'monitored' => false], $write->record);
        self::assertSame([], $write->errors);
    }

    public function testARejectedWriteCarriesTheRefusalAndNoRecord(): void
    {
        $error = new ServarrValidationError('seriesType', ServarrValidationError::UNCONVERTIBLE_MESSAGE);
        $write = ServarrItemWrite::rejected([$error], 'One or more validation errors occurred.');

        self::assertFalse($write->isAccepted());
        self::assertSame([], $write->record);
        self::assertSame([$error], $write->errors);
        self::assertSame('One or more validation errors occurred.', $write->refusal);
    }
}
