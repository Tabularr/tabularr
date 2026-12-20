<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RenameTurns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RenameTurnsTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, list<string>, list<list<string>>}> */
    public static function runs(): iterable
    {
        yield 'files that follow each other go from the last one back' => [
            ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E03.mkv', '/s/E03.mkv' => '/s/E04.mkv'],
            ['/s/E03.mkv', '/s/E02.mkv', '/s/E01.mkv'],
            [],
        ];
        yield 'two files that trade names are a ring' => [
            ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E01.mkv'],
            ['/s/E02.mkv', '/s/E01.mkv'],
            [['/s/E01.mkv', '/s/E02.mkv']],
        ];
        yield 'three files in a ring each take the name of the next' => [
            ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E03.mkv', '/s/E03.mkv' => '/s/E01.mkv'],
            ['/s/E03.mkv', '/s/E02.mkv', '/s/E01.mkv'],
            [['/s/E01.mkv', '/s/E02.mkv', '/s/E03.mkv']],
        ];
        yield 'a file that wants a name of a ring comes after the ring' => [
            ['/s/E05.mkv' => '/s/E01.mkv', '/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E01.mkv'],
            ['/s/E02.mkv', '/s/E01.mkv', '/s/E05.mkv'],
            [['/s/E01.mkv', '/s/E02.mkv']],
        ];
        yield 'two files of other extensions trade the names their subtitles go by' => [
            ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mp4' => '/s/E01.mp4'],
            ['/s/E02.mp4', '/s/E01.mkv'],
            [['/s/E01.mkv', '/s/E02.mp4']],
        ];
        yield 'a change of letter case waits for nothing' => [
            ['/s/e01.mkv' => '/s/E01.mkv'],
            ['/s/e01.mkv'],
            [],
        ];
        yield 'the same name in another folder is another name' => [
            ['/s/1/E01.mkv' => '/s/2/E01.mkv', '/s/2/E01.mkv' => '/s/1/E02.mkv'],
            ['/s/2/E01.mkv', '/s/1/E01.mkv'],
            [],
        ];
    }

    /**
     * @param array<string, string> $moves
     * @param list<string> $order
     * @param list<list<string>> $rings
     */
    #[DataProvider('runs')]
    public function testEachNameIsFreeWhenItsTurnComes(array $moves, array $order, array $rings): void
    {
        $turns = RenameTurns::of($moves);

        self::assertSame($order, $turns->order);
        self::assertSame($rings, $turns->rings);
    }
}
