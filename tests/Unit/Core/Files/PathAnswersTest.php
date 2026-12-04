<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\PathAnswers;
use PHPUnit\Framework\TestCase;

/** A probe's three outcomes stay apart, so a caller never reads a slow start as an answer. */
final class PathAnswersTest extends TestCase
{
    public function testEveryPathAnsweredLeavesNothingUnansweredOrUnchecked(): void
    {
        $answers = PathAnswers::answered();

        self::assertSame([[], [], true], [$answers->unanswered, $answers->unchecked, $answers->allAnswered()]);
    }

    public function testASilentPathIsUnansweredAndNotUnchecked(): void
    {
        $answers = PathAnswers::silent(['/srv/held', '/srv/after']);

        self::assertSame([['/srv/held', '/srv/after'], [], false], [$answers->unanswered, $answers->unchecked, $answers->allAnswered()]);
    }

    public function testAChildThatDidNotStartLeavesEveryPathUncheckedAndNoneUnanswered(): void
    {
        $answers = PathAnswers::notStarted(['/srv/a', '/srv/b']);

        self::assertSame([[], ['/srv/a', '/srv/b'], false], [$answers->unanswered, $answers->unchecked, $answers->allAnswered()]);
    }
}
