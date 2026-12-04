<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Notifications\ChatText;
use PHPUnit\Framework\TestCase;

/** Escaped text is cut whole pieces at a time, so no cut leaves a lone backslash. */
final class ChatTextTest extends TestCase
{
    public function testEachMarkdownCharacterTakesABackslash(): void
    {
        self::assertSame(['\\*', 'a', '\\_'], ChatText::pieces('*a_', ['*', '_']));
    }

    public function testACutKeepsEachEscapeWithItsCharacter(): void
    {
        $pieces = ChatText::pieces('ab*cd', ['*']);

        self::assertSame('ab*cd', implode('', ChatText::pieces('ab*cd', [])));
        self::assertSame('ab\\*cd', ChatText::fit($pieces, 6, strlen(...)));
        self::assertSame('ab…', ChatText::fit($pieces, 4, mb_strlen(...)), 'The escape does not fit beside the ellipsis, so neither half is kept.');
    }

    /**
     * Text over several lines escapes what would start a list, a heading underline or a rule,
     * after any indent, and leaves a number with no space after its period alone.
     */
    public function testTheMarksThatStartALineAreEscapedOnlyThere(): void
    {
        $text = "1. one\n  2) two\n- three\n==\nnot - this\n0.1.0\n10.";

        self::assertSame(
            "1\\. one\n  2\\) two\n\\- three\n\\==\nnot - this\n0.1.0\n10\\.",
            implode('', ChatText::pieces($text, [], ['-', '+', '='])),
        );
        self::assertSame($text, implode('', ChatText::pieces($text, [])), 'Text that starts no line keeps its marks.');
        self::assertSame("1\\. a\n\\- b", implode('', ChatText::pieces("1. a\n- b", ['-'], [])), 'A mark escaped everywhere is not escaped twice.');
    }

    public function testUtf16CountsACharacterPastTheBasicPlaneTwice(): void
    {
        self::assertSame([1, 2], [ChatText::utf16Length('é'), ChatText::utf16Length('😀')]);
    }
}
