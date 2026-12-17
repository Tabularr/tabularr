<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The FLAC picture block, which a FLAC file keeps as a metadata block of its own and an Ogg Vorbis,
 * Opus, or Speex file keeps in base64 as the comment METADATA_BLOCK_PICTURE. All its integers are
 * big-endian: the picture type, the MIME type and the description with their lengths, the width,
 * the height, the color depth, the number of colors, and the picture's bytes with their length.
 */
final class FlacPicture
{
    /** The picture in a block, or null when its lengths run past the block. */
    public static function parse(string $block): ?EmbeddedPicture
    {
        $type = Bytes::u32be($block, 0);
        $mimeLength = Bytes::u32be($block, 4);
        if ($type === null || $mimeLength === null) {
            return null;
        }
        $at = 8 + $mimeLength;
        $descriptionLength = Bytes::u32be($block, $at);
        if ($descriptionLength === null) {
            return null;
        }
        $dataLengthAt = $at + 4 + $descriptionLength + 16;
        $dataLength = Bytes::u32be($block, $dataLengthAt);
        if ($dataLength === null || strlen($block) < $dataLengthAt + 4 + $dataLength) {
            return null;
        }

        return new EmbeddedPicture(
            $type,
            substr($block, 8, $mimeLength),
            substr($block, $dataLengthAt + 4, $dataLength),
            substr($block, $at + 4, $descriptionLength),
        );
    }

    /** The block of a picture, with its width, height, and color depth read from its bytes. */
    public static function build(EmbeddedPicture $picture): string
    {
        $size = @getimagesizefromstring($picture->bytes);
        $width = $size === false ? 0 : $size[0];
        $height = $size === false ? 0 : $size[1];
        $depth = 0;
        if ($size !== false) {
            $bits = (int) ($size['bits'] ?? 8);
            $channels = (int) ($size['channels'] ?? ($size[2] === IMAGETYPE_PNG ? 4 : 3));
            $depth = $bits * $channels;
        }

        return pack('N', $picture->type)
            . pack('N', strlen($picture->mime)) . $picture->mime
            . pack('N', strlen($picture->description)) . $picture->description
            . pack('NNNN', $width, $height, $depth, 0)
            . pack('N', strlen($picture->bytes)) . $picture->bytes;
    }
}
