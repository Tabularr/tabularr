<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Api\ListEntry;
use PresetSite\Api\ListParts;
use PresetSite\Api\PublicApi;
use PresetSite\Submissions\About;

/**
 * Holds how the list for the app is cut into parts: every preset in exactly one, in order, and no part past
 * what an app reads, however its texts are written.
 */
final class PresetListPartsTest extends TestCase
{
    /** What the app reads of one answer, SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES. */
    private const int APP_READS = 8_388_608;

    /** The longest file the website keeps, DrawClient's limit. */
    private const int LONGEST_FILE = 64_512;

    /** How many `[` and `{` the app takes in one answer, SettingsRegistry::ONLINE_PRESETS_MOST_PARTS. */
    private const int APP_COUNTS = 50_000;

    public function testAListThatFitsIsOnePart(): void
    {
        $parts = ListParts::of([self::listed('aaaa0001', 1, 1_500), self::listed('aaaa0002', 3, 900)]);

        self::assertSame([['aaaa0001', 'aaaa0002']], $parts->parts);
        self::assertSame(['aaaa0001', 'aaaa0002'], $parts->part(1));
        self::assertNull($parts->part(2));
        self::assertNull($parts->part(0));
        self::assertSame([], ListParts::of([])->parts);
    }

    public function testEveryPresetIsInOnePartInOrder(): void
    {
        $listed = [];
        for ($i = 0; $i < 2_500; $i++) {
            $listed[] = self::listed(sprintf('%08x', $i), 1, ($i * 7_919) % self::LONGEST_FILE);
        }
        $parts = ListParts::of($listed);

        self::assertGreaterThan(1, count($parts->parts));
        self::assertSame(array_column($listed, 'id'), array_merge(...$parts->parts));
        $sizes = array_column($listed, 'size', 'id');
        foreach ($parts->parts as $part) {
            self::assertLessThanOrEqual(ListParts::MOST_BYTES, array_sum(array_map(static fn(string $id): int => 2 * $sizes[$id] + ListParts::ENTRY_BYTES, $part)));
        }
    }

    public function testAFileLongerThanAPartStillHasOne(): void
    {
        $parts = ListParts::of([self::listed('aaaa0001', 1, 10), self::listed('aaaa0002', 1, ListParts::MOST_BYTES), self::listed('aaaa0003', 1, 10)]);

        self::assertSame([['aaaa0001'], ['aaaa0002'], ['aaaa0003']], $parts->parts);
    }

    /**
     * The worst a part can hold: files of quotation marks alone, every text at its longest in characters of four bytes,
     * and two hundred collections at their longest that each name the same presets.
     */
    public function testTheWorstPartFitsWhatTheAppReads(): void
    {
        $listed = [];
        $rows   = [];
        $file   = str_repeat('"', self::LONGEST_FILE);
        for ($i = 0; $i < 200; $i++) {
            $id       = sprintf('%08x', $i);
            $listed[] = self::listed($id, 65_535, strlen($file));
            $rows[$id] = self::worstRow($id, $file);
        }
        $long        = static fn(int $characters): string => str_repeat('𝒜', $characters);
        $collections = [];
        for ($i = 0; $i < 200; $i++) {
            $collections[] = ['id' => sprintf('c%07x', $i), 'name' => $long(60), 'description' => $long(300), 'author' => str_repeat('x', 100) . ' on GitHub', 'login' => str_repeat('x', 100), 'presets' => array_map(strval(...), array_slice(array_keys($rows), 0, 24)), 'url' => '/c/' . sprintf('c%07x', $i) . '/' . str_repeat('x', 60)];
        }
        $parts = ListParts::of($listed, $collections);
        foreach ($parts->parts as $number => $part) {
            $presets = array_map(static fn(string $id): array => ListEntry::ofRow($rows[$id], 4.123456, $parts->in[$id] ?? []), $part);
            $json    = json_encode(['version' => 2, 'presets' => $presets] + ($number === 0 ? ['parts' => array_fill(0, 999, '/api/2/index/999.json?list=0123456789abcdef'), 'collections' => $collections] : []), PublicApi::JSON_FLAGS) . "
";
            self::assertLessThan(self::APP_READS, strlen($json), 'Part ' . ($number + 1));
            self::assertLessThan(self::APP_COUNTS, ListParts::brackets($json), 'Part ' . ($number + 1));
        }
        $entry = json_encode(ListEntry::ofRow(self::worstRow('aaaa0001', ''), 4.123456), PublicApi::JSON_FLAGS);
        self::assertLessThan(ListParts::ENTRY_BYTES, strlen($entry) + 1, 'An entry beside its file comes to more than a part reckons.');
    }

    /** The app counts the brackets of an answer before it reads it, those in a file's text too, and refuses one with more. */
    public function testAPartHoldsNoMoreBracketsThanTheAppCounts(): void
    {
        $listed = [];
        for ($i = 0; $i < 300; $i++) {
            $listed[] = self::listed(sprintf('%08x', $i), 1, 20_000, 1_500);
        }
        $parts = ListParts::of($listed);

        self::assertSame(array_column($listed, 'id'), array_merge(...$parts->parts));
        foreach ($parts->parts as $number => $part) {
            self::assertLessThan(self::APP_COUNTS, self::bracketsOf($part, $listed, $number === 0 ? [] : null), 'Part ' . ($number + 1));
        }
    }

