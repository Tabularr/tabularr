<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * The forms a starter Auto Tagging rule had before its present one, each with the description,
 * the modes, and the conditions the Starter Rules set held then.
 *
 * A person who added a starter holds a copy of the form shipped then, and
 * {@see StarterRuleCopyUpgrade} gives such a copy the starter's present form while the copy is
 * still exactly an earlier form, because a copy nobody changed should tag what the starter tags
 * now. A starter whose conditions or modes change adds the form it had to this list with the
 * version that retires it as `retired_in`, and raises {@see StarterRuleCopyUpgrade::VERSION} to
 * that version so that an install upgrades its copies once more.
 *
 * `retired_in` is the first version whose Starter Rules set no longer shipped the form. An install
 * that reached a version upgraded every copy of the forms retired by then, so a copy that still
 * holds one of them is a rule a person changed to read that way, such as a version 2 copy whose
 * File Extensions a person emptied, which reads as the form before version 2. The upgrade therefore
 * compares a rule only with the forms retired after the version the install had reached.
 *
 * Version 1 retires the two forms of No English Subtitles. The first, shipped on 2026-11-26, read
 * the raw Language tag `en`, so it missed `en-US`. The second, shipped on 2026-11-29, read every
 * English tag but tagged a music album, which has no subtitles because it has no video, and its
 * No File Matches left out a title with one episode short of English subtitles.
 *
 * Version 2 retires the forms every starter had before a rule named the files it looks at, which
 * looked at every file. A cover image or a subtitle file, which MediaInfo does not read, then left
 * a title undecided, so its tag stayed. Each starter now names the groups its conditions are
 * about, such as `@video`, and Anime by Folder and Missing Episodes, which ask about a title's
 * folder and its seasons rather than a file, still look at every file and are not listed.
 *
 * Version 3 retires the forms of version 2 of the starters about a video's picture, sound, and
 * subtitles, which looked at the video files alone. A disc image such as an `.iso` or `.img`
 * holds the same tracks, so they now look at `@disc` too. Remux by File Name and Wrong Plex Match
 * keep the video files alone, because a disc image is no remux and a media server does not match
 * one to an episode.
 *
 * Version 4 retires Wrong Plex Match, which looked only at Plex's Episode Match, so a library that
 * Jellyfin or Emby serves had no starter for a file its server shows as another episode. Wrong
 * Media Server Match takes its place and looks at the Episode Match of Plex, Jellyfin, and Emby, so
 * both forms of Wrong Plex Match are listed under it, and an unchanged copy keeps its name and tag
 * and looks at every media server.
 *
 * A form without `file_extensions` looked at every file, so its file extensions are empty.
 *
 * @phpstan-type RetiredStarterForm array{name: string, retired_in: int<1, max>, description: string, assignment_mode: string, file_match_mode: string, file_extensions?: string, conditions: list<array<string, mixed>>}
 */
