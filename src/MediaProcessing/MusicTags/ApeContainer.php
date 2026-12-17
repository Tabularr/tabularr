<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of a WavPack, Monkey's Audio, Musepack, TAK, or OptimFROG file, which are an APEv2 tag
 * at the end of the file, before an ID3v1 tag when the file has one.
 *
 * The tag is a 32-byte header, its items, and a 32-byte footer, both starting with `APETAGEX` and
 * giving the version, the size of the items and the footer, the number of items, and flags, all
 * little-endian. Each item is the size of its value, its flags, whose second and third bits say
 * whether the value is UTF-8 text or binary, a key of ASCII letters ending in a zero, and the value.
 * A picture is a binary item named `Cover Art (Front)` or another `Cover Art (...)`, holding a file
 * name, a zero, and the picture's bytes. An APEv1 tag of version 1000 has no header and only text.
 *
 * A write copies the audio, writes the tag again as version 2000 with a header and a footer, with
 * every item the edit leaves alone as it was, and copies an ID3v1 tag after it as it was. An MP3
 * file can carry an APEv2 tag too, which mp3gain writes its ReplayGain values in, so
 * {@see copyFrom()} takes the fields an edit replaces out of it, and players that read APEv2 first
 * find no older value there.
 */
final class ApeContainer implements MusicTagContainer
{
    private const string PREAMBLE = 'APETAGEX';

    private const int HAS_HEADER = 0x80000000;

    private const int IS_HEADER = 0x20000000;

    private const int BINARY = 0x02;

    private const int TYPE_BITS = 0x06;

    private const string FRONT_COVER = 'Cover Art (Front)';

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $tag = $this->tag($in, $size);
        if (is_string($tag)) {
            return $tag;
        }
        $fields = [];
        $pictures = [];
        foreach ($tag['items'] as $item) {
            if (($item['flags'] & self::TYPE_BITS) === 0) {
                $fields[] = [$item['key'], $item['value']];
                continue;
            }
            $picture = self::picture($item);
            if ($picture !== null) {
                $pictures[] = $picture;
            }
        }

