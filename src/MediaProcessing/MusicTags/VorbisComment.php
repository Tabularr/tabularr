<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * A Vorbis comment, the tag of FLAC, Ogg Vorbis, Opus, and Speex: a vendor string and a list of
 * `NAME=value` comments, each length a little-endian 32-bit integer. An Ogg Vorbis comment packet
 * ends with a framing bit, and an Opus one may carry binary data after the comments, so the bytes
 * after the last comment are kept and written back as they were.
 *
 * The comments a change leaves alone keep their bytes, and a picture is a comment named
 * METADATA_BLOCK_PICTURE holding a {@see FlacPicture} block in base64, except in a FLAC file, which
 * keeps its pictures as blocks of their own.
 */
final readonly class VorbisComment
{
    public const string PICTURE_FIELD = 'METADATA_BLOCK_PICTURE';

    /**
     * @param list<string> $comments Each comment as stored, `NAME=value`.
     */
    private function __construct(
        public string $vendor,
        public array $comments,
        public string $trailing,
    ) {}

    /** The comment in `$bytes`, or null when a length runs past them. */
    public static function parse(string $bytes): ?self
    {
        $vendorLength = Bytes::u32le($bytes, 0);
        if ($vendorLength === null || strlen($bytes) < 4 + $vendorLength + 4) {
            return null;
        }
        $at = 4 + $vendorLength;
        $count = Bytes::u32le($bytes, $at);
        if ($count === null) {
            return null;
        }
        $at += 4;
        $comments = [];
        for ($i = 0; $i < $count; $i++) {
            $length = Bytes::u32le($bytes, $at);
            if ($length === null || strlen($bytes) < $at + 4 + $length) {
                return null;
            }
            $comments[] = substr($bytes, $at + 4, $length);
            $at += 4 + $length;
        }

        return new self(substr($bytes, 4, $vendorLength), $comments, substr($bytes, $at));
    }

    /** An empty comment, for a file that has none yet. */
    public static function empty(string $vendor = 'Tabularr'): self
    {
        return new self($vendor, [], '');
    }

    /** The bytes of the comment, with whatever followed the comments in the file. */
    public function bytes(): string
    {
        $out = pack('V', strlen($this->vendor)) . $this->vendor . pack('V', count($this->comments));
        foreach ($this->comments as $comment) {
            $out .= pack('V', strlen($comment)) . $comment;
        }

        return $out . $this->trailing;
    }

    /** @return list<array{0: string, 1: string}> Each comment's name and value. */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->comments as $comment) {
            $equals = strpos($comment, '=');
            if ($equals !== false) {
                $fields[] = [substr($comment, 0, $equals), substr($comment, $equals + 1)];
            }
        }

        return $fields;
    }

    /** @return list<EmbeddedPicture> The pictures kept as METADATA_BLOCK_PICTURE comments. */
    public function pictures(): array
    {
        $pictures = [];
        foreach ($this->fields() as [$name, $value]) {
            if (strcasecmp($name, self::PICTURE_FIELD) !== 0) {
                continue;
            }
            $block = base64_decode($value, true);
            $picture = $block === false ? null : FlacPicture::parse($block);
            if ($picture !== null) {
                $pictures[] = $picture;
            }
        }

        return $pictures;
    }

    /**
     * The comment with the edit made. With `$picturesInComments` a cover becomes a
     * METADATA_BLOCK_PICTURE comment and the covers it replaces leave, which is how Ogg keeps
     * pictures, and without it pictures are left to the caller, as a FLAC file keeps them as blocks.
     */
    public function edited(MusicTagEdit $edit, bool $picturesInComments): self
    {
        $kept = [];
        foreach ($this->comments as $comment) {
            $equals = strpos($comment, '=');
            $name = $equals === false ? $comment : substr($comment, 0, $equals);
            if ($equals !== false && $edit->drops($name)) {
                continue;
            }
            if ($picturesInComments && $equals !== false && strcasecmp($name, self::PICTURE_FIELD) === 0) {
                $block = base64_decode(substr($comment, $equals + 1), true);
                $picture = $block === false ? null : FlacPicture::parse($block);
                if ($picture !== null && $edit->dropsPicture($picture)) {
                    continue;
                }
            }
            $kept[] = $comment;
        }
        foreach ($edit->set as $name => $value) {
            $kept[] = $name . '=' . $value;
        }
        if ($picturesInComments && $edit->cover !== null) {
            $kept[] = self::PICTURE_FIELD . '=' . base64_encode(FlacPicture::build($edit->cover));
        }

        return new self($this->vendor, $kept, $this->trailing);
    }
}
