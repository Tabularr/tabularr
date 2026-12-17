<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of an MP4 file, such as an M4A, M4B, or ALAC file, which are the items of the `ilst`
 * box in `moov/udta/meta`.
 *
 * A box is a 32-bit big-endian size, a four-letter type, and its content, with a 64-bit size after
 * the type when the 32-bit size is 1, and a size of 0 for a box that runs to the end of the file.
 * A free-form item is a `----` box holding a `mean` box, `com.apple.iTunes` for every tag this
 * reads, a `name` box with the field's name, and a `data` box with its value. A picture is a `data`
 * box of type 13, JPEG, or 14, PNG, in the `covr` item. MP4 gives a picture no type, so every
 * picture there is the cover.
 *
 * A write builds `moov` again with the edited `ilst`, making `udta`, `meta`, and `ilst` when the
 * file has none, and copies every other byte of the file as it was. A larger `moov` moves every
 * byte after it, so each chunk offset of the `stco` and `co64` tables that points past the old
 * `moov` moves by as much, which keeps the audio found where it now is. A fragmented MP4, whose
 * fragments name their own offsets, is not written.
 */
final class Mp4Container implements MusicTagContainer
{
    private const string ITUNES = 'com.apple.iTunes';

    /** The boxes whose content is more boxes, on the way to the tags and the chunk offset tables. */
    private const array CONTAINERS = ['moov', 'trak', 'mdia', 'minf', 'stbl', 'udta', 'ilst', 'edts', 'dinf'];

    private const int DATA_TEXT = 1;

    private const int DATA_JPEG = 13;

    private const int DATA_PNG = 14;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $moov = $this->moov($in, $size);
        if (is_string($moov)) {
            return $moov;
        }
        $fields = [];
        $pictures = [];
        $ilst = $this->find($moov['bytes'], ['udta', 'meta', 'ilst']) ?? self::box('ilst', '');
        foreach ($this->children($ilst, 8) as $item) {
            $content = substr($ilst, $item['at'] + $item['header'], $item['size'] - $item['header']);
            if ($item['type'] === '----') {
                $field = $this->freeform($content);
                if ($field !== null) {
                    $fields[] = [$field['name'], $field['value']];
                }
            } elseif ($item['type'] === 'covr') {
                $pictures = [...$pictures, ...$this->covers($content)];
            }
        }

        return new MusicTagContents($format, $fields, $pictures);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $moov = $this->moov($in, $size);
        if (is_string($moov)) {
            return $moov;
        }
        if ($moov['fragmented']) {
            return 'it is a fragmented MP4, which Tabularr cannot write tags in';
        }
        $old = $moov['bytes'];
        $children = $this->children($old, $moov['header']);
        $content = '';
        $hasUdta = false;
        foreach ($children as $child) {
            $box = substr($old, $child['at'], $child['size']);
            if ($child['type'] === 'udta' && !$hasUdta) {
                $box = $this->udta($box, $child['header'], $edit);
                $hasUdta = true;
            }
            $content .= $box;
        }
        if (!$hasUdta) {
            $content .= self::box('udta', $this->meta(null, 0, $edit));
        }
        $new = self::box('moov', $content);
        $delta = strlen($new) - strlen($old);
        $moovEnd = $moov['at'] + $moov['size'];
        $shifted = $delta === 0 ? $new : $this->shiftOffsets($new, 8, $moovEnd, $delta);
        if ($shifted === null) {
            return 'its chunk offsets would pass the 4 GB a 32-bit offset table holds';
        }
        if (!Streams::copy($in, $out, 0, $moov['at']) || !Streams::write($out, $shifted)) {
            return 'the new copy could not be written';
        }

