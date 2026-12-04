<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ToolPathSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolPathSettingsTest extends TestCase
{
    #[DataProvider('values')]
    public function testNormalizationRemovesOnlyOneMatchingQuotePair(string $value, string $expected): void
    {
        self::assertSame($expected, ToolPathSettings::normalize($value));
    }

    /** @return iterable<string, array{string, string}> */
    public static function values(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'whitespace' => [" \t\n ", ''];
        yield 'one double quote' => ['"', '"'];
        yield 'one single quote' => ["'", "'"];
        yield 'double quote pair' => ['""', ''];
        yield 'single quote pair' => ["''", ''];
        yield 'ordinary two characters' => ['ab', 'ab'];
        yield 'padded path' => [" \t/tools/ffmpeg\n", '/tools/ffmpeg'];
        yield 'double quotes' => ['" /tools/ffmpeg "', '/tools/ffmpeg'];
        yield 'single quotes' => ["' /tools/ffmpeg '", '/tools/ffmpeg'];
        yield 'unmatched double quote' => ['"/tools/ffmpeg', '"/tools/ffmpeg'];
        yield 'unmatched single quote' => ["'/tools/ffmpeg", "'/tools/ffmpeg"];
        yield 'mismatched quotes' => ["\"/tools/ffmpeg'", "\"/tools/ffmpeg'"];
        yield 'trailing quote' => ['/tools/ffmpeg"', '/tools/ffmpeg"'];
        yield 'nested quotes' => ["\"'/tools/ffmpeg'\"", "'/tools/ffmpeg'"];
    }
}
