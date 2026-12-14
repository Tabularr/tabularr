<?php

declare(strict_types=1);

namespace App\MediaProcessing\Formats {
    /** Allowed: the catalog spells its lists. */
    final class VideoContainers
    {
        public const array EDIT_TRACKS = ['mkv', 'mp4', 'm4v'];
    }
}

namespace App\Tasks\User\Fixture {
    /** Allowed: a task's defaults, a family list, a MediaInfo name, and a key map. */
    final class OwnQuestions
    {
        public const array DEFAULT_SUBTITLE_FORMATS = ['srt', 'ass'];

        public const array OPTIONS = [
            'include_extensions' => ['avi', 'mp4', 'm4v', 'ts', 'mkv'],
        ];

        public function family(string $extension): bool
        {
            return in_array($extension, ['mp4', 'm4v', 'mov'], true) || in_array($extension, ['ass', 'ssa'], true);
        }

        public function mediaInfo(string $format): bool
        {
            return in_array($format, ['SRT', 'ASS', 'WebVTT'], true);
        }

        /** @return array<string, string> */
        public function parsedAs(): array
        {
            return ['srt' => 'srt', 'vtt' => 'vtt'];
        }
    }
}
