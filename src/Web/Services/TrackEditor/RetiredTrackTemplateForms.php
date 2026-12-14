<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The forms a shipped track template had before its present one, each a description and a recipe
 * written as the template file held them.
 *
 * A person who saved a template as a preset holds a copy of the form shipped then, and
 * {@see TrackTemplateCopyUpgrade} gives such a copy the template's present form while the copy is
 * still exactly an earlier form, because a copy nobody changed should do what the template does
 * now. A template whose recipe or description changes adds the form it had to this list, and
 * raises {@see TrackTemplateCopyUpgrade::VERSION} so that an install upgrades its copies once more.
 *
 * Version 1 holds the two forms of the six templates that sorted forced subtitles after the full
 * and SDH ones of their language. Both forms shipped on 2026-11-24, and forced subtitles now come
 * before every other subtitle.
 *
 * Version 2 holds the form of the ten templates that named English as `en` alone. Each now lists
 * `enm`, Middle English, beside `en` wherever it keeps or orders English tracks, because some
 * release writers tag English tracks with it and Tabularr never reads it as English.
 *
 * @phpstan-type RetiredForm array{description: string, config: array<string, mixed>}
 */
final class RetiredTrackTemplateForms
{
    /** Each template's earlier forms, oldest first, with the recipe as the template file wrote it. */
    private const array FORMS = [
        'anime-dual-audio' => [
            [
                'description' => 'Puts Japanese audio first and English audio second, and makes the first audio track the default. Full English subtitles come first and become the default, and SDH and forced ones such as Signs follow them.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts Japanese audio first and English audio second, and makes the first audio track the default. Full English subtitles come first and become the default, and SDH and forced ones such as Signs follow them. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts Japanese audio first and English audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'anime-english-dub' => [
            [
                'description' => 'Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced English subtitles such as Signs come first, and the first full subtitle becomes the default.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","ja"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"first"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced English subtitles such as Signs come first, and the first full subtitle becomes the default. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","ja"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"first"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","ja"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'anime-japanese-english-only' => [
            [
                'description' => 'Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio and full English subtitles come first and become the defaults. A file with none of the two keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"language","values":["en","ja"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio and full English subtitles come first and become the defaults. Commentary and audio description come last. A file with none of the two keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","ja"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of the two keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["ja","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","ja"]},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'english-first' => [
            [
                'description' => 'Puts English audio and full English subtitles first and makes them the defaults. Audio commentary comes last, and SDH and forced subtitles follow the full ones of their language.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts English audio and full English subtitles first and makes them the defaults. SDH and forced subtitles follow the full ones of their language. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts English audio first and makes it the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en"]}]},"default":{"mode":"position","position":1}},"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'original-english-only' => [
            [
                'description' => 'Keeps audio and subtitles in the title\'s original language and in English, and tracks with no language, and removes the rest. Original audio and full English subtitles come first and become the defaults. A file with none of them keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["original","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"language","values":["en","original"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Keeps audio and subtitles in the title\'s original language and in English, and tracks with no language, and removes the rest. Original audio and full English subtitles come first and become the defaults. Commentary and audio description come last. A file with none of them keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","original"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Keeps audio and subtitles in the title\'s original language and in English, and tracks with no language, and removes the rest. Original audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of them keeps all its tracks of that type.',
                'config'      => '{"version":2,"audio":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]}]},"default":{"mode":"position","position":1}},"text":{"keep":{"mode":"only","languages":["original","en"],"if_none_match":"keep_all"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","original"]},{"by":"sdh","direction":"last"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'sdh-subtitles-first' => [
            [
                'description' => 'Puts English SDH subtitles first and makes them the default. Other English subtitles follow, and forced ones come last in their language.',
                'config'      => '{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"first"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts English SDH subtitles first and makes them the default. Other English subtitles follow, forced ones come last in their language, and commentary comes last of all.',
                'config'      => '{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"first"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
            [
                'description' => 'Puts forced subtitles such as Signs first, then English SDH subtitles, which become the default, then the other English subtitles. Commentary comes last.',
                'config'      => '{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"first"}]},"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"sdh":{"mode":"from_title"}}}',
            ],
        ],
        'best-audio-first' => [
            [
                'description' => 'Puts the best audio first and makes it the default. The title\'s original language comes before English and the rest, then more channels, a better format, and a higher bitrate decide. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"channels","direction":"descending"},{"by":"format","values":["TrueHD","DTS-HD MA","FLAC","PCM","ALAC","DTS-HD HRA","DTS","E-AC-3","AC-3","AAC","Opus","Vorbis","MP3"]},{"by":"bitrate","direction":"descending"}]},"default":{"mode":"position","position":1}}}',
            ],
        ],
        'compatible-audio-first' => [
            [
                'description' => 'Puts AC-3, E-AC-3, and AAC audio before other formats and makes the first audio track the default. The title\'s original language comes before English and the rest. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"format","values":["AC-3","E-AC-3","AAC"]}]},"default":{"mode":"position","position":1}}}',
            ],
        ],
        'english-subtitles-only' => [
            [
                'description' => 'Keeps English subtitles, and those with no language, and removes the rest. A file with neither keeps all its subtitles.',
                'config'      => '{"version":2,"text":{"keep":{"mode":"only","languages":["en"],"if_none_match":"keep_all"}}}',
            ],
        ],
        'stereo-first' => [
            [
                'description' => 'Puts the audio with the fewest channels first, such as stereo before surround, and makes the first audio track the default. The title\'s original language comes before English and the rest. Commentary and audio description come last.',
                'config'      => '{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"channels","direction":"ascending"}]},"default":{"mode":"position","position":1}}}',
            ],
        ],
    ];

    /**
     * Each template's earlier forms by template id, with every recipe decoded.
     *
     * @return array<string, list<RetiredForm>>
     */
    public static function forms(): array
    {
        $forms = [];
        foreach (self::FORMS as $id => $retired) {
            foreach ($retired as $form) {
                $forms[$id][] = [
                    'description' => $form['description'],
                    'config'      => Cast::toStringKeyedArray(Json::decodeValue($form['config'], $error)),
                ];
            }
        }

        return $forms;
    }
}
