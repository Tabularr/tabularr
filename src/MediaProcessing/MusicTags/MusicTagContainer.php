<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * Reads and writes the tags of one family of music containers. A read looks only at the bytes that
 * hold the tags. A write makes a new copy: it writes the edited tags and copies every other byte of
 * the file as it was, so the audio is never decoded or encoded again.
 *
 * Both answer a sentence that says why the file could not be read or written instead of a value,
 * which {@see MusicTagFiles} turns into a failure that names the file.
 */
interface MusicTagContainer
{
    /**
     * @param resource $in The file, opened for reading.
     */
    public function read($in, int $size, MusicTagFormat $format): MusicTagContents|string;

    /**
     * Writes the file with the edit made to `$out`, or answers why it could not.
     *
     * @param resource $in The file, opened for reading.
     * @param resource $out The new copy, opened for writing and empty.
     */
    public function write($in, int $size, $out, MusicTagFormat $format, MusicTagEdit $edit): ?string;
}
