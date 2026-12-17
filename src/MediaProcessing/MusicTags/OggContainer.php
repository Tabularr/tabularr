<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of an Ogg Vorbis, Opus, Ogg FLAC, or Speex file, which are the Vorbis comment packet
 * among the header packets at the start of the first stream.
 *
 * Vorbis has three header packets and keeps its comment in the second after `\x03vorbis`, Opus has
 * two and keeps it after `OpusTags`, and Speex has two and as many more as its first packet names.
 * Ogg FLAC gives each FLAC metadata block a packet, the comment first, and marks the last one as
 * FLAC does. Each format starts its first audio packet on a fresh page.
 *
 * A write keeps the first page, which holds only the first header packet, lays the other header
 * packets out on new pages, and copies the rest of the file. When the header takes a different
 * number of pages than before, every later page of the stream takes its sequence number that many
 * places on and a new checksum, and pages of any other stream in the file are copied as they were.
 */
final class OggContainer implements MusicTagContainer
{
    /** The FLAC metadata block types Ogg FLAC keeps in its header packets. */
    private const int FLAC_COMMENT = 4;

    private const int FLAC_PICTURE = 6;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $header = $this->header($in, $format);
        if (is_string($header)) {
            return $header;
        }
        if ($format === MusicTagFormat::OggFlac) {
            $fields = [];
            $pictures = [];
            foreach (array_slice($header['packets'], 1) as $packet) {
                $type = ord($packet[0] ?? "\x00") & 0x7F;
                if ($type === self::FLAC_COMMENT) {
                    $comment = VorbisComment::parse(substr($packet, 4));
                    $fields = [...$fields, ...($comment?->fields() ?? [])];
                    $pictures = [...$pictures, ...($comment?->pictures() ?? [])];
                } elseif ($type === self::FLAC_PICTURE) {
                    $picture = FlacPicture::parse(substr($packet, 4));
                    if ($picture !== null) {
                        $pictures[] = $picture;
                    }
                }
            }

            return new MusicTagContents($format, $fields, $pictures);
        }
        $comment = VorbisComment::parse(substr($header['packets'][1], self::commentPrefixLength($format)));
        if ($comment === null) {
            return 'its comment packet is damaged';
        }

        return new MusicTagContents($format, $comment->fields(), $comment->pictures());
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $header = $this->header($in, $format);
        if (is_string($header)) {
            return $header;
        }
        $packets = $format === MusicTagFormat::OggFlac ? $this->flacPackets($header['packets'], $edit) : $this->commentPackets($header['packets'], $format, $edit);
        if (is_string($packets)) {
            return $packets;
        }
        $first = $header['firstPage'];
        if ($packets[0] !== $header['packets'][0]) {
            $first = new OggPage($first->headerType, $first->granule, $first->serial, $first->sequence, OggPage::paginate([$packets[0]], 0, 0)[0]->lacing, $packets[0]);
        }
        $pages = OggPage::paginate(array_slice($packets, 1), $first->serial, $first->sequence + 1);
        $leftover = $header['leftover'];
        if ($leftover !== null) {
            $pages[] = $leftover->renumbered($first->sequence + 1 + count($pages));
        }
        $shift = 1 + count($pages) - $header['pages'];
        if (!Streams::write($out, $first->bytes())) {
            return 'the new copy could not be written';
        }
        foreach ($pages as $page) {
            if (!Streams::write($out, $page->bytes())) {
                return 'the new copy could not be written';
            }
        }
        if ($shift === 0) {
            return Streams::copy($in, $out, $header['audioAt'], $size - $header['audioAt']) ? null : 'its audio could not be copied';
        }
        $at = $header['audioAt'];
        while ($at < $size) {
            $read = OggPage::readAt($in, $at);
            if ($read === null) {
                // Bytes after the last page that are no page, which some taggers leave, are kept.
                return Streams::copy($in, $out, $at, $size - $at) ? null : 'its audio could not be copied';
            }
            [$page, $length] = $read;
            $bytes = $page->serial === $first->serial ? $page->renumbered($page->sequence + $shift)->bytes() : Streams::read($in, $at, $length);
            if ($bytes === null || !Streams::write($out, $bytes)) {
                return 'its audio could not be copied';
            }
            $at += $length;
        }

