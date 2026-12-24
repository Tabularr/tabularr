<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Utils\Cast;
use App\MediaProcessing\MusicTags\Bytes;

/**
 * The index of a MOV, its `moov` box, read and written again with what FFmpeg's MOV writer leaves out.
 *
 * A box is a 32-bit size, a four-letter type, and its content, with a 64-bit size after the type when
 * the 32-bit size is 1, and a size of 0 for a box that runs to the end of its parent. A track, `trak`,
 * says in `stsd` how its samples are to be read. A video's entry there holds its fixed fields and then
 * boxes of its own, of which `dvcC`, `dvvC`, or `dvwC` is the Dolby Vision record.
 *
 * `stco` and `co64` hold where in the file each chunk of samples starts. An index that grows moves all
 * that stands after it, so each chunk after it moves by as much, and a table of 32-bit places becomes
 * one of 64-bit places when one of them would no longer fit.
 */
final class MovIndexBytes
{
    public const array RECORDS = ['dvcC', 'dvvC', 'dvwC'];

    /** The boxes whose content is more boxes, on the way to the sample descriptions and the chunk tables. */
    private const array HOLDS_BOXES = ['moov', 'trak', 'mdia', 'minf', 'stbl'];

    /** The boxes of `minf` that say what kind of track it is, one for each kind. */
    private const array MEDIA_HEADERS = ['vmhd', 'smhd', 'gmhd', 'nmhd', 'sthd', 'hmhd'];

    /** The boxes that say how a video is decoded, after which its Dolby Vision record goes. */
    private const array DECODERS = ['hvcC', 'avcC', 'av1C'];

    /** The header and the fixed fields of a video's sample description, before the boxes in it. */
    private const int VIDEO_FIELDS = 86;

    /** The chunk places worked on at once, so a long file's table is never held as a list of numbers whole. */
    private const int PLACES_AT_ONCE = 8192;

    /** The last place in a file a table of 32-bit places can hold. */
    private const int LAST_NARROW_PLACE = 0xFFFFFFFF;

    private int $by = 0;

    private bool $wide = false;

    private int $lastPlace = 0;

    /**
     * @param string $moov the whole box
     * @param int $end where the box ends in its file
     * @param array<int, MovTrackEdit> $edits by the number of the track
     * @param list<string> $texts text boxes to put after the movie's own in `udta`
     */
    private function __construct(
        private readonly string $moov,
        private readonly int $end,
        private readonly array $edits,
        private readonly array $texts,
    ) {}

    /**
     * The tracks of an index, in its order.
     *
     * @return list<MovTrack>
     */
    public static function tracks(string $moov): array
    {
        $tracks = [];
        foreach (self::boxes($moov, 0, strlen($moov)) as $index) {
            foreach (self::inside($moov, $index) as $trak) {
                if ($trak['type'] === 'trak') {
                    $tracks[] = self::track($moov, $trak);
                }
            }
        }

        return $tracks;
    }

    /**
     * The index with the edits made, for a file whose bytes after `$end` move by as much as it grows.
     *
     * @param array<int, MovTrackEdit> $edits
     * @param list<string> $texts
     */
    public static function edited(string $moov, int $end, array $edits, array $texts): string
    {
        $index = new self($moov, $end, $edits, $texts);
        $index->by = strlen($index->written()) - strlen($moov);
        if ($index->lastPlace + $index->by > self::LAST_NARROW_PLACE) {
            $index->wide = true;
            $index->by = strlen($index->written()) - strlen($moov);
        }

        return $index->written();
    }

    /**
     * The boxes in a stretch of bytes. One that runs past the stretch ends the list, as the four zero
     * bytes do that QuickTime can put after the last box.
     *
     * @return list<array{type: string, at: int, size: int, header: int}>
     */
    public static function boxes(string $bytes, int $from, int $to): array
    {
        $boxes = [];
        while ($from + 8 <= $to) {
            $size = self::sizeOf(substr($bytes, $from, 16), $to - $from);
            if ($size === 0) {
                break;
            }
            $boxes[] = ['type' => substr($bytes, $from + 4, 4), 'at' => $from, 'size' => $size, 'header' => Bytes::u32be($bytes, $from) === 1 ? 16 : 8];
            $from += $size;
        }

        return $boxes;
    }

    /** The size of the box whose first 16 bytes are `$head`, or 0 when it does not fit in the `$room` it has. */
    public static function sizeOf(string $head, int $room): int
    {
        $size = (int) Bytes::u32be($head);
        $header = $size === 1 ? 16 : 8;
        $size = match ($size) {
            0 => $room,
            1 => (int) Bytes::u64be($head, 8),
            default => $size,
        };

        return $size < $header || $size > $room ? 0 : $size;
    }