        return Streams::copy($in, $out, $moovEnd, $size - $moovEnd) ? null : 'its audio could not be copied';
    }

    /**
     * The first and the last chunk offset of each offset table in the file, in the order of its
     * tracks, each with how many bytes lie from it to the end of the top-level box that holds it,
     * which is the most of the chunk a check may compare, or why they could not be read.
     *
     * @param resource $in
     * @return list<array{offset: int, room: int}>|string
     */
    public function edgeOffsets($in, int $size): array|string
    {
        $moov = $this->moov($in, $size);
        if (is_string($moov)) {
            return $moov;
        }
        $offsets = [];
        $this->collectEdges($moov['bytes'], 8, $offsets);
        $edges = [];
        foreach ($offsets as $offset) {
            $room = 0;
            foreach ($moov['top'] as [$start, $end]) {
                if ($offset >= $start && $offset < $end) {
                    $room = $end - $offset;
                }
            }
            $edges[] = ['offset' => $offset, 'room' => $room];
        }

        return $edges;
    }

    /** @param list<int> $offsets */
    private function collectEdges(string $box, int $start, array &$offsets): void
    {
        foreach ($this->children($box, $start) as $child) {
            if (in_array($child['type'], self::CONTAINERS, true)) {
                $this->collectEdges(substr($box, $child['at'], $child['size']), $child['header'], $offsets);
                continue;
            }
            if ($child['type'] !== 'stco' && $child['type'] !== 'co64') {
                continue;
            }
            $at = $child['at'] + $child['header'];
            $count = (int) Bytes::u32be($box, $at + 4);
            $width = $child['type'] === 'co64' ? 8 : 4;
            foreach ($count === 0 ? [] : array_unique([0, $count - 1]) as $index) {
                $place = $at + 8 + $index * $width;
                $offset = $width === 8 ? Bytes::u64be($box, $place) : Bytes::u32be($box, $place);
                if ($offset !== null) {
                    $offsets[] = $offset;
                }
            }
        }
    }

    /**
     * The `moov` box with where it starts, its size in the file, and the length of its header,
     * whether the file has fragments, and where each top-level box starts and ends, or why it could
     * not be read.
     *
     * @param resource $in
     * @return array{at: int, size: int, header: int, bytes: string, fragmented: bool, top: list<array{0: int, 1: int}>}|string
     */
    private function moov($in, int $size): array|string
    {
        $at = 0;
        $found = null;
        $fragmented = false;
        $top = [];
        while ($at + 8 <= $size) {
            $header = Streams::read($in, $at, min(16, $size - $at));
            if ($header === null) {
                return 'its boxes could not be read';
            }
            $box = self::header($header, 0, $size - $at);
            if ($box === null) {
                return 'its ' . preg_replace('/[^ -~]/', '?', substr($header, 4, 4)) . ' box runs past the end of the file';
            }
            if ($box['type'] === 'moov' && $found === null) {
                $found = ['at' => $at, 'size' => $box['size'], 'header' => $box['header']];
            }
            if ($box['type'] === 'moof') {
                $fragmented = true;
            }
            $top[] = [$at, $at + $box['size']];
            $at += $box['size'];
        }
        if ($found === null) {
            return 'it has no moov box';
        }
        $bytes = Streams::read($in, $found['at'], $found['size']);
        if ($bytes === null) {
            return 'its moov box could not be read';
        }
        if ($found['header'] !== 8) {
            // The box is written again with a 32-bit size, so its content is read after the long header.
            $bytes = substr($bytes, 0, 4) . 'moov' . substr($bytes, $found['header']);
            $bytes = pack('N', strlen($bytes)) . substr($bytes, 4);
        }

        return ['at' => $found['at'], 'size' => $found['size'], 'header' => 8, 'bytes' => $bytes, 'fragmented' => $fragmented, 'top' => $top];
    }

    /** The `udta` box with its `meta` box edited, or a new one made. */
    private function udta(string $box, int $header, MusicTagEdit $edit): string
    {
        $content = '';
        $hasMeta = false;
        foreach ($this->children($box, $header) as $child) {
            $bytes = substr($box, $child['at'], $child['size']);
            if ($child['type'] === 'meta' && !$hasMeta) {
                $bytes = $this->meta($bytes, $child['header'], $edit);
                $hasMeta = true;
            }
            $content .= $bytes;
        }
        if (!$hasMeta) {
            $content .= $this->meta(null, 0, $edit);
        }

        return self::box('udta', $content);
    }

    /**
     * The `meta` box with its `ilst` edited, or a new one with the iTunes handler. Apple's `meta`
     * is a full box, with four bytes of version and flags before its boxes, and QuickTime's is not,
     * which the type at the place of the first box's type tells apart.
     */
    private function meta(?string $box, int $header, MusicTagEdit $edit): string
    {
        if ($box === null) {
            $handler = self::box('hdlr', str_repeat("\x00", 8) . 'mdir' . 'appl' . str_repeat("\x00", 9));

            return self::box('meta', "\x00\x00\x00\x00" . $handler . $this->ilst(null, $edit));
        }
        $full = !ctype_alpha(substr($box, $header + 4, 4));
        $start = $header + ($full ? 4 : 0);
        $content = $full ? substr($box, $header, 4) : '';
        $hasIlst = false;
        foreach ($this->children($box, $start) as $child) {
            $bytes = substr($box, $child['at'], $child['size']);
            if ($child['type'] === 'ilst' && !$hasIlst) {
                $bytes = $this->ilst(substr($box, $child['at'] + $child['header'], $child['size'] - $child['header']), $edit);
                $hasIlst = true;
            }
            $content .= $bytes;
        }
        if (!$hasIlst) {
            $content .= $this->ilst(null, $edit);
        }

        return self::box('meta', $content);
    }

    /** The `ilst` box with the edit made to the items of its content. */
    private function ilst(?string $content, MusicTagEdit $edit): string
    {
        $items = '';
        $wrapped = $content === null ? '' : self::box('ilst', $content);
        foreach ($content === null ? [] : $this->children($wrapped, 8) as $item) {
            $bytes = substr($wrapped, $item['at'], $item['size']);
            $inner = substr($bytes, $item['header']);
            if ($item['type'] === '----') {
                $field = $this->freeform($inner);
                if ($field !== null && $field['mean'] === self::ITUNES && $edit->drops($field['name'])) {
                    continue;
                }
            }
            if ($item['type'] === 'covr' && $edit->cover !== null) {
                continue;
            }
            $items .= $bytes;
        }
        foreach ($edit->set as $name => $value) {
            $items .= self::box('----', self::box('mean', "\x00\x00\x00\x00" . self::ITUNES) . self::box('name', "\x00\x00\x00\x00" . $name) . self::data(self::DATA_TEXT, $value));
        }
        if ($edit->cover !== null) {
            $items .= self::box('covr', self::data($edit->cover->mime === 'image/png' ? self::DATA_PNG : self::DATA_JPEG, $edit->cover->bytes));
        }

        return self::box('ilst', $items);
    }

    /**
     * The mean, name, and text value of a free-form item, or null when it has none of them.
     *
     * @return array{mean: string, name: string, value: string}|null
     */
    private function freeform(string $content): ?array
    {
        $wrapped = self::box('----', $content);
        $mean = null;
        $name = null;
        $value = null;
        foreach ($this->children($wrapped, 8) as $child) {
            $body = substr($wrapped, $child['at'] + $child['header'], $child['size'] - $child['header']);
            match ($child['type']) {
                'mean' => $mean = substr($body, 4),
                'name' => $name = substr($body, 4),
                'data' => $value ??= substr($body, 8),
                default => null,
            };
        }

        return $mean === null || $name === null || $value === null ? null : ['mean' => $mean, 'name' => $name, 'value' => $value];
    }

    /** @return list<EmbeddedPicture> The pictures of a `covr` item's content. */
    private function covers(string $content): array
    {
        $wrapped = self::box('covr', $content);
        $pictures = [];
        foreach ($this->children($wrapped, 8) as $child) {
            if ($child['type'] !== 'data') {
                continue;
            }
            $body = substr($wrapped, $child['at'] + $child['header'], $child['size'] - $child['header']);
            $bytes = substr($body, 8);
            $mime = match ((int) Bytes::u32be($body, 0) & 0xFFFFFF) {
                self::DATA_PNG => 'image/png',
                self::DATA_JPEG => 'image/jpeg',
                default => EmbeddedPicture::mimeOf($bytes) ?? 'image/jpeg',
            };
            $pictures[] = new EmbeddedPicture(EmbeddedPicture::TYPE_FRONT_COVER, $mime, $bytes);
        }

        return $pictures;
    }

    /**
     * The content of the box found by following `$path` from the top of `moov`, or null.
     *
     * @param list<string> $path
     */
    private function find(string $moov, array $path): ?string
    {
        $box = $moov;
        $start = 8;
        foreach ($path as $type) {
            $next = null;
            foreach ($this->children($box, $start) as $child) {
                if ($child['type'] === $type) {
                    $next = $child;
                    break;
                }
            }
            if ($next === null) {
                return null;
            }
            $box = substr($box, $next['at'], $next['size']);
            $start = $next['header'];
            if ($type === 'meta') {
                $start += ctype_alpha(substr($box, $start + 4, 4)) ? 0 : 4;
            }
        }

        return $box;
    }

    /**
     * `$moov` with each chunk offset that points at or past `$after` moved by `$delta`, or null when
     * a 32-bit offset would no longer fit.
     */
    private function shiftOffsets(string $box, int $start, int $after, int $delta): ?string
    {
        foreach ($this->children($box, $start) as $child) {
            $at = $child['at'] + $child['header'];
            if (in_array($child['type'], self::CONTAINERS, true)) {
                $inner = $this->shiftOffsets(substr($box, $child['at'], $child['size']), $child['header'], $after, $delta);
                if ($inner === null) {
                    return null;
                }
                $box = substr_replace($box, $inner, $child['at'], $child['size']);
                continue;
            }
            if ($child['type'] !== 'stco' && $child['type'] !== 'co64') {
                continue;
            }
            $wide = $child['type'] === 'co64';
            $count = (int) Bytes::u32be($box, $at + 4);
            $width = $wide ? 8 : 4;
            for ($i = 0; $i < $count; $i++) {
                $place = $at + 8 + $i * $width;
                $offset = $wide ? Bytes::u64be($box, $place) : Bytes::u32be($box, $place);
                if ($offset === null || $offset < $after) {
                    continue;
                }
                $moved = $offset + $delta;
                if (!$wide && $moved > 0xFFFFFFFF) {
                    return null;
                }
                $box = substr_replace($box, $wide ? pack('J', $moved) : pack('N', $moved), $place, $width);
            }
        }

        return $box;
    }

    /**
     * The boxes inside a box, from `$start` to its end, each with where it starts, its size, and the
     * length of its header. A box that runs past its parent ends the list.
     *
     * @return list<array{type: string, at: int, size: int, header: int}>
     */
    private function children(string $box, int $start): array
    {
        $children = [];
        $at = $start;
        $end = strlen($box);
        while ($at + 8 <= $end) {
            $child = self::header($box, $at, $end - $at);
            if ($child === null) {
                break;
            }
            $children[] = ['type' => $child['type'], 'at' => $at, 'size' => $child['size'], 'header' => $child['header']];
            $at += $child['size'];
        }

        return $children;
    }

    /**
     * The type, size, and header length of the box at `$at`, or null when it runs past `$room`.
     *
     * @return array{type: string, size: int, header: int}|null
     */
    private static function header(string $bytes, int $at, int $room): ?array
    {
        $size = Bytes::u32be($bytes, $at);
        $type = substr($bytes, $at + 4, 4);
        if ($size === null || strlen($type) !== 4) {
            return null;
        }
        $header = 8;
        if ($size === 1) {
            $size = Bytes::u64be($bytes, $at + 8);
            $header = 16;
        } elseif ($size === 0) {
            $size = $room;
        }
        if ($size === null || $size < $header || $size > $room) {
            return null;
        }

        return ['type' => $type, 'size' => $size, 'header' => $header];
    }

    private static function box(string $type, string $content): string
    {
        return pack('N', 8 + strlen($content)) . $type . $content;
    }

    private static function data(int $type, string $value): string
    {
        return self::box('data', pack('N', $type) . "\x00\x00\x00\x00" . $value);
    }
}
