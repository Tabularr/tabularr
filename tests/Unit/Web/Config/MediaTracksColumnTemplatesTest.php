<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use PHPUnit\Framework\TestCase;

/**
 * Media Tracks is a column layout for checking a file's tracks, kept in the order it was made
 * with and with its labels in whole words, and Video Tracks, Audio Tracks, and Subtitle Tracks are narrower forms
 * of it for a screen too narrow for all of it. Each narrower form keeps the file name and the wide layout's order and labels for its own
 * tracks, so a person who switches between them finds every column where the wide one has it.
 */
final class MediaTracksColumnTemplatesTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/column/';

    /** The Media Tracks layout in its own order, each column with its own label. */
    private const array MEDIA_TRACKS = [
        ['file.filename', 'Filename'], ['entry.volume_plus_entry', 'Season and Episode'], ['release.release_group', 'Group'],
        ['release.quality_name', 'Quality'], ['file.file_size', 'Size'], ['file.file_type', 'Type'],
        ['file.file_mtime', 'Modified'], ['file.folder_name', 'Parent'], ['video.track_id', 'Video ID'],
        ['video.format', 'Video Format'], ['video.codec_id', 'Codec'], ['general.format', 'Container'],
        ['video.resolution', 'Resolution'], ['general.overall_bit_rate', 'Bitrate'], ['general.duration', 'Duration'],
        ['general.audio_count', 'Audio Tracks'], ['audio.track_id', 'ID'], ['audio.title', 'Title'], ['audio.codec_id', 'Codec'],
        ['audio.channels', 'Channels'], ['audio.language_normalized', 'Language'], ['audio.default', 'Default'],
        ['audio.forced', 'Forced'], ['general.text_count', 'Subtitle Tracks'], ['text.track_id', 'ID'], ['text.title', 'Title'],
        ['text.codec_id', 'Codec'], ['text.language_normalized', 'Language'], ['text.default', 'Default'],
        ['text.forced', 'Forced'],
    ];

    /** @return array<string, mixed> */
    private static function template(string $file): array
    {
        $template = json_decode((string) file_get_contents(self::DIR . $file), true);
        self::assertIsArray($template, $file);
        $named = [];
        foreach ($template as $field => $value) {
            $named[(string) $field] = $value;
        }

        return $named;
    }

    /** @return list<array{0: string, 1: string}> */
    private static function columns(string $file): array
    {
        $columns = [];
        foreach ((array) (self::template($file)['config'] ?? []) as $column) {
            self::assertIsArray($column);
            $key = $column['key'] ?? '';
            $label = $column['label'] ?? '';
            self::assertIsString($key);
            self::assertIsString($label);
            $columns[] = [$key, $label];
        }

        return $columns;
    }

    public function testMediaTracksIsTheOwnersLayout(): void
    {
        self::assertSame('Media Tracks', self::template('media-tracks.json')['name'] ?? null);
        self::assertSame(self::MEDIA_TRACKS, self::columns('media-tracks.json'));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function narrowerForms(): iterable
    {
        yield 'video' => ['video-tracks.json', 'Video Tracks', 'video.'];
        yield 'audio' => ['audio-tracks.json', 'Audio Tracks', 'audio.'];
        yield 'subtitles' => ['subtitle-tracks.json', 'Subtitle Tracks', 'text.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('narrowerForms')]
    public function testANarrowerFormKeepsTheFileNameAndItsTracksInTheOwnersOrderAndWords(string $file, string $name, string $tracks): void
    {
        self::assertSame($name, self::template($file)['name'] ?? null);
        $columns = self::columns($file);
        self::assertSame(['file.filename', 'Filename'], $columns[0]);

        $wide = self::MEDIA_TRACKS;
        $at = 0;
        foreach ($columns as $column) {
            $found = array_search($column, array_slice($wide, $at), true);
            self::assertIsInt($found, $name . ' takes ' . $column[0] . ' as Media Tracks has it, after the column before it.');
            $at += $found + 1;
        }

        $own = array_values(array_filter($wide, static fn(array $column): bool => str_starts_with($column[0], $tracks)));
        self::assertSame($own, array_values(array_filter($columns, static fn(array $column): bool => str_starts_with($column[0], $tracks))), $name . ' keeps every column of its own tracks.');
        foreach (['entry.volume_plus_entry', 'release.release_group', 'release.quality_name'] as $left) {
            self::assertNotContains($left, array_column($columns, 0), $name . ' leaves out what a track check does not need.');
        }
    }
}