    public function testAPresetTheAppCouldNotReadAloneIsLeftOut(): void
    {
        $parts = ListParts::of([self::listed('aaaa0001', 1, 10), self::listed('aaaa0002', 1, 60_000, self::APP_COUNTS), self::listed('aaaa0003', 1, 10)]);

        self::assertSame([['aaaa0001', 'aaaa0003']], $parts->parts);
    }

    /** The first part names the collections, whose bytes and brackets it holds beside its presets. */
    public function testTheFirstPartLeavesRoomForTheCollections(): void
    {
        $listed = [];
        // 48 entries of 1,020 brackets fill a part to 48,963 of its 49,000.
        for ($i = 0; $i < 49; $i++) {
            $listed[] = self::listed(sprintf('%08x', $i), 1, 1_000, 1_017);
        }
        $collections = [self::collection('c0000001', ['00000003', '00000001'], str_repeat('[', 300)), self::collection('c0000002', ['00000001'], '')];
        $parts       = ListParts::of($listed, $collections);

        self::assertSame(array_column($listed, 'id'), array_merge(...$parts->parts));
        self::assertLessThan(self::APP_COUNTS, self::bracketsOf($parts->parts[0], $listed, $collections));
        self::assertSame([48, 47], [count(ListParts::of($listed)->parts[0]), count($parts->parts[0])], 'The collections take the room of one preset.');
        self::assertSame(['00000003' => ['c0000001'], '00000001' => ['c0000001', 'c0000002']], $parts->in);
        self::assertNotSame($parts->mark, ListParts::of($listed)->mark, 'A collection changes what each part says.');
        self::assertNotSame($parts->mark, ListParts::of($listed, [$collections[0]])->mark);
    }

    public function testTheMarkChangesWithWhatTheListHolds(): void
    {
        $list = [self::listed('aaaa0001', 1, 100), self::listed('aaaa0002', 1, 200)];
        $mark = ListParts::of($list)->mark;

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $mark);
        self::assertSame($mark, ListParts::of($list)->mark);
        self::assertNotSame($mark, ListParts::of([$list[0], self::listed('aaaa0002', 2, 200)])->mark, 'A new version.');
        self::assertNotSame($mark, ListParts::of([$list[0]])->mark, 'One left.');
        self::assertNotSame($mark, ListParts::of([...$list, self::listed('aaaa0003', 1, 1)])->mark, 'One joined.');
        self::assertNotSame($mark, ListParts::of([$list[1], $list[0]])->mark, 'The order.');
    }

    /**
     * @return array{id: string, number: int, size: int, brackets: int}
     */
    private static function listed(string $id, int $number, int $size, int $brackets = 0): array
    {
        return ['id' => $id, 'number' => $number, 'size' => $size, 'brackets' => $brackets];
    }

    /**
     * @param list<string> $presets
     * @return array{id: string, name: string, description: string, author: string, login: string, presets: list<string>, url: string}
     */
    private static function collection(string $id, array $presets, string $description): array
    {
        return ['id' => $id, 'name' => 'A collection', 'description' => $description, 'author' => 'Tabularr', 'login' => '', 'presets' => $presets, 'url' => '/c/' . $id . '/a-collection'];
    }

    /**
     * The brackets of a part as the app counts them: the answer's own, each entry's three, and those of the texts.
     *
     * @param list<string>                                                      $part
     * @param list<array{id: string, number: int, size: int, brackets: int}> $listed
     * @param list<array<string, mixed>>|null                                   $collections Those of the first part, or null for a later one.
     */
    private static function bracketsOf(array $part, array $listed, ?array $collections): int
    {
        $brackets = array_column($listed, 'brackets', 'id');
        $beside   = $collections === null ? 2 : 3 + substr_count((string) json_encode($collections), '[') + substr_count((string) json_encode($collections), '{');

        return $beside + array_sum(array_map(static fn(string $id): int => $brackets[$id] + 3, $part));
    }

    /**
     * @return array<string, string|int|null>
     */
    private static function worstRow(string $id, string $file): array
    {
        $long = static fn(int $characters): string => str_repeat('𝒜', $characters);

        return [
            'id' => $id, 'kind' => 'column', 'public_since' => '2026-11-26 12:00:00', 'login' => str_repeat('x', 100), 'number' => 65_535,
            'name' => $long(About::LENGTHS[About::NAME]), 'category' => $long(60), 'description' => $long(About::LENGTHS[About::DESCRIPTION]), 'words' => $long(About::LENGTHS[About::WORDS]),
            'license' => 'CC-BY-4.0', 'made_with' => $long(60), 'json' => $file, 'decided_at' => '2026-11-26 12:00:00', 'changes' => $long(300),
            'downloads' => 4_294_967_295, 'saves' => 4_294_967_295, 'ratings' => 4_294_967_295, 'stars' => 4_294_967_295,
        ];
    }
}
