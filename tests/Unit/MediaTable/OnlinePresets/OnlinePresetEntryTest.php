<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\OnlinePresets;

use App\Config\SettingsRegistry;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\Presets\PresetFileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds what this version reads of a preset in the website's list: its standing, its dates, and its file.
 */
final class OnlinePresetEntryTest extends TestCase
{
    /**
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function listed(array $more = []): array
    {
        return $more + ['id' => '1d0a7c4e', 'kind' => 'style', 'name' => 'Cinema HDR', 'category' => 'Video', 'description' => 'Pills.', 'words' => 'hdr', 'author' => 'okapi-example',
            'license' => 'CC BY 4.0', 'number' => 3, 'made_with' => '0.1.0-beta'];
    }

    public function testTheStandingTheDatesAndTheFileAreRead(): void
    {
        $entry = OnlinePresetEntry::fromList(self::listed([
            'published' => '2026-09-26', 'updated' => '2026-11-22', 'note' => 'Adds HDR Vivid.', 'rating' => ['count' => 38, 'average' => 4.7, 'order' => 4.52],
            'saves' => 298, 'downloads' => 412, 'file' => '{"version":1,"preset_type":"style"}',
        ]));

        self::assertNotNull($entry);
        self::assertSame(
            ['2026-09-26', '2026-11-22', 'Adds HDR Vivid.', 38, 4.7, 4.52, 298, '{"version":1,"preset_type":"style"}'],
            [$entry->published, $entry->updated, $entry->note, $entry->ratings, $entry->average, $entry->order, $entry->saves, $entry->file],
        );
        self::assertEquals($entry, OnlinePresetEntry::fromList($entry->toArray()), 'A kept entry reads back as it was.');
    }

    public function testAListWithoutThemReadsAsNoStandingAndNoFile(): void
    {
        $entry = OnlinePresetEntry::fromList(self::listed());

        self::assertNotNull($entry);
        self::assertSame(['', '', 0, null, null, 0, ''], [$entry->published, $entry->updated, $entry->ratings, $entry->average, $entry->order, $entry->saves, $entry->file]);
    }

    /** @return iterable<string, array{array<string, mixed>, string, mixed}> */
    public static function nonsense(): iterable
    {
        yield 'a date that is no date' => [['published' => '26 September'], 'published', ''];
        yield 'a date with a time' => [['updated' => '2026-11-22T10:00:00Z'], 'updated', ''];
        yield 'a count below zero' => [['saves' => -4], 'saves', 0];
        yield 'a count that is text' => [['saves' => '298'], 'saves', 0];
        yield 'an average past five' => [['rating' => ['count' => 9, 'average' => 7.5, 'order' => 4.0]], 'average', null];
        yield 'an average that is text' => [['rating' => ['count' => 9, 'average' => 'high', 'order' => 4.0]], 'average', null];
        yield 'a rating that is a number' => [['rating' => 5], 'ratings', 0];
        yield 'a file that is not text' => [['file' => ['version' => 1]], 'file', ''];
        yield 'a file too large' => [['file' => str_repeat('x', SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES + 1)], 'file', ''];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('nonsense')]
    public function testWhatIsNotWhatTheWebsiteSendsIsLeftOut(array $more, string $field, mixed $expected): void
    {
        $entry = OnlinePresetEntry::fromList(self::listed($more));

        self::assertNotNull($entry, 'A wrong field cost the whole preset.');
        self::assertSame($expected, $entry->{$field});
    }

    public function testATagSetIsReadLikeTheOtherKinds(): void
    {
        $entry = OnlinePresetEntry::fromList(self::listed(['kind' => TagSetFile::KIND]));

        self::assertNotNull($entry, 'The list drops a tag set.');
        self::assertSame(TagSetFile::KIND, $entry->kind);
        self::assertSame([...PresetFileReader::KINDS, TagSetFile::KIND], OnlinePresetEntry::KINDS, 'The list reads a kind no reader of this version reads, or drops one.');
        self::assertNull(OnlinePresetEntry::fromList(self::listed(['kind' => 'tracks'])));
    }

    public function testANoteIsCutAndCleanedAsAnyTextIs(): void
    {
        $entry = OnlinePresetEntry::fromList(self::listed(['note' => "Adds\u{202E} HDR " . str_repeat('a', 900)]));

        self::assertNotNull($entry);
        self::assertStringStartsWith('Adds HDR ', $entry->note);
        self::assertLessThanOrEqual(400, mb_strlen($entry->note));
    }
}
