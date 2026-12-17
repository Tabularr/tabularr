<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of a WAV or AIFF file, which are an ID3v2 tag in a chunk named `id3 ` or `ID3 `.
 *
 * Both files are one outer chunk, `RIFF` with `WAVE` in a WAV file and `FORM` with `AIFF` or `AIFC`
 * in an AIFF file, holding chunks of a four-letter name, a 32-bit size, and the data, with a zero
 * byte after data of an odd length. WAV writes its sizes little-endian and AIFF big-endian. A write
 * copies every other chunk in its place, puts the edited tag in a chunk at the end, and writes the
 * outer chunk's size again.
 */
final class ChunkContainer implements MusicTagContainer
{
    /** The largest file a 32-bit outer chunk size can describe. */
    private const int MAX_SIZE = 0xFFFFFFFF;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $chunks = $this->chunks($in, $size, $format);
        if (is_string($chunks)) {
            return $chunks;
        }
        $tag = $this->tag($in, $chunks);
        if (is_string($tag)) {
            return $tag;
        }

        return new MusicTagContents($format, $tag?->fields() ?? [], $tag?->pictures() ?? []);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $chunks = $this->chunks($in, $size, $format);
        if (is_string($chunks)) {
            return $chunks;
        }
        $tag = $this->tag($in, $chunks);
        if (is_string($tag)) {
            return $tag;
        }
        $edited = ($tag ?? Id3v2Tag::empty())->edited($edit);
        if (!$edited->fits()) {
            return 'the ID3v2 tag would be larger than the 256 MB the format allows';
        }
        $tagBytes = $edited->bytes();
        $kept = array_values(array_filter($chunks, static fn(array $chunk): bool => !self::isTag($chunk['id'])));
        $total = 4;
        foreach ($kept as $chunk) {
            $total += 8 + $chunk['size'] + ($chunk['size'] % 2);
        }
        $total += 8 + strlen($tagBytes) + (strlen($tagBytes) % 2);
        if ($total + 8 > self::MAX_SIZE) {
            return 'the file would be larger than the 4 GB its format can say';
        }
        $big = $format === MusicTagFormat::Aiff;
        $outer = Streams::read($in, 0, 12);
        if ($outer === null || !Streams::write($out, substr($outer, 0, 4) . ($big ? pack('N', $total) : pack('V', $total)) . substr($outer, 8, 4))) {
            return 'the new copy could not be written';
        }
        foreach ($kept as $chunk) {
            if (!Streams::copy($in, $out, $chunk['at'], 8 + $chunk['size']) || ($chunk['size'] % 2 === 1 && !Streams::write($out, "\x00"))) {
                return 'its audio could not be copied';
            }
        }
        $id = $tag === null ? ($big ? 'ID3 ' : 'id3 ') : $this->tagId($chunks);
        $chunk = $id . ($big ? pack('N', strlen($tagBytes)) : pack('V', strlen($tagBytes))) . $tagBytes . (strlen($tagBytes) % 2 === 1 ? "\x00" : '');

        return Streams::write($out, $chunk) ? null : 'the new copy could not be written';
    }

    /**
     * Each chunk inside the outer chunk, with where its header starts and its size, or why they
     * could not be read. The walk ends at the end of the file even where the outer size says more,
     * because a file cut short or written while it was recorded often says the wrong size.
     *
     * @param resource $in
     * @return list<array{id: string, at: int, size: int}>|string
     */
    private function chunks($in, int $size, MusicTagFormat $format): array|string
    {
        $big = $format === MusicTagFormat::Aiff;
        $chunks = [];
        $at = 12;
        while ($at + 8 <= $size) {
            $header = Streams::read($in, $at, 8);
            if ($header === null) {
                return 'its chunks could not be read';
            }
            $length = $big ? Bytes::u32be($header, 4) : Bytes::u32le($header, 4);
            if ($length === null || $at + 8 + $length > $size) {
                return 'its ' . trim(preg_replace('/[^ -~]/', '?', substr($header, 0, 4)) ?? '') . ' chunk runs past the end of the file';
            }
            $chunks[] = ['id' => substr($header, 0, 4), 'at' => $at, 'size' => $length];
            $at += 8 + $length + ($length % 2);
        }

        return $chunks;
    }

    /**
     * The ID3v2 tag in the file's tag chunk, or null when it has none.
     *
     * @param resource $in
     * @param list<array{id: string, at: int, size: int}> $chunks
     */
    private function tag($in, array $chunks): Id3v2Tag|string|null
    {
        foreach ($chunks as $chunk) {
            if (!self::isTag($chunk['id'])) {
                continue;
            }
            $bytes = Streams::read($in, $chunk['at'] + 8, $chunk['size']);

            return $bytes === null ? 'its ID3 chunk could not be read' : Id3v2Tag::parse($bytes);
        }

        return null;
    }

    /** @param list<array{id: string, at: int, size: int}> $chunks */
    private function tagId(array $chunks): string
    {
        foreach ($chunks as $chunk) {
            if (self::isTag($chunk['id'])) {
                return $chunk['id'];
            }
        }

        return 'id3 ';
    }

    private static function isTag(string $id): bool
    {
        return $id === 'id3 ' || $id === 'ID3 ';
    }
}
