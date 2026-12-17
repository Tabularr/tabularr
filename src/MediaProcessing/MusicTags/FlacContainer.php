<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of a FLAC file, which are metadata blocks between the `fLaC` signature and the audio:
 * each block is a header byte, whose top bit marks the last block and whose other bits give its
 * type, a 24-bit big-endian length, and the block. The Vorbis comment is block type 4 and each
 * picture a block of type 6. An ID3v2 tag some taggers put in front of the signature is copied as
 * it is.
 *
 * A write keeps every block it does not change in its place, with the stream info first as the
 * format requires, puts a new Vorbis comment right after the stream info and a new picture before
 * the padding, and copies the audio frames after the blocks as they were. The seek table counts
 * from the first frame, so it stays right.
 */
final class FlacContainer implements MusicTagContainer
{
    private const int STREAMINFO = 0;

    private const int PADDING = 1;

    private const int VORBIS_COMMENT = 4;

    private const int PICTURE = 6;

    /** The longest block, whose length must fit in 24 bits. */
    private const int MAX_BLOCK = 0xFFFFFF;

    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $blocks = $this->blocks($in, $size);
        if (is_string($blocks)) {
            return $blocks;
        }
        $fields = [];
        $pictures = [];
        foreach ($blocks['blocks'] as [$type, $body]) {
            if ($type === self::VORBIS_COMMENT) {
                $comment = VorbisComment::parse($body);
                if ($comment === null) {
                    return 'its Vorbis comment block is damaged';
                }
                $fields = [...$fields, ...$comment->fields()];
            } elseif ($type === self::PICTURE) {
                $picture = FlacPicture::parse($body);
                if ($picture !== null) {
                    $pictures[] = $picture;
                }
            }
        }

        return new MusicTagContents($format, $fields, $pictures);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $read = $this->blocks($in, $size);
        if (is_string($read)) {
            return $read;
        }
        $written = [];
        $commented = false;
        $coverPending = $edit->cover !== null;
        foreach ($read['blocks'] as [$type, $body]) {
            if ($type === self::VORBIS_COMMENT) {
                $comment = VorbisComment::parse($body);
                if ($comment === null) {
                    return 'its Vorbis comment block is damaged';
                }
                // The format allows one comment block, but a second one is kept, with the fields the
                // edit takes out taken out of it too, and the new fields go in the first.
                $body = $comment->edited($commented ? new MusicTagEdit([], [...array_map('strval', array_keys($edit->set)), ...$edit->remove]) : $edit, false)->bytes();
                $commented = true;
            }
            if ($type === self::PICTURE) {
                $picture = FlacPicture::parse($body);
                if ($picture !== null && $edit->dropsPicture($picture)) {
                    continue;
                }
            }
            if ($type === self::PADDING && $coverPending && $edit->cover !== null) {
                $written[] = [self::PICTURE, FlacPicture::build($edit->cover)];
                $coverPending = false;
            }
            $written[] = [$type, $body];
        }
        if (!$commented && $edit->set !== []) {
            array_splice($written, 1, 0, [[self::VORBIS_COMMENT, VorbisComment::empty()->edited($edit, false)->bytes()]]);
        }
        if ($coverPending && $edit->cover !== null) {
            $written[] = [self::PICTURE, FlacPicture::build($edit->cover)];
        }

        $head = Streams::read($in, 0, $read['signatureAt']);
        if ($head === null || !Streams::write($out, $head . 'fLaC')) {
            return 'its first bytes could not be copied';
        }
        $last = count($written) - 1;
        foreach ($written as $index => [$type, $body]) {
            if (strlen($body) > self::MAX_BLOCK) {
                return $type === self::PICTURE
                    ? 'the cover is larger than the 16 MB a FLAC picture block holds'
                    : 'a metadata block would be larger than the 16 MB the format allows';
            }
            $header = chr((($index === $last ? 0x80 : 0) | $type) & 0xFF) . Bytes::toU24be(strlen($body));
            if (!Streams::write($out, $header . $body)) {
                return 'the new copy could not be written';
            }
        }
        if (!Streams::copy($in, $out, $read['audioAt'], $size - $read['audioAt'])) {
            return 'its audio could not be copied';
        }

        return null;
    }

    /**
     * The file's metadata blocks in order, each as its type and its bytes, with where the signature
     * and the audio start, or why they could not be read.
     *
     * @param resource $in
     * @return array{signatureAt: int, audioAt: int, blocks: list<array{0: int, 1: string}>}|string
     */
    private function blocks($in, int $size): array|string
    {
        $head = Streams::read($in, 0, min($size, MusicTagFormat::HEAD_BYTES));
        if ($head === null) {
            return 'its first bytes could not be read';
        }
        $signatureAt = MusicTagFormat::id3Length($head);
        if (Streams::read($in, $signatureAt, 4) !== 'fLaC') {
            return 'it does not start with the FLAC signature';
        }
        $at = $signatureAt + 4;
        $blocks = [];
        $last = false;
        while (!$last) {
            $header = Streams::read($in, $at, 4);
            if ($header === null) {
                return 'its metadata blocks run past the end of the file';
            }
            $last = (ord($header[0]) & 0x80) !== 0;
            $type = ord($header[0]) & 0x7F;
            $length = (int) Bytes::u24be($header, 1);
            if ($blocks === [] && $type !== self::STREAMINFO) {
                return 'its first metadata block is not the stream info';
            }
            $body = Streams::read($in, $at + 4, $length);
            if ($body === null) {
                return 'its metadata blocks run past the end of the file';
            }
            $blocks[] = [$type, $body];
            $at += 4 + $length;
        }

        return ['signatureAt' => $signatureAt, 'audioAt' => $at, 'blocks' => $blocks];
    }
}