    /** A box with its size, which is written in 64 bits where `$header` is 16. */
    public static function box(string $type, string $content, int $header = 8): string
    {
        return $header === 16
            ? pack('N', 1) . $type . pack('J', 16 + strlen($content)) . $content
            : pack('N', 8 + strlen($content)) . $type . $content;
    }

    /** @param array{type: string, at: int, size: int, header: int} $trak */
    private static function track(string $moov, array $trak): MovTrack
    {
        $handler = '';
        $media = '';
        $descriptions = '';
        $references = [];
        foreach (self::inside($moov, $trak) as $box) {
            if ($box['type'] === 'tref') {
                foreach (self::inside($moov, $box) as $kind) {
                    $references[$kind['type']] = array_values(array_map(static fn(mixed $number): int => Cast::toInt($number), unpack('N*', self::content($moov, $kind)) ?: []));
                }
            }
            foreach ($box['type'] === 'mdia' ? self::inside($moov, $box) : [] as $part) {
                if ($part['type'] === 'hdlr') {
                    $handler = substr($moov, $part['at'], $part['size']);
                }
                foreach ($part['type'] === 'minf' ? self::inside($moov, $part) : [] as $piece) {
                    if (in_array($piece['type'], self::MEDIA_HEADERS, true)) {
                        $media = substr($moov, $piece['at'], $piece['size']);
                    }
                    foreach ($piece['type'] === 'stbl' ? self::inside($moov, $piece) : [] as $table) {
                        if ($table['type'] === 'stsd') {
                            $descriptions = substr($moov, $table['at'], $table['size']);
                        }
                    }
                }
            }
        }
        $entry = self::boxes($descriptions, 16, strlen($descriptions))[0] ?? null;
        $record = null;
        foreach ($entry !== null && self::isVideo($handler) ? self::boxes($descriptions, $entry['at'] + self::VIDEO_FIELDS, $entry['at'] + $entry['size']) : [] as $box) {
            if (in_array($box['type'], self::RECORDS, true)) {
                $record = substr($descriptions, $box['at'], $box['size']);
            }
        }

        return new MovTrack(self::number($moov, $trak), $entry['type'] ?? '', $record, $handler, $media, $descriptions, $references);
    }

    /** @param array{type: string, at: int, size: int, header: int} $trak */
    private static function number(string $moov, array $trak): int
    {
        foreach (self::inside($moov, $trak) as $box) {
            if ($box['type'] === 'tkhd') {
                $at = $box['at'] + $box['header'];

                // Version 1 writes the two times before the number in 64 bits.
                return (int) Bytes::u32be($moov, $at + (($moov[$at] ?? '') === "\x01" ? 20 : 12));
            }
        }

        return 0;
    }

    private static function isVideo(string $handler): bool
    {
        return substr($handler, 16, 4) === 'vide';
    }

    private function written(): string
    {
        $this->lastPlace = 0;

        return $this->rebuilt(0, strlen($this->moov), '', null);
    }

    /** The boxes from `$from` to `$to`, which stand in `$parent`, with the edits made. */
    private function rebuilt(int $from, int $to, string $parent, ?MovTrackEdit $edit): string
    {
        $written = '';
        $end = $from;
        $texts = $parent === 'moov' ? implode('', $this->texts) : '';
        foreach (self::boxes($this->moov, $from, $to) as $box) {
            $within = [$box['at'] + $box['header'], $box['at'] + $box['size']];
            $end = $within[1];
            $written .= match (true) {
                $box['type'] === 'trak' => self::box('trak', $this->rebuilt($within[0], $within[1], 'trak', $this->edits[self::number($this->moov, $box)] ?? null), $box['header']),
                $box['type'] === 'mdia' => self::references($edit) . self::box('mdia', $this->rebuilt($within[0], $within[1], 'mdia', $edit), $box['header']),
                $box['type'] === 'minf' => self::box('minf', ($edit->description->media ?? '') . $this->rebuilt($within[0], $within[1], 'minf', $edit), $box['header']),
                in_array($box['type'], self::HOLDS_BOXES, true) => self::box($box['type'], $this->rebuilt($within[0], $within[1], $box['type'], $edit), $box['header']),
                $box['type'] === 'hdlr' && $parent === 'mdia' && $edit?->description !== null => $edit->description->handler,
                $box['type'] === 'stsd' && $edit !== null => $this->described($box, $edit),
                $box['type'] === 'stco' || $box['type'] === 'co64' => $this->placed($box),
                $box['type'] === 'udta' && $texts !== '' => self::box('udta', $this->withTexts($box, $texts), $box['header']),
                default => substr($this->moov, $box['at'], $box['size']),
            };
            $texts = $box['type'] === 'udta' ? '' : $texts;
        }

        return $written . ($texts === '' ? '' : self::box('udta', $texts)) . substr($this->moov, $end, $to - $end);
    }

