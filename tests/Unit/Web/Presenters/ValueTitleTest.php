<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ValueTitle;
use PHPUnit\Framework\TestCase;

/**
 * The one way a view sets a native `title`, for a value a reader sees clipped.
 *
 * NativeTitleGuardTest refuses every other spelling in the views and the presenters, and the
 * view tests' renderer refuses a rendered `title` without the mark, so these cases are what
 * the rest of the suite leans on.
 */
final class ValueTitleTest extends TestCase
{
    public function testTheAttributeCarriesTheEscapedValueAndTheMark(): void
    {
        self::assertSame(
            ' title="Tom &amp; &quot;Jerry&quot; &lt;1&gt;.mkv" data-title-value',
            ValueTitle::attribute('Tom & "Jerry" <1>.mkv'),
        );
    }

    public function testAnEmptyValueWritesNothing(): void
    {
        self::assertSame('', ValueTitle::attribute(''));
        self::assertSame([], ValueTitle::attributes(''));
    }

    public function testTheAttributeArrayCarriesTheValueAndABareMark(): void
    {
        self::assertSame(
            ['title' => '/media/tv/Show/Season 01', ValueTitle::MARK => true],
            ValueTitle::attributes('/media/tv/Show/Season 01'),
        );
    }

    public function testTheMarkIsTheAttributeTheScriptsAndTheChecksRead(): void
    {
        self::assertSame('data-title-value', ValueTitle::MARK);
    }
}
