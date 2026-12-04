<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\Tasks\Batch\Models\BatchMode;
use PHPUnit\Framework\TestCase;

final class BatchModeTest extends TestCase
{
    public function testConstantsHaveCorrectValues(): void
    {
        // Pins the literal wire values. Mode strings are persisted in job rows and
        // matched by BatchProcessor, so a renamed constant is a silent data break.
        $this->assertSame('single', BatchMode::SINGLE);
        $this->assertSame('season', BatchMode::SEASON);
        $this->assertSame('title', BatchMode::TITLE);
        $this->assertSame('directory', BatchMode::DIRECTORY);
        $this->assertSame('all', BatchMode::ALL);
    }

    public function testValuesReturnsAllValidModes(): void
    {
        $values = BatchMode::values();

        $this->assertContains(BatchMode::SINGLE, $values);
        $this->assertContains(BatchMode::SEASON, $values);
        $this->assertContains(BatchMode::TITLE, $values);
        $this->assertContains(BatchMode::DIRECTORY, $values);
        $this->assertContains(BatchMode::ALL, $values);
        $this->assertCount(5, $values);
    }

    public function testNormalizeReturnsNullForNullInput(): void
    {
        $this->assertNull(BatchMode::normalize(null));
    }

    public function testNormalizeReturnsNullForEmptyString(): void
    {
        $this->assertNull(BatchMode::normalize(''));
    }

    public function testNormalizeReturnsLowercasedForValidModes(): void
    {
        $this->assertSame('single', BatchMode::normalize('SINGLE'));
        $this->assertSame('single', BatchMode::normalize(' single '));
        $this->assertSame('season', BatchMode::normalize('Season'));
        $this->assertSame('title', BatchMode::normalize('TITLE'));
        $this->assertSame('directory', BatchMode::normalize('Directory'));
        $this->assertSame('all', BatchMode::normalize('ALL'));
    }

    public function testNormalizeReturnsNullForInvalidModes(): void
    {
        $this->assertNull(BatchMode::normalize('invalid'));
        $this->assertNull(BatchMode::normalize('unknown'));
        $this->assertNull(BatchMode::normalize('1'));
    }
}
