<?php

declare(strict_types=1);

namespace Tests\Fixtures\Logging;

use App\Core\Logging\ConsoleLabel;
use App\Core\Models\LogLevel;

/** Provides fixed console and durable output for representative label callers. */
final class ConsoleLabelOutput
{
    /** @return array<string, array{string, LogLevel, string, ?string, string, string, string, string, string}> */
    public static function cases(): array
    {
        return [
            'subtitle-original-conversion' => [
                ConsoleLabel::ORIGINAL_COPY,
                LogLevel::Verbose,
                '"/media/.trash/original.srt"',
                null,
                '[VERBOSE] "/media/.trash/original.srt"',
                '"/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
            ],
            'subtitle-converted' => [
                ConsoleLabel::CONVERTED_COPY,
                LogLevel::Verbose,
                '"/media/.trash/converted.srt"',
                null,
                '[VERBOSE] "/media/.trash/converted.srt"',
                '"/media/.trash/converted.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [CONVERTED COPY] "/media/.trash/converted.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [CONVERTED COPY] "/media/.trash/converted.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [CONVERTED COPY] "/media/.trash/converted.srt"',
            ],
            'subtitle-cleaned' => [
                ConsoleLabel::CLEANED_COPY,
                LogLevel::Verbose,
                '"/media/.trash/cleaned.srt"',
                null,
                '[VERBOSE] "/media/.trash/cleaned.srt"',
                '"/media/.trash/cleaned.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [CLEANED COPY] "/media/.trash/cleaned.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [CLEANED COPY] "/media/.trash/cleaned.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [CLEANED COPY] "/media/.trash/cleaned.srt"',
            ],
            'subtitle-original-cleaning' => [
                ConsoleLabel::ORIGINAL_COPY,
                LogLevel::Verbose,
                '"/media/.trash/original.srt"',
                null,
                '[VERBOSE] "/media/.trash/original.srt"',
                '"/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
            ],
            'installer-restore' => [
                ConsoleLabel::TO_RESTORE,
                LogLevel::Verbose,
                ': POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
                null,
                '[VERBOSE] : POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
                ': POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [TO RESTORE] : POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [TO RESTORE] : POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [TO RESTORE] : POSIX shell: mv -- \'/media/.trash/original.mkv\' \'/media/movie.mkv\'',
            ],
            'subtitle-language-original' => [
                ConsoleLabel::ORIGINAL_COPY,
                LogLevel::Info,
                '"/media/.trash/original.srt"',
                null,
                '   [INFO] "/media/.trash/original.srt"',
                '"/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
            ],
            'subtitle-fixer-original' => [
                ConsoleLabel::ORIGINAL_COPY,
                LogLevel::Info,
                '"/media/.trash/original.srt"',
                null,
                '   [INFO] "/media/.trash/original.srt"',
                '"/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [ORIGINAL COPY] "/media/.trash/original.srt"',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL COPY] "/media/.trash/original.srt"',
            ],
            'audio-original-left' => [
                ConsoleLabel::ORIGINAL_LEFT_IN_PLACE,
                LogLevel::Info,
                ': /media/movie.mkv',
                null,
                '   [INFO] : /media/movie.mkv',
                ': /media/movie.mkv',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL LEFT IN PLACE] : /media/movie.mkv',
                '[INFO] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [ORIGINAL LEFT IN PLACE] : /media/movie.mkv',
                '[INFO] 2026-10-19 05:00:00.000 -07:00: [ORIGINAL LEFT IN PLACE] : /media/movie.mkv',
            ],
            'servarr-success' => [
                ConsoleLabel::SUCCESS,
                LogLevel::Verbose,
                'Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie',
                'ServarrSyncService',
                '[VERBOSE] Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie',
                'Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [SUCCESS] Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie [ServarrSyncService]',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00 [wo241:42]: [SUCCESS] Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie [ServarrSyncService]',
                '[VERBOSE] 2026-10-19 05:00:00.000 -07:00: [SUCCESS] Refreshed source title="Movie" media_title_id=42 source=mediamanager_titles changed_fields=title changed_values=title: Old => Movie [ServarrSyncService]',
            ],
        ];
    }
}
