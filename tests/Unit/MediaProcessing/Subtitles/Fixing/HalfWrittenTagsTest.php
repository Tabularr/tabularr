<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\HalfWrittenTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard every text rule of the fixer passes its change through, so no rule joins a
 * half-written tag into one that hides letters.
 *
 * Mirrors: src/MediaProcessing/Subtitles/Fixing/HalfWrittenTags.php
 */
final class HalfWrittenTagsTest extends TestCase
{
    #[DataProvider('changes')]
    public function testAChangeIsKeptOnlyWhenItLeavesEveryShownLetterOutsideATag(string $before, string $after, bool $kept): void
    {
        self::assertSame($kept, HalfWrittenTags::keeps($before, $after));
        self::assertSame($kept ? $after : $before, HalfWrittenTags::keep($before, $after));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function changes(): iterable
    {
        yield 'an underline tag removed' => ['<u>Hello</u> there', 'Hello there', true];
        yield 'a font tag removed' => ['<font color="red">Hello</font>', 'Hello', true];
        yield 'a closing italic tag written' => ['<i>Hello there', '<i>Hello there</i>', true];
        yield 'an italic tag written in small letters' => ['<I>Hello</I>', '<i>Hello</i>', true];
        yield 'italics written as brackets' => ['<i>door creaks</i>', '[door creaks]', true];
        yield 'a lone sign removed' => ["Hello\n<", 'Hello', true];
        yield 'spaces made single inside a font tag' => ['<font  color="red">Hello', '<font color="red">Hello', true];
        yield 'a half-written tag left as it is' => ['</i <u>Hello</u>', '</i Hello', true];
        yield 'an underline tag removed before the end of a half-written tag' => ['</i <u>> Hello', '</i > Hello', false];
        yield 'a space written before the bracket of a half-written tag' => ['<i[ there > there', '<i [there > there', false];
        yield 'a bold tag removed between a half-written closing tag and its end' => ['</i</b>> go', '</i> go', false];
        yield 'a brace removed inside a half-written tag' => ['كيف<i} >', 'كيف<i >', false];
        yield 'letters moved inside a tag' => ['<font color="red"> Hello', '<font color="red" Hello>', false];
        yield 'an override tag nothing closes closed after its codes' => ['{\\an8 Where are you?', '{\\an8}Where are you?', true];
        yield 'an override block removed' => ['{\\i1}Hello{\\i0}', 'Hello', true];
        yield 'the space after the codes of an override tag nothing closes removed before a number' => ['{\\i1 ...42', '{\\i1...42', false];
        yield 'a number moved inside an override block' => ['{\\an8} 2 apples', '{\\an8 2} apples', false];
    }
}
