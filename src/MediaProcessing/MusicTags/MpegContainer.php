<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The tags of an MP3 or other MPEG audio file, which are the ID3v2 tag at its start. A write puts
 * the edited tag, or a new version 2.3 tag when the file has none, in front of the frames and copies
 * the rest of the file as it was, an ID3v1 tag at its end included. An APEv2 tag at the end, which
 * mp3gain writes its ReplayGain values in, loses the fields the edit replaces and keeps the rest,
 * so a player that reads APEv2 before ID3v2 finds no older value.
 */
final class MpegContainer implements MusicTagContainer
{
    #[\Override]
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string
    {
        $tag = $this->tag($in, $size);
        if (is_string($tag)) {
            return $tag;
        }

        return new MusicTagContents($format, $tag[0]?->fields() ?? [], $tag[0]?->pictures() ?? []);
    }

    #[\Override]
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string
    {
        $tag = $this->tag($in, $size);
        if (is_string($tag)) {
            return $tag;
        }
        $edited = ($tag[0] ?? Id3v2Tag::empty())->edited($edit);
        if (!$edited->fits()) {
            return 'the ID3v2 tag would be larger than the 256 MB the format allows';
        }
        if (!Streams::write($out, $edited->bytes())) {
            return 'the new copy could not be written';
        }
        // The fields the edit replaces leave an APEv2 tag at the end too, and nothing is added there.
        $drops = new MusicTagEdit([], [...array_map('strval', array_keys($edit->set)), ...$edit->remove]);

        return (new ApeContainer())->copyFrom($in, $size, $out, $tag[1], $drops, false);
    }

    /**
     * The ID3v2 tag at the start of the file, or null when it has none, with where the audio starts.
     *
     * @param resource $in
     * @return array{0: ?Id3v2Tag, 1: int}|string
     */
    private function tag($in, int $size): array|string
    {
        $head = Streams::read($in, 0, min($size, 10));
        if ($head === null) {
            return 'its first bytes could not be read';
        }
        $length = MusicTagFormat::id3Length($head);
        if ($length === 0) {
            return [null, 0];
        }
        if ($length > $size) {
            return 'its ID3v2 tag runs past the end of the file';
        }
        $bytes = Streams::read($in, 0, $length);
        $tag = $bytes === null ? 'its ID3v2 tag could not be read' : Id3v2Tag::parse($bytes);

        return is_string($tag) ? $tag : [$tag, $length];
    }
}
