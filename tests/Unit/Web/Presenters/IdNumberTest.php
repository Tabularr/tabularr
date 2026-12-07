<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\IdNumber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Presenters/IdNumber.php
 */
#[CoversClass(IdNumber::class)]
final class IdNumberTest extends TestCase
{
    /** An ID of up to 10 characters shows whole, with no tooltip. */
    public function testAnIdOfTenCharactersShowsWhole(): void
    {
        self::assertSame('<span class="media-detail__id-number">tt12345678</span>', IdNumber::html('tt12345678'));
        self::assertSame('<span class="media-detail__id-number">5888</span>', IdNumber::html('5888'));
    }

    /** A longer ID shows its first 10 characters and an ellipsis, and its tooltip holds it whole. */
    public function testALongerIdShowsTenCharactersAndAnEllipsis(): void
    {
        self::assertSame(
            '<span class="media-detail__id-number media-detail__id-number--cut" data-tooltip="tt123456789">tt12345678…</span>',
            IdNumber::html('tt123456789'),
        );
    }

    /** The ID is escaped and cut by characters, not bytes. */
    public function testTheIdIsEscapedAndCutByCharacters(): void
    {
        self::assertSame(
            '<span class="media-detail__id-number media-detail__id-number--cut" data-tooltip="&lt;é&gt;0123456789">&lt;é&gt;0123456…</span>',
            IdNumber::html('<é>0123456789'),
        );
    }
}
