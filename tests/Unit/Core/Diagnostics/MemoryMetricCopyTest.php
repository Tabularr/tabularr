<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MemoryMetric;
use App\Web\Presenters\HelpIcon;
use PHPUnit\Framework\TestCase;

/**
 * The two strings this enum writes for a reader, held to the copy standard.
 *
 * The memory panel shows the caveat as a hover, and the view's copy guard cannot reach it:
 * what the view holds is `$snapshot->metric->caveat()`, which the textual walk reads as a
 * PHP call carrying no words. The cap and the em dash are checked here, where the words are.
 */
final class MemoryMetricCopyTest extends TestCase
{
    public function testEveryCaveatFitsAHover(): void
    {
        foreach (MemoryMetric::cases() as $metric) {
            self::assertLessThanOrEqual(
                HelpIcon::MAX_HOVER_LENGTH,
                mb_strlen($metric->caveat()),
                $metric->value . ' has a caveat too long for the hover it renders in.',
            );
        }
    }

    public function testEveryLabelFitsAHover(): void
    {
        foreach (MemoryMetric::cases() as $metric) {
            self::assertLessThanOrEqual(
                HelpIcon::MAX_HOVER_LENGTH,
                mb_strlen($metric->label()),
                $metric->value . ' has a label too long for the hover it stands in for.',
            );
        }
    }

    /** The same rule the view tree is held to: prose a reader sees carries no em dash. */
    public function testNeitherStringCarriesAnEmDash(): void
    {
        foreach (MemoryMetric::cases() as $metric) {
            self::assertStringNotContainsString('—', $metric->caveat(), $metric->value);
            self::assertStringNotContainsString('—', $metric->label(), $metric->value);
        }
    }
}