        return new MusicTagContents($format, $fields, $pictures);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        return $this->copyFrom($in, $size, $out, 0, $edit, true);
    }

    /**
     * Copies the file from `$from` to its end with the edit made in its APEv2 tag. With `$adds` off
     * the edit only takes items out, as an MP3 file's APEv2 tag needs when its own tags are written
     * in ID3v2, and a tag left with no items is left out.
     *
     * @param resource $in
     * @param resource $out
     */
    public function copyFrom($in, int $size, $out, int $from, MusicTagEdit $edit, bool $adds): ?string
    {
        $tag = $this->tag($in, $size);
        if (is_string($tag)) {
            return $tag;
        }
        if ($tag['start'] < $from) {
            return 'its APEv2 tag overlaps its other tags';
        }
        $items = '';
        $count = 0;
        foreach ($tag['items'] as $item) {
            $text = ($item['flags'] & self::TYPE_BITS) === 0;
            if ($text && $edit->drops($item['key'])) {
                continue;
            }
            $picture = $text ? null : self::picture($item);
            if ($adds && $picture !== null && $edit->dropsPicture($picture)) {
                continue;
            }
            $items .= pack('VV', strlen($item['value']), $item['flags']) . $item['key'] . "\x00" . $item['value'];
            $count++;
        }
        if ($adds) {
            foreach ($edit->set as $key => $value) {
                $items .= pack('VV', strlen($value), 0) . $key . "\x00" . $value;
                $count++;
            }
            if ($edit->cover !== null) {
                $value = 'cover.' . ($edit->cover->mime === 'image/png' ? 'png' : 'jpg') . "\x00" . $edit->cover->bytes;
                $items .= pack('VV', strlen($value), self::BINARY) . self::FRONT_COVER . "\x00" . $value;
                $count++;
            }
        }
        $tagSize = strlen($items) + 32;
        $frame = static fn(int $flags): string => self::PREAMBLE . pack('VVVV', 2000, $tagSize, $count, $flags) . str_repeat("\x00", 8);
        $bytes = $count === 0 && !$adds ? '' : $frame(self::HAS_HEADER | self::IS_HEADER) . $items . $frame(self::HAS_HEADER);
        if (!Streams::copy($in, $out, $from, $tag['start'] - $from) || !Streams::write($out, $bytes)) {
            return 'the new copy could not be written';
        }

        return Streams::copy($in, $out, $tag['end'], $size - $tag['end']) ? null : 'its ID3v1 tag could not be copied';
    }

    /**
     * Where the APEv2 tag starts and where it ends, which is where the audio ends when the file has
     * none, and its items, or why the tag could not be read.
     *
     * @param resource $in
     * @return array{start: int, end: int, items: list<array{key: string, flags: int, value: string}>}|string
     */
    private function tag($in, int $size): array|string
    {
        $end = $size;
        if ($size >= 128 && Streams::read($in, $size - 128, 3) === 'TAG') {
            $end = $size - 128;
        }
        $footer = $end >= 32 ? Streams::read($in, $end - 32, 32) : null;
        if ($footer === null || !str_starts_with($footer, self::PREAMBLE)) {
            return ['start' => $end, 'end' => $end, 'items' => []];
        }
        $tagSize = (int) Bytes::u32le($footer, 12);
        $count = (int) Bytes::u32le($footer, 16);
        $flags = (int) Bytes::u32le($footer, 20);
        $itemsAt = $end - $tagSize;
        $start = $itemsAt - (($flags & self::HAS_HEADER) !== 0 ? 32 : 0);
        if ($tagSize < 32 || $start < 0) {
            return 'its APEv2 tag says it is larger than the file';
        }
        $bytes = Streams::read($in, $itemsAt, $tagSize - 32);
        if ($bytes === null) {
            return 'its APEv2 tag could not be read';
        }
        $items = [];
        $at = 0;
        // The count is a bound rather than a promise, because some taggers count one item more than
        // they write, so the walk also ends where the items end, as players read such a tag.
        for ($i = 0; $i < $count && $at < strlen($bytes); $i++) {
            $length = Bytes::u32le($bytes, $at);
            $itemFlags = Bytes::u32le($bytes, $at + 4);
            $keyEnd = $at + 8 < strlen($bytes) ? strpos($bytes, "\x00", $at + 8) : false;
            if ($length === null || $itemFlags === null || $keyEnd === false || $keyEnd + 1 + $length > strlen($bytes)) {
                return 'an item of its APEv2 tag runs past the end of the tag';
            }
            $items[] = ['key' => substr($bytes, $at + 8, $keyEnd - $at - 8), 'flags' => $itemFlags, 'value' => substr($bytes, $keyEnd + 1, $length)];
            $at = $keyEnd + 1 + $length;
        }

        return ['start' => $start, 'end' => $end, 'items' => $items];
    }

    /**
     * The picture in a binary cover item, typed by its key, or null for any other item.
     *
     * @param array{key: string, flags: int, value: string} $item
     */
    private static function picture(array $item): ?EmbeddedPicture
    {
        if (($item['flags'] & self::TYPE_BITS) !== self::BINARY || stripos($item['key'], 'Cover Art (') !== 0) {
            return null;
        }
        $nameEnd = strpos($item['value'], "\x00");
        $bytes = $nameEnd === false ? $item['value'] : substr($item['value'], $nameEnd + 1);
        $type = match (strtolower($item['key'])) {
            strtolower(self::FRONT_COVER) => EmbeddedPicture::TYPE_FRONT_COVER,
            'cover art (back)' => 4,
            'cover art (other)' => EmbeddedPicture::TYPE_OTHER,
            default => 20,
        };

        return new EmbeddedPicture($type, EmbeddedPicture::mimeOf($bytes) ?? 'image/jpeg', $bytes);
    }
}
