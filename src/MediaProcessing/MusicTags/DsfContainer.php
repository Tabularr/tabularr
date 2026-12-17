<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of a DSF file, which are an ID3v2 tag at the offset its header names.
 *
 * A DSF file is three chunks, each a four-letter name and a 64-bit little-endian size that counts
 * the chunk's own header: `DSD ` of 28 bytes, which holds the size of the whole file and the offset
 * of the tag, or 0 when the file has none, then `fmt `, then `data` with the samples. The tag
 * follows the samples. A write copies every byte but the old tag as it was, puts the edited tag,
 * or a new version 2.3 tag, at the end of the file, and writes the file's size and the tag's offset
 * in the `DSD ` chunk again.
 */
final class DsfContainer implements MusicTagContainer
{
    /** The size of the `DSD ` chunk, header included, which the format fixes. */
    private const int HEADER_SIZE = 28;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $layout = $this->layout($in, $size);
        if (is_string($layout)) {
            return $layout;
        }

        return new MusicTagContents($format, $layout['tag']?->fields() ?? [], $layout['tag']?->pictures() ?? []);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $layout = $this->layout($in, $size);
        if (is_string($layout)) {
            return $layout;
        }
        $edited = ($layout['tag'] ?? Id3v2Tag::empty())->edited($edit);
        if (!$edited->fits()) {
            return 'the ID3v2 tag would be larger than the 256 MB the format allows';
        }
        $tagBytes = $edited->bytes();
        // Every byte but the old tag keeps its place, so the samples and anything a writer left
        // after them stay as they were, and the new tag goes at the end.
        $before = $layout['tagAt'] ?? $size;
        $after = $layout['tagAt'] === null ? 0 : $size - $layout['tagAt'] - $layout['tagLength'];
        $tagAt = $before + $after;
        $header = Streams::read($in, 0, self::HEADER_SIZE);
        if ($header === null) {
            return 'its DSD chunk could not be read';
        }
        $header = substr($header, 0, 12) . pack('P', $tagAt + strlen($tagBytes)) . pack('P', $tagAt);
        if (!Streams::write($out, $header)) {
            return 'the new copy could not be written';
        }
        if (!Streams::copy($in, $out, self::HEADER_SIZE, $before - self::HEADER_SIZE)
            || ($after > 0 && !Streams::copy($in, $out, $before + $layout['tagLength'], $after))) {
            return 'its audio could not be copied';
        }

        return Streams::write($out, $tagBytes) ? null : 'the new copy could not be written';
    }

    /**
     * The file's tag with where it starts and its length, or null for each when the file has none,
     * or why the file could not be read. The size the `DSD ` chunk names is not trusted, because
     * the file on disk says how large it is.
     *
     * @param resource $in
     * @return array{tag: ?Id3v2Tag, tagAt: ?int, tagLength: int}|string
     */
    private function layout($in, int $size): array|string
    {
        $header = Streams::read($in, 0, min($size, self::HEADER_SIZE));
        if ($header === null || strlen($header) < self::HEADER_SIZE || !str_starts_with($header, 'DSD ') || Bytes::u64le($header, 4) !== self::HEADER_SIZE) {
            return 'its DSD chunk is damaged';
        }
        $fmt = Streams::read($in, self::HEADER_SIZE, min(12, max(0, $size - self::HEADER_SIZE)));
        $fmtSize = $fmt === null ? null : Bytes::u64le($fmt, 4);
        if ($fmt === null || !str_starts_with($fmt, 'fmt ') || $fmtSize === null || $fmtSize < 12 || self::HEADER_SIZE + $fmtSize + 12 > $size) {
            return 'its fmt chunk is damaged';
        }
        $dataAt = self::HEADER_SIZE + $fmtSize;
        $data = Streams::read($in, $dataAt, 12);
        $dataSize = $data === null ? null : Bytes::u64le($data, 4);
        if ($data === null || !str_starts_with($data, 'data') || $dataSize === null || $dataSize < 12) {
            return 'its data chunk is damaged';
        }
        $audioEnd = $dataAt + $dataSize;
        if ($audioEnd > $size) {
            return 'its data chunk runs past the end of the file';
        }
        $tagAt = Bytes::u64le($header, 20);
        if ($tagAt === 0) {
            return ['tag' => null, 'tagAt' => null, 'tagLength' => 0];
        }
        if ($tagAt === null || $tagAt < $audioEnd || $tagAt + 10 > $size) {
            return 'its header names a tag outside the file';
        }
        $tagHead = Streams::read($in, $tagAt, 10);
        $tagLength = $tagHead === null ? 0 : MusicTagFormat::id3Length($tagHead);
        if ($tagLength === 0) {
            return 'its header names a tag where no ID3v2 tag is';
        }
        if ($tagAt + $tagLength > $size) {
            return 'its ID3v2 tag runs past the end of the file';
        }
        $bytes = Streams::read($in, $tagAt, $tagLength);
        $tag = $bytes === null ? 'its ID3v2 tag could not be read' : Id3v2Tag::parse($bytes);

        return is_string($tag) ? $tag : ['tag' => $tag, 'tagAt' => $tagAt, 'tagLength' => $tagLength];
    }
}
