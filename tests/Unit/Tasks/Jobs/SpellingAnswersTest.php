<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Platform\HostPlatform;
use App\Tasks\Jobs\SpellingAnswers;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FakeSameFileOnDisk;

/** Answers are asked for once, before they are held, and a pair that turns up later is missed. */
final class SpellingAnswersTest extends TestCase
{
    public function testAHeldAnswerIsReadAndAMissingOneIsMissed(): void
    {
        $disk = new FakeSameFileOnDisk(HostPlatform::Windows, ['C:/a' => '1:1', 'C:/A' => '1:2', 'C:/b' => '1:3', 'C:/B' => '1:4']);
        $answers = new SpellingAnswers($disk->key(...), $disk->isOne(...));

        self::assertFalse($answers->isOne('C:/a', 'C:/A'));
        $asked = $disk->questions;
        $answers->hold();
        self::assertFalse($answers->isOne('C:/a', 'C:/A'));
        self::assertTrue($answers->isOne('C:/a', 'C:\\a'));
        self::assertFalse($answers->isOne('C:/a', 'C:/b'));
        self::assertFalse($answers->missed());

        self::assertTrue($answers->holds('C:/b', 'C:/B/film.mkv'), 'A pair nobody asked about counts as one file.');
        self::assertTrue($answers->missed());
        self::assertSame($asked, $disk->questions);

        $answers->open();
        self::assertFalse($answers->missed());
        self::assertFalse($answers->holds('C:/b', 'C:/B/film.mkv'));
        self::assertGreaterThan($asked, $disk->questions);
    }
}