        return null;
    }

    /**
     * The first page, the header packets of the first stream, how many pages hold them, where the
     * first page after them starts, and the audio that shares the last header page, or why they
     * could not be read.
     *
     * The formats start the first audio packet on a fresh page, but some taggers put it on the
     * last header page, so the segments after the last header packet are kept as a page of their
     * own, with that page's granule position, which belongs to the audio packet that ends on it.
     *
     * @param resource $in
     * @return array{firstPage: OggPage, packets: list<string>, pages: int, audioAt: int, leftover: ?OggPage}|string
     */
    private function header($in, MusicTagFormat $format): array|string
    {
        $at = 0;
        $packets = [];
        $partial = '';
        $pages = 0;
        $firstPage = null;
        $wanted = null;
        $leftover = null;
        while ($wanted === null || count($packets) < $wanted) {
            $read = OggPage::readAt($in, $at);
            if ($read === null) {
                return 'its header pages are damaged or end before the audio';
            }
            [$page, $length] = $read;
            $firstPage ??= $page;
            if ($page->serial !== $firstPage->serial) {
                return 'it holds more than one stream at its start';
            }
            $pages++;
            $at += $length;
            $offset = 0;
            foreach ($page->lacing as $index => $piece) {
                if ($wanted === PHP_INT_MAX && $partial === '' && self::startsAFlacFrame(substr($page->body, $offset, 2))) {
                    // An Ogg FLAC stream that neither counts its header packets nor marks the last
                    // one ends its header where the first audio frame starts.
                    $wanted = count($packets);
                }
                if ($wanted !== null && count($packets) >= $wanted) {
                    $leftover = new OggPage(
                        $page->headerType & ~(OggPage::CONTINUED | OggPage::FIRST),
                        $page->granule,
                        $page->serial,
                        0,
                        array_slice($page->lacing, $index),
                        substr($page->body, $offset),
                    );
                    break;
                }
                $partial .= substr($page->body, $offset, $piece);
                $offset += $piece;
                if ($piece >= 255) {
                    continue;
                }
                $packets[] = $partial;
                $partial = '';
                $wanted ??= self::headerPacketCount($format, $packets[0]);
                if ($wanted === 0) {
                    return 'its first header packet is damaged';
                }
                if ($format === MusicTagFormat::OggFlac && $wanted === PHP_INT_MAX && count($packets) > 1 && (ord($packets[count($packets) - 1][0] ?? "\x80") & 0x80) !== 0) {
                    $wanted = count($packets);
                }
            }
            if ($pages === 1 && count($packets) !== 1) {
                return 'its first page does not hold the first header packet alone';
            }
        }

        return ['firstPage' => $firstPage ?? new OggPage(0, OggPage::NO_GRANULE, 0, 0, [], ''), 'packets' => $packets, 'pages' => $pages, 'audioAt' => $at, 'leftover' => $leftover];
    }

    /**
     * How many header packets the stream has, read from its first packet. An Ogg FLAC stream that
     * gives no count gets a large number, which the walk lowers at the header packet that marks
     * itself as the last, or at the first audio frame.
     */
    private static function headerPacketCount(MusicTagFormat $format, string $first): int
    {
        return match ($format) {
            MusicTagFormat::OggVorbis => 3,
            MusicTagFormat::OggOpus => 2,
            MusicTagFormat::OggSpeex => 2 + (int) Bytes::u32le($first, 68),
            MusicTagFormat::OggFlac => self::flacHeaderCount($first),
            default => 0,
        };
    }

    /**
     * The number of header packets an Ogg FLAC stream has, from the count after the version in its
     * first packet, or a large number when the count is 0, which means it is not given.
     */
    private static function flacHeaderCount(string $first): int
    {
        $count = (int) Bytes::u32be("\x00\x00" . substr($first, 7, 2));

        return $count === 0 ? PHP_INT_MAX : 1 + $count;
    }

    /** Whether the bytes start a FLAC frame, whose sync is 14 ones and a zero. */
    private static function startsAFlacFrame(string $bytes): bool
    {
        return strlen($bytes) === 2 && $bytes[0] === "\xFF" && (ord($bytes[1]) & 0xFE) === 0xF8;
    }

    /** How many bytes come before the Vorbis comment in the comment packet. */
    private static function commentPrefixLength(MusicTagFormat $format): int
    {
        return match ($format) {
            MusicTagFormat::OggVorbis => 7,
            MusicTagFormat::OggOpus => 8,
            default => 0,
        };
    }

    /**
     * The header packets with the comment packet edited, or why it could not be.
     *
     * @param list<string> $packets
     * @return list<string>|string
     */
    private function commentPackets(array $packets, MusicTagFormat $format, MusicTagEdit $edit): array|string
    {
        $prefixLength = self::commentPrefixLength($format);
        $comment = VorbisComment::parse(substr($packets[1], $prefixLength));
        if ($comment === null) {
            return 'its comment packet is damaged';
        }
        $packets[1] = substr($packets[1], 0, $prefixLength) . $comment->edited($edit, true)->bytes();

        return array_values($packets);
    }

    /**
     * The Ogg FLAC header packets with the comment block edited and each cover the edit replaces
     * taken out. The new cover goes in the comment as METADATA_BLOCK_PICTURE, as the other Ogg
     * codecs keep it, because TagLib and mutagen, which most players and taggers use, read an Ogg
     * FLAC file's pictures only there. The last packet keeps the mark of the last block, and the
     * first packet's count of header packets follows, unless it was 0, which means the count is
     * not given.
     *
     * @param list<string> $packets
     * @return list<string>|string
     */
    private function flacPackets(array $packets, MusicTagEdit $edit): array|string
    {
        $blocks = [];
        $commented = false;
        foreach (array_slice($packets, 1) as $packet) {
            $type = ord($packet[0] ?? "\x00") & 0x7F;
            $body = substr($packet, 4);
            if ($type === self::FLAC_COMMENT) {
                $comment = VorbisComment::parse($body);
                if ($comment === null) {
                    return 'its Vorbis comment block is damaged';
                }
                $body = $comment->edited($commented ? new MusicTagEdit([], [...array_map('strval', array_keys($edit->set)), ...$edit->remove]) : $edit, !$commented)->bytes();
                $commented = true;
            }
            if ($type === self::FLAC_PICTURE) {
                $picture = FlacPicture::parse($body);
                if ($picture !== null && $edit->dropsPicture($picture)) {
                    continue;
                }
            }
            $blocks[] = [$type, $body];
        }
        if (!$commented) {
            array_unshift($blocks, [self::FLAC_COMMENT, VorbisComment::empty()->edited($edit, true)->bytes()]);
        }
        $first = $packets[0];
        if (Bytes::u32be("\x00\x00" . substr($first, 7, 2)) !== 0) {
            $first = substr_replace($first, pack('n', count($blocks)), 7, 2);
        }
        $out = [$first];
        $last = count($blocks) - 1;
        foreach ($blocks as $index => [$type, $body]) {
            if (strlen($body) > 0xFFFFFF) {
                return 'the cover is larger than the 16 MB a FLAC picture block holds';
            }
            $out[] = chr((($index === $last ? 0x80 : 0) | $type) & 0xFF) . Bytes::toU24be(strlen($body)) . $body;
        }

        return $out;
    }
}
