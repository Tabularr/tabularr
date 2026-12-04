<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\InvalidUtf8;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which bytes of a text are part of no valid UTF-8 character, and that each can be held and released. */
final class InvalidUtf8Test extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'plain' => ['Film.mkv', 'Film.mkv'];
        yield 'valid characters of every length' => ['é 日 😀', 'é 日 😀'];
        yield 'Latin-1' => ["Am\xE9lie", 'Am<e9>lie'];
        yield 'a sequence cut short' => ["\xE3\x81.", '<e3><81>.'];
        yield 'a surrogate' => ["\xED\xA0\x80", '<ed><a0><80>'];
        yield 'an overlong form' => ["\xC0\xAF", '<c0><af>'];
        yield 'past the last character' => ["\xF4\x90\x80\x80", '<f4><90><80><80>'];
        yield 'bytes no form starts with' => ["\xFFa\xFE", '<ff>a<fe>'];
        yield 'beside a valid character' => ["é\xE9é", 'é<e9>é'];
        yield 'a held character the text already has, in valid text' => ["\u{10FEE9}", "\u{10FEE9}"];
    }

    #[DataProvider('texts')]
    public function testEachSuchByteIsReplaced(string $text, string $expected): void
    {
        self::assertSame($expected, InvalidUtf8::replace($text, static fn(int $byte): string => sprintf('<%02x>', $byte)));
        self::assertSame($expected !== $text, InvalidUtf8::isIn($text));
    }

    #[DataProvider('texts')]
    public function testTheHeldTextIsValidAndReleasesToTheSameBytes(string $text, string $expected): void
    {
        self::assertNotSame('', $expected);
        $held = InvalidUtf8::hold($text);

        self::assertTrue(mb_check_encoding($held, 'UTF-8'));
        if (InvalidUtf8::isIn($text)) {
            self::assertSame($text, InvalidUtf8::release($held));
        } else {
            self::assertSame($text, $held);
        }
    }

    public function testAHeldByteCountsAsOneCharacter(): void
    {
        self::assertSame(4, mb_strlen(InvalidUtf8::hold("a\xE3\x81b")));
    }
}
