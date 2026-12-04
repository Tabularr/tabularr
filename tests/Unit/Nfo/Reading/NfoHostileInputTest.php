<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bound on one file's time and memory, on the largest files the limits allow, and that no
 * bytes throw or raise a diagnostic.
 */
final class NfoHostileInputTest extends TestCase
{
    /** Processor seconds one file may take. The slowest took 0.16 s on 2026-11-24. */
    private const float SECONDS = 4.0;

    /** Bytes one file may take beside its own. */
    private const int MEMORY = 64 * 1_048_576;

    /** @return iterable<string, array{0: \Closure(): string}> */
    public static function largestFiles(): iterable
    {
        $fill = static fn(string $open, string $part, string $close): \Closure => static fn(): string => $open
            . str_repeat($part, intdiv(NfoLimits::FILE_BYTES - strlen($open) - strlen($close), strlen($part))) . $close;

        yield 'ampersands' => [$fill('<movie><title>', '&', '</title></movie>')];
        yield 'ampersands in an attribute' => [$fill('<movie a="', '&', '"/>')];
        yield 'ampersands that end' => [$fill('<movie><title>', '&;', '</title></movie>')];
        yield 'entities' => [$fill('<movie><title>', '&amp;', '</title></movie>')];
        yield 'references' => [$fill('<movie><plot>', '&#233;', '</plot></movie>')];
        yield 'entities that never end' => [$fill('<movie><title>', '&aaaaaaaaaaaaaaa', '</title></movie>')];
        yield 'opening brackets' => [$fill('<movie>', '<', '</movie>')];
        yield 'opening tags' => [$fill('<movie>', '<a>', '</movie>')];
        yield 'closing tags' => [$fill('<movie>', '</a>', '</movie>')];
        yield 'tags cut off' => [$fill('<movie>', '<a ', '</movie>')];
        yield 'comments' => [$fill('<movie>', '<!---->', '</movie>')];
        yield 'a comment that never ends' => [$fill('<movie><!--', '-', '</movie>')];
        yield 'comments that never end' => [$fill('<movie>', '<!--', '</movie>')];
        yield 'instructions' => [$fill('<movie>', '<??>', '</movie>')];
        yield 'CDATA sections' => [$fill('<movie><plot>', '<![CDATA[]]>', '</plot></movie>')];
        yield 'CDATA that never ends' => [$fill('<movie><plot>', '<![CDATA[', '</plot></movie>')];
        yield 'one attribute' => [$fill('<movie a="', 'x', '"></movie>')];
        yield 'an attribute that never ends' => [$fill('<movie a="', 'x', '></movie>')];
        yield 'attributes' => [$fill('<movie ', 'a="b" ', '></movie>')];
        yield 'white space in a tag' => [$fill('<movie', ' ', '></movie>')];
        yield 'white space in a tag cut off' => [$fill('<movie', ' ', '<')];
        yield 'a name' => [$fill('<movie><', 'a', '/></movie>')];
        yield 'a wrong root' => [$fill('<', 'a', '/>')];
        yield 'white space before the root' => [$fill('', ' ', '<movie/>')];
        yield 'white space before a declaration' => [$fill('', "\n", '<?xml version="1.0" encoding="x"?><movie/>')];
        yield 'white space in the title' => [$fill('<movie><title>a', ' ', 'b</title></movie>')];
        yield 'genres in one tag' => [$fill('<movie><genre>', 'a / ', '</genre></movie>')];
        yield 'genres' => [$fill('<movie>', '<genre>a / b</genre>', '</movie>')];
        yield 'directors in one tag' => [$fill('<movie><director>', 'a / ', '</director></movie>')];
        yield 'directors that differ' => [self::peopleThatDiffer(...)];
        yield 'actors' => [$fill('<movie>', '<actor><name>a</name><role>b</role></actor>', '</movie>')];
        yield 'tags in a kept tag' => [$fill('<movie><ratings>', '<rating name="imdb"><value>1</value></rating>', '</ratings></movie>')];
        yield 'elements at their limit' => [
            static fn(): string => '<movie><ratings>' . str_repeat('<a b="c" d="e" f="g" h="i" j="k"/>', NfoLimits::ELEMENTS - 2) . '</ratings></movie>',
        ];
        yield 'addresses' => [$fill('', "https://www.imdb.com/title/tt0078748\n", '')];
        yield 'addresses after the root' => [$fill('<movie/>', "\nhttps://www.imdb.com/title/tt0078748", '')];
        yield 'one long address' => [$fill('https://www.imdb.com/', 'a/', '')];
        yield 'text after the root' => [$fill('<movie/>', 'a b ', '')];
        yield 'certifications' => [$fill('<movie><mpaa>', 'US:R / ', '</mpaa></movie>')];
        yield 'UTF-16' => [static fn(): string => "\xFF\xFE" . mb_convert_encoding('<movie>' . str_repeat('é', 524_000) . '</movie>', 'UTF-16LE', 'UTF-8')];
        yield 'marks' => [$fill('', "\xEF\xBB\xBF", '<movie/>')];
        yield 'control characters' => [$fill('<movie><title>', "\x01", '</title></movie>')];
        yield 'what is not seen' => [$fill('<movie><plot>', "\u{202E}", '</plot></movie>')];
        yield 'white space of Unicode' => [$fill('<movie><title>a', "\u{3000}", 'b</title></movie>')];
        yield 'slashes in a certification' => [$fill('<movie><mpaa>', ' / ', '</mpaa></movie>')];
        yield 'blocks with every list' => [self::blocksWithEveryList(...)];
        yield 'zeros' => [$fill('', "\0", '')];
    }

