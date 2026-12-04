<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\RequestBodyMemory;
use App\Web\Http\RequestBody;
use App\Web\Http\RequestBodyRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The figure a body is judged by is never below what decoding it takes. */
final class RequestBodyMemoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** What PHP takes from the system at once, which is the least a process without free pages takes. */
    private const int CHUNK_BYTES = 2_097_152;

    /**
     * A class that compiles inside the measurement is no part of decoding. `SettingsRegistry` alone
     * keeps 4 MB when it is new to OPcache's file cache, which a landing's processes share.
     */
    protected function setUp(): void
    {
        self::assertSame(['a' => 1], self::accepted('{"a":1}')->fields());
        self::assertSame(['a' => '1'], self::accepted('a=1')->fields());
    }

    private static function accepted(string $raw): RequestBody
    {
        $body = RequestBody::undecoded($raw, '');
        $body->accept();

        return $body;
    }

    /** The estimate is an upper bound for a body of each shape, so one that passes decodes. */
    #[DataProvider('bodies')]
    public function testTheEstimateCoversWhatDecodingTakes(string $raw, bool $json): void
    {
        $body = self::accepted($raw);
        $estimate = $json ? RequestBodyMemory::forJson($raw) : RequestBodyMemory::forForm($raw);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $fields = $body->fields();
        $took = memory_get_peak_usage() - $before;

        self::assertNotSame([], $fields);
        self::assertGreaterThanOrEqual($took, $estimate);
    }

    /**
     * The bound holds for what PHP takes from the system, which the limit counts. That is more than
     * what it hands out: blocks are rounded up to pages and chunks, and a block that grows is there
     * twice until its copy is done, which `memory_get_peak_usage()` leaves out of the plain figure.
     */
    #[DataProvider('bodies')]
    public function testTheEstimateCoversWhatPhpTakesFromTheSystemWithNoPageFree(string $raw, bool $json): void
    {
        $body = self::accepted($raw);
        $estimate = $json ? RequestBodyMemory::forJson($raw) : RequestBodyMemory::forForm($raw);

        $holes = self::takeTheAddressesBesideEachHole();
        $pages = self::takeEveryFreePage();
        memory_reset_peak_usage();
        $before = memory_get_usage(true);
        $fields = $body->fields();
        $took = memory_get_peak_usage(true) - $before;
        unset($holes, $pages);
        gc_mem_caches();

        self::assertNotSame([], $fields);
        self::assertGreaterThanOrEqual($took, max(self::CHUNK_BYTES, $estimate));
    }

    /**
     * Blocks with a hole of each length between two, so a block put in a hole cannot grow where it is.
     *
     * @return list<string>
     */
    private static function takeTheAddressesBesideEachHole(): array
    {
        gc_mem_caches();
        $blocks = [];
        foreach ([1, 2, 3, 4, 6] as $chunks) {
            for ($i = 0; $i < 6; $i++) {
                $blocks[] = str_repeat('x', $chunks * self::CHUNK_BYTES - 8_192);
            }
        }
        $kept = array_values(array_filter($blocks, static fn(int $i): bool => $i % 2 === 0, ARRAY_FILTER_USE_KEY));
        unset($blocks);
        gc_mem_caches();

        return $kept;
    }

    /**
     * Strings in every run of free pages of the chunks the process has.
     *
     * @return list<string>
     */
    private static function takeEveryFreePage(): array
    {
        $taken = [];
        for ($length = 1_000_000; $length >= 4_000; $length = intdiv($length, 2)) {
            $held = memory_get_usage(true);
            do {
                $taken[] = str_repeat('x', $length);
            } while (memory_get_usage(true) === $held);
            array_pop($taken);
            gc_mem_caches();
        }

        return $taken;
    }

    /**
     * The smallest limit that lets a body through is enough to decode it. The process is its own,
     * because one with too little ends, and no page of it is free at first.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('judgedBodies')]
    public function testTheSmallestLimitThatLetsABodyThroughIsEnough(string $raw): void
    {
        ini_set('memory_limit', '-1');
        $holes = self::takeTheAddressesBesideEachHole();
        $pages = self::takeEveryFreePage();
        $fields = [];
        // A process without a chunk left ends at whatever it does next, this loop included.
        // A body that is refused for another reason has no such limit, so the search ends at 1 GB.
        for ($room = self::CHUNK_BYTES; $fields === [] && $room < 1_073_741_824; $room += 131_072) {
            ini_set('memory_limit', (string) (memory_get_usage(true) + $room));
            $fields = self::accepted($raw)->fields();
        }

        ini_set('memory_limit', '-1');
        self::assertNotSame([], $fields);
        unset($holes, $pages);
    }

    /**
     * The state that made a list of file ids take 10,486,336 bytes where 7,603,228 were estimated:
     * the first body of a process also pays for the classes it loads, which compile inside the
     * measurement. They are loaded before a body is judged, so the memory left already counts them.
     */
    public function testTheFirstBodyOfAProcessAlsoPaysForTheClassesItLoads(): void
    {
        $script = $this->createTemporaryDirectory('request-body') . '/first.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];
            $raw = '{"files":[' . implode(',', array_fill(0, 131_073, '1234567')) . '],"folders":[]}';
            $took = [];
            foreach ([1, 2, 3] as $_) {
                $body = App\Web\Http\RequestBody::undecoded($raw, '');
                $body->accept();
                memory_reset_peak_usage();
                $before = memory_get_usage();
                $body->fields();
                $took[] = memory_get_peak_usage() - $before;
            }
            echo json_encode([...$took, App\Core\Http\RequestBodyMemory::forJson($raw)]);
            PHP);
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=256M', $script, dirname(__DIR__, 4) . '/vendor/autoload.php']);
        $process->mustRun();
        $figures = json_decode($process->getOutput(), true);

        self::assertIsArray($figures);
        self::assertContainsOnlyInt($figures);
        self::assertCount(4, $figures, $process->getOutput());
        [$first, $second, $third, $estimate] = array_values($figures);
        self::assertGreaterThan($second + 100_000, $first, 'the first body compiles what it loads');
        self::assertSame($second, $third);
        self::assertGreaterThanOrEqual($second, $estimate);
    }

    /** @return iterable<string, array{string}> */
    public static function judgedBodies(): iterable
    {
        $names = [
            'file ids', 'lists of 129', 'lists of 65,537', 'a list of 262,145', 'objects of the most members', 'one object of many members',
            'strings past a page', 'strings past a chunk', 'a string of escaped quotation marks', 'form values past a chunk', 'a form of one field',
        ];
        foreach (self::bodies() as $name => [$raw]) {
            if (in_array($name, $names, true)) {
                yield $name => [$raw];
            }
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function bodies(): iterable
    {
        // One past a power of two is where a list has just doubled.
        $many = 131_073;
        // The most members one object, and the most fields one form, may have and still be decoded.
        $most = SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS;
        $list = static fn(string $unit, int $count): string => '[' . implode(',', array_fill(0, $count, $unit)) . ']';

        yield 'file ids' => ['{"files":' . $list('1234567', $many) . ',"folders":[]}', true];
        yield 'lists of one' => [$list('[1]', $many), true];
        yield 'empty lists' => [$list('[]', $many), true];
        yield 'lists of nine' => [$list('[1,2,3,4,5,6,7,8,9]', 20_000), true];
        yield 'objects of one' => [$list('{"a":1}', $many), true];
        yield 'empty objects' => [$list('{}', $many), true];
        yield 'objects of nine' => [$list('{"a":1,"b":2,"c":3,"d":4,"e":5,"f":6,"g":7,"h":8,"i":9}', 20_000), true];
        yield 'one object of many members' => ['{' . self::each(static fn(int $i): string => '"' . $i . 'k":"v' . $i . '"', $most) . '}', true];
        yield 'one object of numeric members' => ['{' . self::each(static fn(int $i): string => '"' . ($i * 7) . '":1', $most) . '}', true];
        yield 'short strings' => [$list('"ab"', $many), true];
        yield 'empty strings' => [$list('""', $many), true];
        yield 'paths' => ['[' . self::each(static fn(int $i): string => '"/media/shows/A Title ' . $i . '/Season 01"', 40_000) . ']', true];
        yield 'one long string' => ['{"a":"' . str_repeat('x', 2_000_000) . '"}', true];
        yield 'escapes' => ['{"a":"' . str_repeat('\\u00e9', 300_000) . '"}', true];
        yield 'deep nesting' => [$list(str_repeat('[', 400) . '1' . str_repeat(']', 400), 200), true];
        // 65,537 values take a whole chunk more than they hold, and so do 32,769 members.
        yield 'lists of 129' => [$list($list('1', 129), 2_000), true];
        yield 'lists of 32,769' => [$list($list('1', 32_769), 6), true];
        yield 'lists of 65,537' => [$list($list('1', 65_537), 4), true];
        yield 'a list of 262,145' => [$list('1', 262_145), true];
        yield 'objects of 65' => [$list('{' . self::each(static fn(int $i): string => '"k' . $i . '":1', 65) . '}', 1_000), true];
        yield 'objects of 16,385' => [$list('{' . self::each(static fn(int $i): string => '"k' . $i . '":1', 16_385) . '}', 4), true];
        yield 'objects of the most members' => [$list('{' . self::each(static fn(int $i): string => '"k' . $i . '":1', $most) . '}', 4), true];
        // One byte past a page, past a chunk's half, and past a chunk.
        yield 'strings past a small block' => [$list('"' . str_repeat('x', 3_048) . '"', 1_000), true];
        yield 'strings past a page' => [$list('"' . str_repeat('x', 4_072) . '"', 1_000), true];
        yield 'strings past half a chunk' => [$list('"' . str_repeat('x', 1_048_600) . '"', 5), true];
        yield 'strings past a chunk' => [$list('"' . str_repeat('x', 2_097_200) . '"', 3), true];
        yield 'keys past a page' => [$list('{"' . str_repeat('x', 4_072) . '":1}', 1_000), true];
        yield 'a string of escaped quotation marks' => ['["' . str_repeat(str_repeat('x', 900) . '\\"', 3_000) . '"]', true];
        yield 'form values past a page' => [implode('&', array_map(static fn(int $i): string => "k{$i}=" . str_repeat('x', 4_072), range(1, 1_000))), false];
        yield 'form values past a chunk' => [implode('&', array_map(static fn(int $i): string => "k{$i}=" . str_repeat('x', 2_097_200), range(1, 3))), false];
        yield 'form keys past a page' => [implode('&', array_map(static fn(int $i): string => str_repeat('x', 4_072) . "{$i}=1", range(1, 1_000))), false];
        yield 'a form of one field' => ['a=1', false];
        yield 'a form of 16,385 fields' => [implode('&', array_map(static fn(int $i): string => "key{$i}=value{$i}", range(1, 16_385))), false];
        yield 'form fields' => [implode('&', array_map(static fn(int $i): string => "key{$i}=value{$i}", range(1, $most))), false];
        yield 'form pairs of one key' => ['a=1' . str_repeat('&a=1', $most - 1), false];
        yield 'form pairs with no value' => ['a=1' . str_repeat('&', $many), false];
        yield 'one long form value' => ['a=' . str_repeat('x', 2_000_000), false];
        yield 'one encoded form value' => ['a=' . str_repeat('%41', 600_000), false];
    }

    /** @param \Closure(int): string $unit */
    private static function each(\Closure $unit, int $count): string
    {
        return implode(',', array_map($unit, range(1, $count)));
    }

    /** A body that is one string decodes to that string, which takes as much memory as it is long. */
    public function testABodyThatIsOneStringIsCountedByItsLength(): void
    {
        $long = str_repeat('x', 2_000_000);

        self::assertGreaterThanOrEqual(strlen($long), RequestBodyMemory::forJson('"' . $long . '"'));
        self::assertGreaterThanOrEqual(strlen($long), RequestBodyMemory::forJson(" 
\"" . $long . '" and more'));
    }

    /** A body JSON fails on at its first byte is not judged as JSON. */
    public function testABodyNoListOrObjectStartsTakesNoJsonMemory(): void
    {
        self::assertSame(0, RequestBodyMemory::forJson('files[]=1&files[]=2'));
        self::assertSame(0, RequestBodyMemory::forJson(''));
        self::assertGreaterThan(0, RequestBodyMemory::forJson(" \t\r\n[1]"));
    }

    /**
     * A body this process has no memory for is refused, and the process goes on. The process is
     * its own, because running out of memory ends it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('heavyBodies')]
    public function testABodyThereIsNoMemoryForIsRefused(string $head, string $unit, int $times, string $tail): void
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 96 * 1024 * 1024));
        $body = RequestBody::undecoded($head . str_repeat($unit, $times) . $tail, 'application/json');
        $body->accept();

        self::assertSame(RequestBodyRefusal::TooHeavy, $body->refusal());
        self::assertSame([], $body->fields());
        self::assertFalse($body->hasUnreadableJson());

        $next = RequestBody::undecoded('{"files":[' . implode(',', range(1, 200_000)) . ']}', 'application/json');
        $next->accept();

        self::assertNull($next->refusal());
        self::assertCount(1, $next->fields());
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function heavyBodies(): array
    {
        return [
            'nested lists'    => ['[', '[1],', 800_000, '1]'],
            'lists left open' => ['[', '[1],', 800_000, ''],
            'nested objects'  => ['[', '{"a":1},', 400_000, '1]'],
            'form separators' => ['', '&', 4_000_000, ''],
            'form pairs'      => ['', 'ab=cd&', 600_000, ''],
        ];
    }
}