    /**
     * The content of `udta` with the texts after its boxes, so that the date a camera wrote there is read
     * before the date among the texts, and before the four zero bytes that can end it.
     *
     * @param array{type: string, at: int, size: int, header: int} $udta
     */
    private function withTexts(array $udta, string $texts): string
    {
        $from = $udta['at'] + $udta['header'];
        $last = array_last(self::inside($this->moov, $udta));
        $end = $last === null ? $from : $last['at'] + $last['size'];

        return substr($this->moov, $from, $end - $from) . $texts . substr($this->moov, $end, $udta['at'] + $udta['size'] - $end);
    }

    private static function references(?MovTrackEdit $edit): string
    {
        $kinds = '';
        foreach ($edit->references ?? [] as $kind => $numbers) {
            $kinds .= self::box($kind, pack('N*', ...$numbers));
        }

        return $kinds === '' ? '' : self::box('tref', $kinds);
    }

    /** @param array{type: string, at: int, size: int, header: int} $stsd */
    private function described(array $stsd, MovTrackEdit $edit): string
    {
        $whole = $edit->descriptions ?? $edit->description?->descriptions;
        if ($whole !== null) {
            return $whole;
        }
        $at = $stsd['at'] + $stsd['header'] + 8;
        $entries = substr($this->moov, $at - 8, 8);
        $end = $at;
        foreach (self::boxes($this->moov, $at, $stsd['at'] + $stsd['size']) as $entry) {
            $end = $entry['at'] + $entry['size'];
            $entries .= self::box($edit->entry ?? $entry['type'], substr($this->moov, $entry['at'] + 8, self::VIDEO_FIELDS - 8) . $this->withRecord($entry, $edit->record));
        }

        return self::box('stsd', $entries . substr($this->moov, $end, $stsd['at'] + $stsd['size'] - $end), $stsd['header']);
    }

    /**
     * The boxes of a video's sample description with the record after the one that says how it is decoded.
     *
     * @param array{type: string, at: int, size: int, header: int} $entry
     */
    private function withRecord(array $entry, ?string $record): string
    {
        $from = $entry['at'] + self::VIDEO_FIELDS;
        $to = $entry['at'] + $entry['size'];
        $after = $from;
        foreach (self::boxes($this->moov, $from, $to) as $box) {
            if (in_array($box['type'], self::DECODERS, true)) {
                $after = $box['at'] + $box['size'];
            }
        }

        return substr($this->moov, $from, $after - $from) . $record . substr($this->moov, $after, $to - $after);
    }

    /**
     * A table of chunk places with each that stands after the index moved.
     *
     * @param array{type: string, at: int, size: int, header: int} $table
     */
    private function placed(array $table): string
    {
        $wide = $table['type'] === 'co64';
        $at = $table['at'] + $table['header'] + 8;
        $count = intdiv($table['at'] + $table['size'] - $at, $wide ? 8 : 4);
        $written = '';
        for ($done = 0; $done < $count; $done += self::PLACES_AT_ONCE) {
            $places = unpack($wide ? 'J*' : 'N*', substr($this->moov, $at + $done * ($wide ? 8 : 4), min(self::PLACES_AT_ONCE, $count - $done) * ($wide ? 8 : 4))) ?: [];
            foreach ($places as $number => $place) {
                $place = is_int($place) ? $place : 0;
                if ($place >= $this->end) {
                    $places[$number] = $place + $this->by;
                    $this->lastPlace = max($this->lastPlace, $wide ? 0 : $place);
                }
            }
            $written .= pack($wide || $this->wide ? 'J*' : 'N*', ...array_values($places));
        }

        return self::box($wide || $this->wide ? 'co64' : 'stco', substr($this->moov, $at - 8, 8) . $written, $table['header']);
    }

    /**
     * @param array{type: string, at: int, size: int, header: int} $box
     * @return list<array{type: string, at: int, size: int, header: int}>
     */
    private static function inside(string $bytes, array $box): array
    {
        return self::boxes($bytes, $box['at'] + $box['header'], $box['at'] + $box['size']);
    }

    /** @param array{type: string, at: int, size: int, header: int} $box */
    private static function content(string $bytes, array $box): string
    {
        return substr($bytes, $box['at'] + $box['header'], $box['size'] - $box['header']);
    }
}
