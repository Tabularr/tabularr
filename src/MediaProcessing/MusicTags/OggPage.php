<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * One Ogg page: the `OggS` capture pattern, the version, the header type, whose bits mark a page
 * that continues a packet, the first page, and the last page of a stream, the granule position,
 * the stream's serial number, the page's sequence number, its checksum, and the segment table,
 * whose lacing values give the lengths of the packets' pieces. A lacing value below 255 ends a
 * packet.
 *
 * The checksum is the CRC-32 with the polynomial 0x04C11DB7, no reflection, a start value of 0,
 * and nothing added at the end, over the page with its checksum field set to zero, which
 * {@see OggCrc} works out.
 */
final readonly class OggPage
{
    public const int CONTINUED = 0x01;

    public const int FIRST = 0x02;

    /** The granule position of a page on which no packet ends. */
    public const string NO_GRANULE = "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF";

    /** The most lacing values a page holds. */
    private const int MAX_SEGMENTS = 255;

    /**
     * @param list<int> $lacing
     */
    public function __construct(
        public int $headerType,
        public string $granule,
        public int $serial,
        public int $sequence,
        public array $lacing,
        public string $body,
    ) {}

    /**
     * The page that starts at `$offset`, with its length in the file, or null at the end of the file
     * or where no page starts.
     *
     * @param resource $in
     * @return array{0: self, 1: int}|null
     */
    public static function readAt($in, int $offset): ?array
    {
        $header = Streams::read($in, $offset, 27);
        if ($header === null || !str_starts_with($header, 'OggS')) {
            return null;
        }
        $count = ord($header[26]);
        $table = Streams::read($in, $offset + 27, $count);
        if ($table === null) {
            return null;
        }
        $lacing = [];
        foreach (unpack('C*', $table) ?: [] as $value) {
            $lacing[] = is_int($value) ? $value : 0;
        }
        $bodyLength = array_sum($lacing);
        $body = Streams::read($in, $offset + 27 + $count, $bodyLength);
        if ($body === null) {
            return null;
        }
        $page = new self(
            ord($header[5]),
            substr($header, 6, 8),
            (int) Bytes::u32le($header, 14),
            (int) Bytes::u32le($header, 18),
            $lacing,
            $body,
        );

        return [$page, 27 + $count + $bodyLength];
    }

    /** The page as it is written, with its checksum. */
    public function bytes(): string
    {
        $page = 'OggS' . "\x00" . chr($this->headerType & 0xFF) . $this->granule
            . pack('V', $this->serial) . pack('V', $this->sequence) . "\x00\x00\x00\x00"
            . chr(count($this->lacing) & 0xFF) . pack('C*', ...$this->lacing) . $this->body;

        return substr_replace($page, pack('V', self::checksum($page)), 22, 4);
    }

    /** The same page under another sequence number. */
    public function renumbered(int $sequence): self
    {
        return new self($this->headerType, $this->granule, $this->serial, $sequence, $this->lacing, $this->body);
    }

    /** Whether the last packet that starts on this page also ends on it. */
    public function endsAPacket(): bool
    {
        return $this->lacing !== [] && $this->lacing[count($this->lacing) - 1] < 255;
    }

    /**
     * The pages that hold `$packets` in order, numbered from `$sequence`. A page on which a packet
     * ends takes the granule position 0, as every header page has, and one on which none ends takes
     * {@see NO_GRANULE}. A page that starts inside a packet is marked as continuing it.
     *
     * @param list<string> $packets
     * @return list<self>
     */
    public static function paginate(array $packets, int $serial, int $sequence): array
    {
        $pieces = [];
        foreach ($packets as $packet) {
            $length = strlen($packet);
            $at = 0;
            do {
                $piece = min(255, $length - $at);
                $pieces[] = ['length' => $piece, 'bytes' => substr($packet, $at, $piece), 'continues' => $at > 0];
                $at += $piece;
            } while ($piece === 255);
        }
        $pages = [];
        foreach (array_chunk($pieces, self::MAX_SEGMENTS) as $chunk) {
            $lacing = array_column($chunk, 'length');
            $ends = array_filter($lacing, static fn(int $length): bool => $length < 255) !== [];
            $pages[] = new self(
                $chunk[0]['continues'] ? self::CONTINUED : 0,
                $ends ? "\x00\x00\x00\x00\x00\x00\x00\x00" : self::NO_GRANULE,
                $serial,
                $sequence++,
                $lacing,
                implode('', array_column($chunk, 'bytes')),
            );
        }

        return $pages;
    }

    /** The Ogg checksum of a page whose checksum field holds zeros. */
    public static function checksum(string $page): int
    {
        return OggCrc::of($page);
    }
}
