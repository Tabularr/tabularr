<?php

declare(strict_types=1);

namespace Tests\Unit\Library;

use App\Library\ValueObjects\LibraryScanOptions;
use PHPUnit\Framework\TestCase;

final class LibraryScanOptionsTest extends TestCase
{
    public function testCustomEpisodeRangePattern(): void
    {
        $pattern = '/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i';
        $opts = new LibraryScanOptions($pattern);
        $this->assertSame($pattern, $opts->getEpisodeRangePattern());
    }
}