    /** @param \Closure(): string $build */
    #[DataProvider('largestFiles')]
    public function testTheLargestFileIsBoundedInTimeAndMemory(\Closure $build): void
    {
        $bytes = $build();
        self::assertLessThanOrEqual(NfoLimits::FILE_BYTES, strlen($bytes));
        self::assertGreaterThan(NfoLimits::FILE_BYTES / 2, strlen($bytes));

        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $started = self::processorSeconds();
        $document = NfoParser::parse($bytes);

        self::assertLessThan(self::SECONDS, self::processorSeconds() - $started);
        self::assertLessThan(self::MEMORY, memory_get_peak_usage() - $memory);
        self::assertLessThanOrEqual(NfoLimits::BLOCKS, count($document->blocks));
    }

    public function testNoDamagedFixtureThrowsOrRaisesADiagnostic(): void
    {
        $paths = glob(__DIR__ . '/../../../Fixtures/Nfo/*.nfo');
        self::assertIsArray($paths);
        self::assertNotEmpty($paths);
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20_261_124));
        $states = [];

        foreach ($paths as $path) {
            $bytes = (string) file_get_contents($path);
            for ($round = 0; $round < 100; $round++) {
                $document = NfoParser::parse(self::damaged($bytes, $random));
                $states[$document->state->value] = true;
                self::assertSame($document->state === NfoState::Unreadable, $document->problem !== null);
            }
        }

        self::assertArrayHasKey(NfoState::Read->value, $states);
        self::assertArrayHasKey(NfoState::Unreadable->value, $states);
        self::assertArrayHasKey(NfoState::WrongRoot->value, $states);
    }

    /** The bytes with one to six of them changed, removed, or repeated. */
    private static function damaged(string $bytes, \Random\Randomizer $random): string
    {
        $alphabet = ['<', '>', '&', '"', "'", '/', '!', '?', '[', ']', '-', ';', '#', "\0", "\xFF", "\xC3", ' ', 'a'];
        for ($change = $random->getInt(1, 6); $change > 0; $change--) {
            // Half of the changes land in the first tags, where a root is told.
            $at = $random->getInt(0, max(0, intdiv(strlen($bytes), $random->getInt(1, 20)) - 1));
            $bytes = match ($random->getInt(0, 3)) {
                0 => substr_replace($bytes, $alphabet[$random->getInt(0, count($alphabet) - 1)], $at, 1),
                1 => substr_replace($bytes, '', $at, $random->getInt(1, 20)),
                2 => substr_replace($bytes, substr($bytes, $at, $random->getInt(1, 60)), $at, 0),
                default => strlen($bytes) > 400 ? substr($bytes, 0, strlen($bytes) - $random->getInt(1, 100)) : $bytes,
            };
        }

        return $bytes;
    }

    /** Every episode of the most a file may hold names as many people as its tags may. */
    private static function peopleThatDiffer(): string
    {
        $text = '';
        $number = 0;
        for ($block = 0; $block < NfoLimits::BLOCKS; $block++) {
            $text .= '<episodedetails>';
            foreach (['director', 'writer'] as $tag) {
                $names = [];
                for ($person = 0; $person < NfoLimits::PEOPLE; $person++) {
                    $names[] = base_convert((string) $number++, 10, 36);
                }
                $text .= '<' . $tag . '>' . implode(' / ', $names) . '</' . $tag . '>';
            }
            $text .= '</episodedetails>';
        }

        return $text;
    }

    /** As many episodes as a file may hold, each with as long a list of everything as fits. */
    private static function blocksWithEveryList(): string
    {
        $text = '';
        $number = 0;
        for ($block = 0; $block < NfoLimits::BLOCKS; $block++) {
            $text .= '<episodedetails>';
            foreach (['genre' => 100, 'studio' => 100, 'country' => 100, 'tag' => 100, 'director' => 300, 'writer' => 300] as $tag => $entries) {
                $names = [];
                for ($entry = 0; $entry < $entries; $entry++) {
                    $names[] = base_convert((string) $number++, 10, 36);
                }
                $text .= '<' . $tag . '>' . implode(' / ', $names) . '</' . $tag . '>';
            }
            $text .= '</episodedetails>';
        }

        return $text;
    }

    /** The processor time of this process, which another process's work does not lengthen. */
    private static function processorSeconds(): float
    {
        $usage = getrusage();
        self::assertIsArray($usage);
        $seconds = 0.0;
        foreach (['ru_utime.tv_sec' => 1, 'ru_stime.tv_sec' => 1, 'ru_utime.tv_usec' => 1_000_000, 'ru_stime.tv_usec' => 1_000_000] as $key => $perSecond) {
            self::assertIsInt($usage[$key]);
            $seconds += $usage[$key] / $perSecond;
        }

        return $seconds;
    }
}
