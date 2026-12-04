<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\EntryNumbers;
use PHPUnit\Framework\TestCase;

final class EntryNumbersTest extends TestCase
{
    public function testItCarriesTheVolumeTheEntriesAndTheirAbsoluteNumbers(): void
    {
        $numbers = new EntryNumbers(2, [5, 6], [30, 31]);

        self::assertSame([2, [5, 6], [30, 31]], [$numbers->volumeNumber, $numbers->entryNumbers, $numbers->absoluteNumbers]);
    }

    public function testTheAbsoluteNumbersDefaultToNone(): void
    {
        self::assertSame([], (new EntryNumbers(1, [1]))->absoluteNumbers);
    }

    public function testNoneCarriesNoVolumeAndNoEntry(): void
    {
        $none = EntryNumbers::none();

        self::assertSame([null, [], []], [$none->volumeNumber, $none->entryNumbers, $none->absoluteNumbers]);
    }
}
