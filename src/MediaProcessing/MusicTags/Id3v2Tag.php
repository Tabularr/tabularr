<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * An ID3v2 tag of version 2.2, 2.3, or 2.4, as an MP3 file keeps it at its start and a WAV or AIFF
 * file keeps it in a chunk of its own.
 *
 * The tag is a ten-byte header with its version, its flags, and a synchsafe size, and then frames,
 * each an identifier, a size, and in versions 2.3 and 2.4 two flag bytes. Version 2.2 names its
 * frames with three letters and gives no flags. A tag marked unsynchronised in version 2.2 or 2.3
 * has a zero byte after every 0xFF that could read as an MPEG sync, which {@see parse()} takes out.
 *
 * Only the free-form text frames (TXXX, or TXX in 2.2) and the pictures (APIC, or PIC in 2.2) are
 * read. {@see edited()} keeps every other frame byte for byte, with its own flags, and writes the
 * tag in its own version without unsynchronisation, without the extended header, whose checksum
 * would no longer fit, and without a footer, which only a tag at the end of a file needs. A new
 * tag is version 2.3, which every player that reads ID3v2 reads.
 */
final readonly class Id3v2Tag
{
    private const int UNSYNCHRONISED = 0x80;

    private const int EXTENDED_HEADER = 0x40;

    /** The ISO-8859-1 text encoding. */
    private const int LATIN1 = 0;

    /**
     * @param int $version The major version, 2, 3, or 4.
     * @param list<array{id: string, body: string, flags: string}> $frames Each frame as stored.
     */
    private function __construct(
        public int $version,
        public array $frames,
        public int $padding,
    ) {}

    /** A tag with no frames, for a file that has none yet. */
    public static function empty(): self
    {
        return new self(3, [], 1024);
    }

    /**
     * The tag that `$bytes` holds, header first, or why it could not be read.
     */
    public static function parse(string $bytes): self|string
    {
        if (strlen($bytes) < 10 || !str_starts_with($bytes, 'ID3')) {
            return 'its ID3v2 tag has no header';
        }
        $version = ord($bytes[3]);
        if ($version < 2 || $version > 4) {
            return 'its ID3v2 tag is of version 2.' . $version . ', which Tabularr does not know';
        }
        $flags = ord($bytes[5]);
        $size = Bytes::synchsafe($bytes, 6);
        if ($size === null || strlen($bytes) < 10 + $size) {
            return 'its ID3v2 tag runs past the end of the file';
        }
        $body = substr($bytes, 10, $size);
        if (($flags & self::UNSYNCHRONISED) !== 0 && $version < 4) {
            $body = str_replace("\xFF\x00", "\xFF", $body);
        }
        $at = 0;
        if (($flags & self::EXTENDED_HEADER) !== 0 && $version > 2) {
            $extended = $version === 4 ? Bytes::synchsafe($body, 0) : Bytes::u32be($body, 0);
            if ($extended === null) {
                return 'its ID3v2 extended header is damaged';
            }
            $at = $version === 4 ? $extended : 4 + $extended;
        }
        $idLength = $version === 2 ? 3 : 4;
        $headerLength = $version === 2 ? 6 : 10;
        $frames = [];
        while ($at + $headerLength <= strlen($body) && $body[$at] !== "\x00") {
            $id = substr($body, $at, $idLength);
            $frameSize = match ($version) {
                2 => Bytes::u24be($body, $at + 3),
                3 => Bytes::u32be($body, $at + 4),
                default => Bytes::synchsafe($body, $at + 4),
            };
            if ($frameSize === null || $at + $headerLength + $frameSize > strlen($body) || preg_match('/^[A-Z0-9]+$/', $id) !== 1) {
                return 'its ID3v2 frame ' . preg_replace('/[^ -~]/', '?', $id) . ' runs past the end of the tag';
            }
            $frames[] = [
                'id' => $id,
                'body' => substr($body, $at + $headerLength, $frameSize),
                'flags' => $version === 2 ? '' : substr($body, $at + 8, 2),
            ];
            $at += $headerLength + $frameSize;
        }

        return new self($version, $frames, max(0, strlen($body) - $at));
    }

    /** @return list<array{0: string, 1: string}> The description and value of each free-form text frame. */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->frames as $frame) {
            $text = $frame['id'] === $this->textId() && $this->readable($frame['flags']) ? self::textFrame($frame['body']) : null;
            if ($text !== null) {
                $fields[] = $text;
            }
        }

        return $fields;
    }

    /** @return list<EmbeddedPicture> */
    public function pictures(): array
    {
        $pictures = [];
        foreach ($this->frames as $frame) {
            $picture = $frame['id'] === $this->pictureId() && $this->readable($frame['flags']) ? $this->pictureFrame($frame['body']) : null;
            if ($picture !== null) {
                $pictures[] = $picture;
            }
        }

        return $pictures;
    }

    /** The tag with the edit made, in the same version. */
    public function edited(MusicTagEdit $edit): self
    {
        $frames = [];
        foreach ($this->frames as $frame) {
            if ($frame['id'] === $this->textId() && $this->readable($frame['flags'])) {
                $text = self::textFrame($frame['body']);
                if ($text !== null && $edit->drops($text[0])) {
                    continue;
                }
            }
            if ($frame['id'] === $this->pictureId() && $this->readable($frame['flags'])) {
                $picture = $this->pictureFrame($frame['body']);
                if ($picture !== null && $edit->dropsPicture($picture)) {
                    continue;
                }
            }
            $frames[] = $frame;
        }
        $noFlags = $this->version === 2 ? '' : "\x00\x00";
        foreach ($edit->set as $name => $value) {
            $frames[] = ['id' => $this->textId(), 'body' => chr(self::LATIN1) . self::latin1((string) $name) . "\x00" . self::latin1($value), 'flags' => $noFlags];
        }
        if ($edit->cover !== null) {
            $frames[] = ['id' => $this->pictureId(), 'body' => $this->pictureBody($edit->cover), 'flags' => $noFlags];
        }

        return new self($this->version, $frames, $this->padding);
    }

    /** The tag as it is written, header first, with its padding. */
    public function bytes(): string
    {
        $body = '';
        foreach ($this->frames as $frame) {
            $size = strlen($frame['body']);
            $body .= match ($this->version) {
                2 => $frame['id'] . Bytes::toU24be($size),
                3 => $frame['id'] . pack('N', $size) . $frame['flags'],
                default => $frame['id'] . Bytes::toSynchsafe($size) . $frame['flags'],
            } . $frame['body'];
        }
        $body .= str_repeat("\x00", $this->padding);

        return 'ID3' . chr($this->version & 0xFF) . "\x00\x00" . Bytes::toSynchsafe(strlen($body)) . $body;
    }

    /** Whether the tag fits the 256 MB an ID3v2 size can say. */
    public function fits(): bool
    {
        $total = $this->padding;
        foreach ($this->frames as $frame) {
            $total += 10 + strlen($frame['body']);
        }

        return $total < 0x0FFFFFFF;
    }

    private function textId(): string
    {
        return $this->version === 2 ? 'TXX' : 'TXXX';
    }

    private function pictureId(): string
    {
        return $this->version === 2 ? 'PIC' : 'APIC';
    }

    /**
     * Whether a frame's bytes are its content: not compressed, not encrypted, not grouped, and in
     * version 2.4 not unsynchronised and without a data length in front. A frame that is any of those
     * stays as it is, because its content cannot be read without undoing that first.
     */
    private function readable(string $flags): bool
    {
        if ($flags === '') {
            return true;
        }
        $format = ord($flags[1]);

        return $this->version === 3 ? ($format & 0xE0) === 0 : ($format & 0x4F) === 0;
    }

    /**
     * The description and value of a free-form text frame, or null when they cannot be read. The
     * frame's first byte names its encoding: ISO-8859-1, UTF-16 with a byte order mark, UTF-16BE, or
     * UTF-8, and the description ends with one zero, or two in UTF-16.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function textFrame(string $body): ?array
    {
        if ($body === '') {
            return null;
        }
        $encoding = ord($body[0]);
        $parts = self::splitTerminated(substr($body, 1), $encoding);
        if ($parts === null) {
            return null;
        }

        return [self::toUtf8($parts[0], $encoding), rtrim(self::toUtf8($parts[1], $encoding), "\x00")];
    }

    /** The picture in an APIC frame, or in a PIC frame of version 2.2, or null. */
    private function pictureFrame(string $body): ?EmbeddedPicture
    {
        if (strlen($body) < 4) {
            return null;
        }
        $encoding = ord($body[0]);
        if ($this->version === 2) {
            $mime = match (strtoupper(substr($body, 1, 3))) {
                'JPG' => 'image/jpeg',
                'PNG' => 'image/png',
                default => 'image/' . strtolower(substr($body, 1, 3)),
            };
            $at = 4;
        } else {
            $end = strpos($body, "\x00", 1);
            if ($end === false) {
                return null;
            }
            $mime = substr($body, 1, $end - 1);
            $at = $end + 1;
        }
        if ($at >= strlen($body)) {
            return null;
        }
        $type = ord($body[$at]);
        $parts = self::splitTerminated(substr($body, $at + 1), $encoding);
        if ($parts === null) {
            return null;
        }

        return new EmbeddedPicture($type, $mime, $parts[1], self::toUtf8($parts[0], $encoding));
    }

    /** The bytes of a picture frame for the cover, with an empty description. */
    private function pictureBody(EmbeddedPicture $picture): string
    {
        $format = $this->version === 2
            ? ($picture->mime === 'image/png' ? 'PNG' : 'JPG')
            : $picture->mime . "\x00";

        return chr(self::LATIN1) . $format . chr($picture->type & 0xFF) . "\x00" . $picture->bytes;
    }

    /**
     * The bytes before the terminator that ends a string in this encoding, and the bytes after it.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function splitTerminated(string $bytes, int $encoding): ?array
    {
        if ($encoding === 1 || $encoding === 2) {
            for ($i = 0; $i + 1 < strlen($bytes); $i += 2) {
                if ($bytes[$i] === "\x00" && $bytes[$i + 1] === "\x00") {
                    return [substr($bytes, 0, $i), substr($bytes, $i + 2)];
                }
            }

            return null;
        }
        $end = strpos($bytes, "\x00");

        return $end === false ? null : [substr($bytes, 0, $end), substr($bytes, $end + 1)];
    }

    private static function toUtf8(string $bytes, int $encoding): string
    {
        $converted = match ($encoding) {
            0 => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'),
            1 => mb_convert_encoding($bytes, 'UTF-8', 'UTF-16'),
            2 => mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'),
            default => $bytes,
        };

        return $converted;
    }

    /** A name or value of the ReplayGain fields, which are ASCII, as ISO-8859-1 bytes. */
    private static function latin1(string $text): string
    {
        return mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    }
}
