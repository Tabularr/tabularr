<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\ArrayUtils;
use PHPUnit\Framework\TestCase;

final class ArrayUtilsTest extends TestCase
{
    private ArrayUtils $utils;

    protected function setUp(): void
    {
        $this->utils = new ArrayUtils();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------


    // -------------------------------------------------------------------------
    // markAll*. Sets the flag on every item and returns the count
    // -------------------------------------------------------------------------


    // -------------------------------------------------------------------------
    // isArrayReallyEmpty
    // -------------------------------------------------------------------------

    public function testIsArrayReallyEmptyReturnsTrueForEmptyArray(): void
    {
        $this->assertTrue($this->utils->isArrayReallyEmpty([]));
    }

    public function testIsArrayReallyEmptyReturnsTrueForAllEmptyStrings(): void
    {
        $this->assertTrue($this->utils->isArrayReallyEmpty(['', '   ', "\t"]));
    }

    public function testIsArrayReallyEmptyReturnsFalseForNonEmptyString(): void
    {
        $this->assertFalse($this->utils->isArrayReallyEmpty(['hello']));
    }

    public function testIsArrayReallyEmptyReturnsFalseForMixedContent(): void
    {
        $this->assertFalse($this->utils->isArrayReallyEmpty(['', 'value']));
    }

    public function testIsArrayReallyEmptyReturnsFalseForZeroInt(): void
    {
        // '0' trims to '0' which is non-empty
        $this->assertFalse($this->utils->isArrayReallyEmpty([0]));
    }
}
