<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

/** Builds mkvmerge arguments that preserve timestamps and selected track metadata. */
final class ExtractionArguments
{
    /**
     * @param list<int> $ids
     * @return list<string>
     */
    public static function build(string $source, string $temp, array $ids, bool $video, bool $chapters): array
    {
        $args = ['-o', $temp, $video ? '--no-audio' : '--no-video', '--no-subtitles', '--no-buttons', '--no-attachments'];
        if (!$video || !$chapters) {
            $args[] = '--no-chapters';
        }
        $args[] = '--no-global-tags';
        $args[] = $video ? '--video-tracks' : '--audio-tracks';
        $args[] = implode(',', $ids);
        $args[] = $source;
        return $args;
    }
}