final class RetiredStarterRuleForms
{
    /**
     * Each starter's earlier forms by its id, oldest first.
     *
     * @var array<string, list<RetiredStarterForm>>
     */
    private const array FORMS = [
        'no-english-subtitles' => [
            [
                'name'            => 'No English Subtitles',
                'retired_in'      => 1,
                'description'     => 'Tags a title none of whose files has an English subtitle track.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'no_file',
                'conditions'      => [
                    ['source' => 'text', 'field' => 'language', 'operator' => 'eq', 'values' => ['en']],
                ],
            ],
            [
                'name'            => 'No English Subtitles',
                'retired_in'      => 1,
                'description'     => 'Tags a title none of whose files has an English subtitle track that is not forced. Every English tag counts, such as en, en-US, and en-GB, and a forced track does not, because it only covers the lines spoken in another language.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'no_file',
                'conditions'      => [
                    ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'same'],
                    ['source' => 'text', 'field' => 'forced', 'operator' => 'eq', 'values' => ['0'], 'track' => 'same', 'connector' => 'or'],
                    ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'same'],
                    ['source' => 'text', 'field' => 'forced', 'operator' => 'is_null', 'values' => [], 'track' => 'same'],
                ],
            ],
            [
                'name'            => 'No English Subtitles',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a video file that has no English subtitle track that is not forced. Every English tag counts, such as en-US and en-GB, and so does a track whose Forced field is empty. A forced track does not count, and an album is never tagged, because it has no video.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'general', 'field' => 'video_count', 'operator' => 'gte', 'values' => ['1']],
                    ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'none'],
                    ['source' => 'text', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'none'],
                ],
            ],
            [
                'name'            => 'No English Subtitles',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a video file that has no English subtitle track that is not forced. Every English tag counts, such as en-US, and so does a track whose Forced field is empty. The rule looks only at video files, so a subtitle file, a cover image, or the music of an album never decides a title.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'general', 'field' => 'video_count', 'operator' => 'gte', 'values' => ['1']],
                    ['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN'], 'track' => 'none'],
                    ['source' => 'text', 'field' => 'forced', 'operator' => 'neq', 'values' => ['1'], 'track' => 'none'],
                ],
            ],
        ],
        '4k' => [
            [
                'name'            => '4K',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a video track at least 3840 pixels wide, leaving out cover art.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3840'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'format', 'operator' => 'neq', 'values' => ['PNG', 'V_MJPEG', 'JPEG'], 'track' => 'same'],
                ],
            ],
            [
                'name'            => '4K',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a video track at least 3840 pixels wide, leaving out cover art.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3840'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'format', 'operator' => 'neq', 'values' => ['PNG', 'V_MJPEG', 'JPEG'], 'track' => 'same'],
                ],
            ],
        ],
        'dolby-vision' => [
            [
                'name'            => 'Dolby Vision',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a video track whose HDR format is Dolby Vision.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['Dolby Vision']],
                ],
            ],
            [
                'name'            => 'Dolby Vision',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a video track whose HDR format is Dolby Vision.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['Dolby Vision']],
                ],
            ],
        ],
        'hdr10' => [
            [
                'name'            => 'HDR10+',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a video track carrying HDR10+ metadata, which MediaInfo names SMPTE ST 2094 App 4.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['SMPTE ST 2094 App 4']],
                ],
            ],
            [
                'name'            => 'HDR10+',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a video track carrying HDR10+ metadata, which MediaInfo names SMPTE ST 2094 App 4.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['SMPTE ST 2094 App 4']],
                ],
            ],
        ],
        'low-bitrate-1080p' => [
            [
                'name'            => 'Low Bitrate 1080p',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a 1080p video track under 2 Mbps.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'resolution', 'operator' => 'eq', 'values' => ['1080p'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'bit_rate', 'operator' => 'lt', 'values' => ['2Mbps'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'bit_rate', 'operator' => 'gt', 'values' => ['0'], 'track' => 'same'],
                ],
            ],
            [
                'name'            => 'Low Bitrate 1080p',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a 1080p video track under 2 Mbps.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'video', 'field' => 'resolution', 'operator' => 'eq', 'values' => ['1080p'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'bit_rate', 'operator' => 'lt', 'values' => ['2Mbps'], 'track' => 'same'],
                    ['source' => 'video', 'field' => 'bit_rate', 'operator' => 'gt', 'values' => ['0'], 'track' => 'same'],
                ],
            ],
        ],
        'remux-by-file-name' => [
            [
                'name'            => 'Remux by File Name',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a file whose name says remux.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['remux']],
                ],
            ],
        ],
        'atmos' => [
            [
                'name'            => 'Atmos',
                'retired_in'      => 2,
                'description'     => 'Tags a title with an audio track whose commercial name says Atmos.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'audio', 'field' => 'format_commercial_if_any', 'operator' => 'contains', 'values' => ['Atmos']],
                ],
            ],
            [
                'name'            => 'Atmos',
                'retired_in'      => 3,
                'description'     => 'Tags a title with an audio track whose commercial name says Atmos.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video, @audio',
                'conditions'      => [
                    ['source' => 'audio', 'field' => 'format_commercial_if_any', 'operator' => 'contains', 'values' => ['Atmos']],
                ],
            ],
        ],
        'dual-audio' => [
            [
                'name'            => 'Dual Audio',
                'retired_in'      => 2,
                'description'     => 'Tags a title with a file holding audio in two languages or more.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gte', 'values' => ['2']],
                ],
            ],
            [
                'name'            => 'Dual Audio',
                'retired_in'      => 3,
                'description'     => 'Tags a title with a file holding audio in two languages or more.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gte', 'values' => ['2']],
                ],
            ],
        ],
        'commentary-track' => [
            [
                'name'            => 'Commentary Track',
                'retired_in'      => 2,
                'description'     => 'Tags a title with an audio track named as a commentary.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'audio', 'field' => 'title', 'operator' => 'contains', 'values' => ['commentary']],
                ],
            ],
            [
                'name'            => 'Commentary Track',
                'retired_in'      => 3,
                'description'     => 'Tags a title with an audio track named as a commentary.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'audio', 'field' => 'title', 'operator' => 'contains', 'values' => ['commentary']],
                ],
            ],
        ],
        'wrong-media-server-match' => [
            [
                'name'            => 'Wrong Plex Match',
                'retired_in'      => 2,
                'description'     => 'Tags a series where Plex shows a file as another episode than the one its name says.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'conditions'      => [
                    ['source' => 'plex_entry', 'field' => 'shown_episode', 'operator' => 'eq', 'values' => ['another']],
                ],
            ],
            [
                'name'            => 'Wrong Plex Match',
                'retired_in'      => 4,
                'description'     => 'Tags a series where Plex shows a file as another episode than the one its name says.',
                'assignment_mode' => 'maintain',
                'file_match_mode' => 'any_file',
                'file_extensions' => '@video',
                'conditions'      => [
                    ['source' => 'plex_entry', 'field' => 'shown_episode', 'operator' => 'eq', 'values' => ['another']],
                ],
            ],
        ],
    ];

    /**
     * Each starter's earlier forms by its id, oldest first.
     *
     * @return array<string, list<RetiredStarterForm>>
     */
    public static function forms(): array
    {
        return self::FORMS;
    }
}
