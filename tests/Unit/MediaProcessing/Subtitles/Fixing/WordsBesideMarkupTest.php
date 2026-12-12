<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\WordsBesideMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard every text rule of the fixer passes its change through, so no rule joins two words
 * that only an override block or a tag and a space stood between.
 *
 * Mirrors: src/MediaProcessing/Subtitles/Fixing/WordsBesideMarkup.php
 */
final class WordsBesideMarkupTest extends TestCase
{
    #[DataProvider('changes')]
    public function testAChangeIsKeptOnlyWhenItJoinsNoWordsAcrossMarkup(string $before, string $after, bool $kept): void
    {
        self::assertSame($kept ? $after : $before, WordsBesideMarkup::keep($before, $after));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function changes(): iterable
    {
        yield 'the space after an italic tag at the start of a row removed' => ['<i> Hello there</i>', '<i>Hello there</i>', true];
        yield 'the space after an italic tag after a space removed' => ['Hello <i> there</i>', 'Hello <i>there</i>', true];
        yield 'the space before a bracket after a block at the start removed' => ['{\\an8} [laughs] Hello', '{\\an8}[laughs] Hello', true];
        yield 'the space before a closing italic tag removed after a space was written after it' => ['<i>Hello </i> there', '<i>Hello</i> there', true];
        yield 'the space before a closing italic tag removed' => ['<i>Hello </i>there', '<i>Hello</i>there', false];
        yield 'a space written between a word and a tag' => ['Hello<i>there</i>', 'Hello <i>there</i>', true];
        yield 'an opening quotation mark written after a block' => ['{\\an8}<i>Hi"</i>', '{\\an8}"<i>Hi"</i>', true];
        yield 'the space before a period after a block removed' => ['Hello{\\i1} .', 'Hello{\\i1}.', true];
        yield 'a font tag removed between joined words' => ['Hello<font color="red">there</font>', 'Hellothere', true];
        yield 'the space after an italic tag after a block removed' => ['007{\\4a&H00&}<i> 007', '007{\\4a&H00&}<i>007', false];
        yield 'the space before a bracket after a block removed' => ['Hello{\\an8} [laughs]', 'Hello{\\an8}[laughs]', false];
        yield 'the space between two blocks removed' => ['Speed{\\clip(0,0,320,240) {\\t(\\fs40)}go', 'Speed{\\clip(0,0,320,240){\\t(\\fs40)}go', false];
        yield 'the space after a period before a block removed' => ['Hello. {\\i1}World', 'Hello.{\\i1}World', false];
        yield 'a row break code beside a block' => ['Hello{\\i1}\\NWorld', 'Hello{\\i1}\\NWorld', true];
        yield 'a hard space before a block, the space after removed' => ['Hello\\h{\\i1} world', 'Hello\\h{\\i1}world', true];
        yield 'the space before a number with a leading dot after a tag removed' => ['42{\\an8}<i> .5', '42{\\an8}<i>.5', false];
        yield 'the space before a number after an ellipsis after a tag removed' => ['42<i> ...3:30', '42<i>...3:30', false];
        yield 'the space before a period after a tag removed' => ['Hello<i> .', 'Hello<i>.', true];
    }
}
