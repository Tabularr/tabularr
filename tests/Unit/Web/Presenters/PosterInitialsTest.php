<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PosterInitials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The initials and the hue of the tile a title with no poster shows.
 */
final class PosterInitialsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'two words' => ['Breaking Bad', 'BB'];
        yield 'a leading article is skipped' => ['The Walking Dead', 'WD'];
        yield 'a lone article stays' => ['The', 'T'];
        yield 'one word' => ['Severance', 'S'];
        yield 'only the first two words count' => ['Star Trek Strange New Worlds', 'ST'];
        yield 'punctuation and year are separators' => ['Spider-Man: Across (2023)', 'SM'];
        yield 'digits count as initials' => ['9-1-1 Lone Star', '91'];
        yield 'letters beyond ASCII' => ['élite', 'É'];
        yield 'a name that is not UTF-8' => ["Caf\xE9 Noir", 'CN'];
        yield 'no letters at all' => ['!!!', ''];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('names')]
    public function testInitials(string $name, string $expected): void
    {
        self::assertSame($expected, PosterInitials::initials($name));
    }

    public function testTheHueIsStableAndInRange(): void
    {
        $hue = PosterInitials::hue('Breaking Bad');

        self::assertSame($hue, PosterInitials::hue('  breaking bad '));
        self::assertGreaterThanOrEqual(0, $hue);
        self::assertLessThan(360, $hue);
        self::assertNotSame($hue, PosterInitials::hue('Better Call Saul'));
    }
}
