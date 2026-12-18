<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v351 to v352: every saved copy of a track template, an Edit Tracks preset, and of a starter Auto Tagging
 * rule that nobody changed keeps the template's ID and the fingerprint of what it holds, so it follows its
 * template from now on, as copies of column, filter, and style templates do since step 349.
 *
 * Until this version such a copy followed its template through a list of each earlier form of the
 * template in code, which each change of a template grew, and through a version an install raised once it
 * had upgraded its copies, the settings `track_presets.template_copies_version` and
 * `title_tags.starter_copies_version`. From this version {@see \App\Web\Services\TrackEditor\TrackTemplateCopyFollow}
 * and {@see \App\Web\Services\StarterRuleCopyFollow} give a copy that keeps a record its template's present
 * form at the next start, and a fix of a template is a change of its file and nothing else.
 *
 * This step adds the column `template_json` to `task_presets` and `tag_definitions` and gives a record to
 * each copy that holds a form its template had, which {@see TRACKS} and {@see STARTERS} list as this
 * version's code wrote them: its recipe and description, or its conditions, modes, file extensions, and
 * description, and a name the template had. A track template copy may be one Templates wrote for another
 * language than English, which names that language wherever the template names English. An earlier form
 * counts only when the install had not yet upgraded its copies past it, because a copy that holds a form
 * the install upgraded already is one a person set back by hand. Every other preset and rule is a
 * person's own and stays as it is. A copy at the form this version ships records the fingerprint of the
 * template as this version ships it, so the next start leaves it, and a copy at an earlier form records
 * its own, so the next start gives it the present form. The two settings go, because nothing reads them.
 */
final class V352TrackAndStarterCopiesFollowTheirTemplate implements MigrationStep
{
    /** The task key of Edit Tracks, whose presets copy track templates. */
    private const string EDIT_TRACKS = 'c89a360c';

    /** The settings that held how far an install had upgraded its copies. */
    private const string TRACK_VERSION = 'track_presets.template_copies_version';
    private const string STARTER_VERSION = 'title_tags.starter_copies_version';

    /** The language the shipped track templates are written for, and the code they list beside it, Middle English. */
    private const string ENGLISH = 'en';
    private const string BESIDE_ENGLISH = 'enm';

    /**
     * By track template ID: its name, the fingerprint of the template file as this version ships it, and
     * each form, `retired_in` 0 for the present one and else the version of the upgrade that retired it,
     * with its description and its recipe as the parser of this version writes it, keys in order and every
     * `id` left out.
     */
    private const string TRACKS = <<<'JSON'
{
    "anime-japanese-english-only": {"name":"Anime: Japanese & English Only","present":"f9b5f2fc7b987e92a2ee6cf5cd8e246d17b64e0b934a4ca33400020139394e97","forms":[{"retired_in":0,"description":"Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of the two keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["ja","en","enm"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en","enm"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["ja","en","enm"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm","ja"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio and full English subtitles come first and become the defaults. A file with none of the two keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["ja","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["ja","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en","ja"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio and full English subtitles come first and become the defaults. Commentary and audio description come last. A file with none of the two keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["ja","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["ja","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","ja"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Keeps Japanese and English audio and subtitles, and tracks with no language, and removes the rest. Japanese audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of the two keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["ja","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["ja","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","ja"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "anime-dual-audio": {"name":"Anime Dual Audio","present":"9366f9ff61b90ca4e538c53148bc25c271c22c70611253c9b55e0f6d6a618303","forms":[{"retired_in":0,"description":"Puts Japanese audio first and English audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en","enm"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts Japanese audio first and English audio second, and makes the first audio track the default. Full English subtitles come first and become the default, and SDH and forced ones such as Signs follow them.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts Japanese audio first and English audio second, and makes the first audio track the default. Full English subtitles come first and become the default, and SDH and forced ones such as Signs follow them. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts Japanese audio first and English audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["ja","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "anime-english-dub": {"name":"Anime English Dub","present":"0fd5f7b5adac7fc90c47f30b8781fe963c8518d44b966fba96ddfb594831a9eb","forms":[{"retired_in":0,"description":"Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","enm","ja"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced English subtitles such as Signs come first, and the first full subtitle becomes the default.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","ja"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"first"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced English subtitles such as Signs come first, and the first full subtitle becomes the default. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","ja"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"first"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts English audio first and Japanese audio second, and makes the first audio track the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","ja"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "best-audio-first": {"name":"Best Audio First","present":"34954c636561de63115b7747fa023c381f062ad647734b61fb70cba8f868d398","forms":[{"retired_in":0,"description":"Puts the best audio first and makes it the default. The title's original language comes before English and the rest, then more channels, a better format, and a higher bitrate decide. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en","enm"]},{"by":"channels","direction":"descending"},{"by":"format","values":["TrueHD","DTS-HD MA","FLAC","PCM","ALAC","DTS-HD HRA","DTS","E-AC-3","AC-3","AAC","Opus","Vorbis","MP3"]},{"by":"bitrate","direction":"descending"}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts the best audio first and makes it the default. The title's original language comes before English and the rest, then more channels, a better format, and a higher bitrate decide. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"channels","direction":"descending"},{"by":"format","values":["TrueHD","DTS-HD MA","FLAC","PCM","ALAC","DTS-HD HRA","DTS","E-AC-3","AC-3","AAC","Opus","Vorbis","MP3"]},{"by":"bitrate","direction":"descending"}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "clean-track-names": {"name":"Clean Track Names","present":"7dfa89b50020e4c761de980b9622e85f7c8c36d103d1864bbc8b77cc9fd3b1f9","forms":[{"retired_in":0,"description":"Names audio by its language, codec, and channels, and subtitles by their language with Forced or SDH. Several tracks can get one name, and a word such as Honorifics or Simplified is lost. Commentary, and tracks with no language, keep their titles.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"exceptions":[{"role":"commentary","template":"{source_title}"},{"role":"visual_impaired","template":"{language_name} AD {codec} {channels}"}],"mode":"template","template":"{language_name} {codec} {channels}"},"order":{"mode":"leave"}},"custom_rules":[{"edits":{"base_title":{"operation":"template","value":"{source_title}"},"disposition":"leave","flags":[],"language":{"operation":"leave"},"title_transforms":[]},"enabled":true,"match":{"children":[{"children":[{"field":"stream_kind","kind":"condition","operator":"equals","value":"audio"},{"field":"language","kind":"condition","operator":"is_blank"}],"combinator":"all","kind":"group","negated":false}],"combinator":"all","kind":"group","negated":false},"timing":"before"},{"edits":{"base_title":{"operation":"template","value":"{source_title}"},"disposition":"leave","flags":[],"language":{"operation":"leave"},"title_transforms":[]},"enabled":true,"match":{"children":[{"children":[{"field":"stream_kind","kind":"condition","operator":"equals","value":"text"},{"field":"language","kind":"condition","operator":"is_blank"}],"combinator":"all","kind":"group","negated":false}],"combinator":"all","kind":"group","negated":false},"timing":"before"}],"text":{"default":{"mode":"leave"},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"exceptions":[{"role":"commentary","template":"{source_title}"},{"role":"forced","template":"{language_name} Forced"},{"role":"hearing_impaired","template":"{language_name} SDH"}],"mode":"template","template":"{language_name}"},"order":{"mode":"leave"},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "clear-video-titles": {"name":"Clear Video Titles","present":"329842d09c17894fbd762a94bc0d2e16a04ea93a9599220a7aa05aa86ef27cc7","forms":[{"retired_in":0,"description":"Removes the titles of video tracks, such as a release group or an encoder. Other tracks stay as they are.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"clear"}}}}]},
    "compatible-audio-first": {"name":"Compatible Audio First","present":"a826fdd75d7553f2e7e1aa1f6203ee43057376036623bafee3be602544072421","forms":[{"retired_in":0,"description":"Puts AC-3, E-AC-3, and AAC audio before other formats and makes the first audio track the default. The title's original language comes before English and the rest. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en","enm"]},{"by":"format","values":["AC-3","E-AC-3","AAC"]}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts AC-3, E-AC-3, and AAC audio before other formats and makes the first audio track the default. The title's original language comes before English and the rest. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"format","values":["AC-3","E-AC-3","AAC"]}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "english-first": {"name":"English First","present":"b54d9bca0a6add30e24dd90858f32e2cea50aff9ae2076d67555a6d78fed959d","forms":[{"retired_in":0,"description":"Puts English audio first and makes it the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en","enm"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English audio and full English subtitles first and makes them the defaults. Audio commentary comes last, and SDH and forced subtitles follow the full ones of their language.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English audio and full English subtitles first and makes them the defaults. SDH and forced subtitles follow the full ones of their language. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts English audio first and makes it the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default, then SDH ones. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "english-subtitles-only": {"name":"English Subtitles Only","present":"6e717ffcf571bc6234c5b8da8c0bf67be5b0a20649820f7c5d6b152a234126c0","forms":[{"retired_in":0,"description":"Keeps English subtitles, and those with no language, and removes the rest. A file with neither keeps all its subtitles.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["en","enm"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Keeps English subtitles, and those with no language, and removes the rest. A file with neither keeps all its subtitles.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "fill-missing-languages": {"name":"Fill Missing Languages","present":"f0aac4e201e0fb857995ba1d3cbe366dd9aaaf162ede4bdccab804794e38874b","forms":[{"retired_in":0,"description":"Gives video and audio tracks with no language the title's original language, and subtitles with none English.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"original_language"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"language":"en","mode":"language"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"original_language"},"names":{"mode":"leave"}}}}]},
    "flags-from-titles": {"name":"Flags from Titles","present":"47bf7adba13aa5df6768511b49caf072dac9df961c0f2fd452cca559be647199","forms":[{"retired_in":0,"description":"Sets the forced flag on subtitles whose title says Forced, Signs, or Songs, and the SDH flag on those whose title says SDH, CC, or HoH.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "original-english-only": {"name":"Original & English Only","present":"738543ae0f6878690f285a11130c41f2d9fcad57fdfe41b8ac2c725b8af6fc45","forms":[{"retired_in":0,"description":"Keeps audio and subtitles in the title's original language and in English, and tracks with no language, and removes the rest. Original audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of them keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["original","en","enm"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en","enm"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["original","en","enm"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm","original"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Keeps audio and subtitles in the title's original language and in English, and tracks with no language, and removes the rest. Original audio and full English subtitles come first and become the defaults. A file with none of them keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["original","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["original","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["original","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en","original"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Keeps audio and subtitles in the title's original language and in English, and tracks with no language, and removes the rest. Original audio and full English subtitles come first and become the defaults. Commentary and audio description come last. A file with none of them keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["original","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["original","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en","original"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Keeps audio and subtitles in the title's original language and in English, and tracks with no language, and removes the rest. Original audio comes first and becomes the default. Forced subtitles such as Signs come first, then full English subtitles, which become the default. Commentary and audio description come last. A file with none of them keeps all its tracks of that type.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"if_none_match":"keep_all","languages":["original","en"],"mode":"only","one_per_language":false,"remove_commentary":false,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]}]}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"if_none_match":"keep_all","keep_forced":false,"languages":["original","en"],"mode":"only","one_per_language":false,"remove_no_language":false,"remove_sdh":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","original"]},{"by":"sdh","direction":"last"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "original-language-first": {"name":"Original Language First","present":"ff971b2b124405905aeaa2a1384aba9b26f2c59a27a30fde2f6d08e7bf5a4754","forms":[{"retired_in":0,"description":"Puts audio in the title's original language first and makes the first audio track the default. Commentary and audio description come last, and subtitles stay as they are.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original"]}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "remove-commentary": {"name":"Remove Commentary","present":"88bdb23c7b9de043d33824af1452c5bbfcc23f03bc183ad5d2a048630ed67534","forms":[{"retired_in":0,"description":"Removes audio tracks that are flagged as commentary or say commentary in their title. A file whose audio is all commentary keeps it, and subtitles stay as they are.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"if_none_match":"keep_all","languages":[],"mode":"except","one_per_language":false,"remove_commentary":true,"remove_no_language":false},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "sdh-subtitles-first": {"name":"SDH Subtitles First","present":"e05db850253bb7df4f378313a00b8564596a3ed0f1107a1c5c34c54cf3e74062","forms":[{"retired_in":0,"description":"Puts forced subtitles such as Signs first, then English SDH subtitles, which become the default, then the other English subtitles. Commentary comes last.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en","enm"]},{"by":"sdh","direction":"first"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English SDH subtitles first and makes them the default. Other English subtitles follow, and forced ones come last in their language.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"first"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":1,"description":"Puts English SDH subtitles first and makes them the default. Other English subtitles follow, forced ones come last in their language, and commentary comes last of all.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"language","values":["en"]},{"by":"forced","direction":"last"},{"by":"sdh","direction":"first"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts forced subtitles such as Signs first, then English SDH subtitles, which become the default, then the other English subtitles. Commentary comes last.","recipe":{"audio":{"default":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"}},"custom_rules":[],"text":{"default":{"mode":"position","position":1},"forced":{"mode":"from_title"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"forced","direction":"first"},{"by":"language","values":["en"]},{"by":"sdh","direction":"first"}]},"sdh":{"mode":"from_title"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]},
    "stereo-first": {"name":"Stereo First","present":"fef47134050a7ea5736677ac1f9000ea593c53bafdf46bddfb91a080fe4ba313","forms":[{"retired_in":0,"description":"Puts the audio with the fewest channels first, such as stereo before surround, and makes the first audio track the default. The title's original language comes before English and the rest. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en","enm"]},{"by":"channels","direction":"ascending"}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}},{"retired_in":2,"description":"Puts the audio with the fewest channels first, such as stereo before surround, and makes the first audio track the default. The title's original language comes before English and the rest. Commentary and audio description come last.","recipe":{"audio":{"default":{"mode":"position","position":1},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"sort","rules":[{"by":"commentary","direction":"last"},{"by":"audio_description","direction":"last"},{"by":"language","values":["original","en"]},{"by":"channels","direction":"ascending"}]}},"custom_rules":[],"text":{"default":{"mode":"leave"},"forced":{"mode":"leave"},"keep":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"},"order":{"mode":"leave"},"sdh":{"mode":"leave"}},"version":2,"video":{"default":{"mode":"leave"},"missing_language":{"mode":"leave"},"names":{"mode":"leave"}}}}]}
}
JSON;

    /**
     * By starter ID: each name the starter had, the fingerprint of the starter as this version ships it,
     * and each form, `retired_in` as for {@see TRACKS}, with its description, modes, file extensions, and
     * conditions as the rule dialog of this version stores them, keys in order and every `id` left out.
     */
    private const string STARTERS = <<<'JSON'
{
    "atmos": {"names":["Atmos"],"present":"e616e4a3d2670dfd9b7ea5e5f6369ed9164ca7014ae99beea5594ea34344c903","forms":[{"retired_in":0,"description":"Tags a title with an audio track whose commercial name says Atmos.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @audio, @disc","conditions":[{"connector":"and","enabled":true,"field":"format_commercial_if_any","operator":"contains","source":"audio","values":["Atmos"]}]},{"retired_in":2,"description":"Tags a title with an audio track whose commercial name says Atmos.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"format_commercial_if_any","operator":"contains","source":"audio","values":["Atmos"]}]},{"retired_in":3,"description":"Tags a title with an audio track whose commercial name says Atmos.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @audio","conditions":[{"connector":"and","enabled":true,"field":"format_commercial_if_any","operator":"contains","source":"audio","values":["Atmos"]}]}]},
    "commentary-track": {"names":["Commentary Track"],"present":"d009442b83d18d83b1d5f3dcda3a609d4d3583505674eb00d724ae27bb991c6a","forms":[{"retired_in":0,"description":"Tags a title with an audio track named as a commentary.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"title","operator":"contains","source":"audio","values":["commentary"]}]},{"retired_in":2,"description":"Tags a title with an audio track named as a commentary.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"title","operator":"contains","source":"audio","values":["commentary"]}]},{"retired_in":3,"description":"Tags a title with an audio track named as a commentary.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"title","operator":"contains","source":"audio","values":["commentary"]}]}]},
    "dual-audio": {"names":["Dual Audio"],"present":"d1727f19bcb6ee1c66baa624300151c809cedee74bb3ad3d3e416a4073b87ea8","forms":[{"retired_in":0,"description":"Tags a title with a file holding audio in two languages or more.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"language_count","operator":"gte","source":"calc_audio","values":["2"]}]},{"retired_in":2,"description":"Tags a title with a file holding audio in two languages or more.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"language_count","operator":"gte","source":"calc_audio","values":["2"]}]},{"retired_in":3,"description":"Tags a title with a file holding audio in two languages or more.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"language_count","operator":"gte","source":"calc_audio","values":["2"]}]}]},
    "anime-by-folder": {"names":["Anime by Folder"],"present":"a400196b197ba7378e61bab42948ab7e610fcb749a2fc11fce400a932226b598","forms":[{"retired_in":0,"description":"Tags a title inside a folder named Anime, such as /media/Anime/Show. A folder whose name only holds the word, such as Animes or Anime-Dual, does not count.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"title_path","operator":"contains","source":"title","values":["/Anime/"]}]}]},
    "missing-episodes": {"names":["Missing Episodes"],"present":"5a9732431939d39b082c0fef9e7b09547fc83faaf1e19cc5ff0c9057126d8b6a","forms":[{"retired_in":0,"description":"Tags a series with a season that is missing episodes, and takes the tag off once it is complete.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"missing_entry_count","operator":"gt","source":"calc_volume","values":["0"]}]}]},
    "wrong-media-server-match": {"names":["Wrong Media Server Match","Wrong Plex Match"],"present":"ed942e1201684439396c8a99fbad4107bbf63a7cbb31434d56e5a2fbb2a3f94b","forms":[{"retired_in":0,"description":"Tags a series where a media server shows a file as another episode than the one its name says.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"or","enabled":true,"field":"shown_episode","operator":"eq","source":"plex_entry","values":["another"]},{"connector":"or","enabled":true,"field":"shown_episode","operator":"eq","source":"jellyfin_entry","values":["another"]},{"connector":"and","enabled":true,"field":"shown_episode","operator":"eq","source":"emby_entry","values":["another"]}]},{"retired_in":2,"description":"Tags a series where Plex shows a file as another episode than the one its name says.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"shown_episode","operator":"eq","source":"plex_entry","values":["another"]}]},{"retired_in":4,"description":"Tags a series where Plex shows a file as another episode than the one its name says.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"shown_episode","operator":"eq","source":"plex_entry","values":["another"]}]}]},
    "no-english-subtitles": {"names":["No English Subtitles"],"present":"1711db5698c6fafe369a645a3fb04ba95b712b75046a39c2a184abac19940829","forms":[{"retired_in":0,"description":"Tags a title with a video file or disc image that has no English subtitle track that is not forced. Every English tag counts, such as en-US, and so does a track whose Forced field is empty. A subtitle file, a cover image, or an album's music never decides a title.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"video_count","operator":"gte","source":"general","values":["1"]},{"connector":"and","enabled":true,"field":"language_normalized","operator":"eq","source":"text","track":"none","values":["EN"]},{"connector":"and","enabled":true,"field":"forced","operator":"neq","source":"text","track":"none","values":["1"]}]},{"retired_in":1,"description":"Tags a title none of whose files has an English subtitle track.","assignment_mode":"maintain","file_match_mode":"no_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"language","operator":"eq","source":"text","values":["en"]}]},{"retired_in":1,"description":"Tags a title none of whose files has an English subtitle track that is not forced. Every English tag counts, such as en, en-US, and en-GB, and a forced track does not, because it only covers the lines spoken in another language.","assignment_mode":"maintain","file_match_mode":"no_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"language_normalized","operator":"eq","source":"text","track":"same","values":["EN"]},{"connector":"or","enabled":true,"field":"forced","operator":"eq","source":"text","track":"same","values":["0"]},{"connector":"and","enabled":true,"field":"language_normalized","operator":"eq","source":"text","track":"same","values":["EN"]},{"connector":"and","enabled":true,"field":"forced","operator":"is_null","source":"text","track":"same","values":[]}]},{"retired_in":2,"description":"Tags a title with a video file that has no English subtitle track that is not forced. Every English tag counts, such as en-US and en-GB, and so does a track whose Forced field is empty. A forced track does not count, and an album is never tagged, because it has no video.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"video_count","operator":"gte","source":"general","values":["1"]},{"connector":"and","enabled":true,"field":"language_normalized","operator":"eq","source":"text","track":"none","values":["EN"]},{"connector":"and","enabled":true,"field":"forced","operator":"neq","source":"text","track":"none","values":["1"]}]},{"retired_in":3,"description":"Tags a title with a video file that has no English subtitle track that is not forced. Every English tag counts, such as en-US, and so does a track whose Forced field is empty. The rule looks only at video files, so a subtitle file, a cover image, or the music of an album never decides a title.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"video_count","operator":"gte","source":"general","values":["1"]},{"connector":"and","enabled":true,"field":"language_normalized","operator":"eq","source":"text","track":"none","values":["EN"]},{"connector":"and","enabled":true,"field":"forced","operator":"neq","source":"text","track":"none","values":["1"]}]}]},
    "4k": {"names":["4K"],"present":"c55e757d329374415eace6651ff1b2d090f849658b4de285d53fad8bf213343a","forms":[{"retired_in":0,"description":"Tags a title with a video track at least 3840 pixels wide, leaving out cover art.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"width","operator":"gte","source":"video","track":"same","values":["3840"]},{"connector":"and","enabled":true,"field":"format","operator":"neq","source":"video","track":"same","values":["PNG","V_MJPEG","JPEG"]}]},{"retired_in":2,"description":"Tags a title with a video track at least 3840 pixels wide, leaving out cover art.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"width","operator":"gte","source":"video","track":"same","values":["3840"]},{"connector":"and","enabled":true,"field":"format","operator":"neq","source":"video","track":"same","values":["PNG","V_MJPEG","JPEG"]}]},{"retired_in":3,"description":"Tags a title with a video track at least 3840 pixels wide, leaving out cover art.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"width","operator":"gte","source":"video","track":"same","values":["3840"]},{"connector":"and","enabled":true,"field":"format","operator":"neq","source":"video","track":"same","values":["PNG","V_MJPEG","JPEG"]}]}]},
    "dolby-vision": {"names":["Dolby Vision"],"present":"69b49ee124d68c048a9d8913bd05d3e8fd7ab2fb2b3070af1c5f3dbbe47ac2ab","forms":[{"retired_in":0,"description":"Tags a title with a video track whose HDR format is Dolby Vision.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["Dolby Vision"]}]},{"retired_in":2,"description":"Tags a title with a video track whose HDR format is Dolby Vision.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["Dolby Vision"]}]},{"retired_in":3,"description":"Tags a title with a video track whose HDR format is Dolby Vision.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["Dolby Vision"]}]}]},
    "hdr10": {"names":["HDR10+"],"present":"290abc8436aad89da4d79f9280c46a8a3385399b598d9493b9d41d76d9728bb0","forms":[{"retired_in":0,"description":"Tags a title with a video track carrying HDR10+ metadata, which MediaInfo names SMPTE ST 2094 App 4.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["SMPTE ST 2094 App 4"]}]},{"retired_in":2,"description":"Tags a title with a video track carrying HDR10+ metadata, which MediaInfo names SMPTE ST 2094 App 4.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["SMPTE ST 2094 App 4"]}]},{"retired_in":3,"description":"Tags a title with a video track carrying HDR10+ metadata, which MediaInfo names SMPTE ST 2094 App 4.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"hdr_format","operator":"contains","source":"video","values":["SMPTE ST 2094 App 4"]}]}]},
    "low-bitrate-1080p": {"names":["Low Bitrate 1080p"],"present":"021469e343f9e8263b842a2fa79bcc47aaa36d9071557861616c5d6c491b7a92","forms":[{"retired_in":0,"description":"Tags a title with a 1080p video track under 2 Mbps.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video, @disc","conditions":[{"connector":"and","enabled":true,"field":"resolution","operator":"eq","source":"video","track":"same","values":["1080p"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"lt","source":"video","track":"same","values":["2Mbps"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"gt","source":"video","track":"same","values":["0"]}]},{"retired_in":2,"description":"Tags a title with a 1080p video track under 2 Mbps.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"resolution","operator":"eq","source":"video","track":"same","values":["1080p"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"lt","source":"video","track":"same","values":["2Mbps"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"gt","source":"video","track":"same","values":["0"]}]},{"retired_in":3,"description":"Tags a title with a 1080p video track under 2 Mbps.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"resolution","operator":"eq","source":"video","track":"same","values":["1080p"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"lt","source":"video","track":"same","values":["2Mbps"]},{"connector":"and","enabled":true,"field":"bit_rate","operator":"gt","source":"video","track":"same","values":["0"]}]}]},
    "remux-by-file-name": {"names":["Remux by File Name"],"present":"714b69677728a749e83aa491c0a45a859c65433538e3c22089b93c52d6c8cef1","forms":[{"retired_in":0,"description":"Tags a title with a file whose name says remux.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"@video","conditions":[{"connector":"and","enabled":true,"field":"filename","operator":"contains","source":"file","values":["remux"]}]},{"retired_in":2,"description":"Tags a title with a file whose name says remux.","assignment_mode":"maintain","file_match_mode":"any_file","file_extensions":"","conditions":[{"connector":"and","enabled":true,"field":"filename","operator":"contains","source":"file","values":["remux"]}]}]}
}
JSON;

    public function targetVersion(): int
    {
        return 352;
    }

    public function describe(): string
    {
        return 'Noting which saved copies of track templates and starter rules nobody changed, so that each one follows its template';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin noting the templates of the saved track presets and rules: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $ddl->addColumnIfMissing('task_presets', 'template_json', "TEXT NOT NULL DEFAULT ''");
        $ddl->addColumnIfMissing('tag_definitions', 'template_json', "TEXT NOT NULL DEFAULT ''");
        $counts = $this->note(new SqliteStatementRunner($db, $logger), $category);
        if ($counts->isFailure()) {
            $db->exec('ROLLBACK');

            return $counts;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the templates of the saved track presets and rules: ' . $error)->withCategory($category);
        }
        ['tracks' => $tracks, 'rules' => $rules] = $counts->getValue();
        if ($tracks + $rules > 0) {
            $logger->info(sprintf(
                'Saved copies that follow their template from now on: %s and %s.',
                CountFormatter::withNoun($tracks, 'Edit Tracks preset', 'Edit Tracks presets'),
                CountFormatter::withNoun($rules, 'Auto Tagging rule', 'Auto Tagging rules'),
            ), $category);
        }

        return Result::success('Every unchanged copy of a track template and a starter rule follows its template.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Gives each unchanged copy its record and drops the two settings, counting the presets and the rules
     * that follow.
     *
     * @return Result<array{tracks: int, rules: int}>
     */
    private function note(SqliteStatementRunner $runner, string $category): Result
    {
        $versions = $runner->fetchAll(
            'SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN (:tracks, :starters) AND deleted_at IS NULL',
            [':tracks' => [self::TRACK_VERSION, SQLITE3_TEXT], ':starters' => [self::STARTER_VERSION, SQLITE3_TEXT]],
            'Read how far the copies were upgraded',
            $category,
        );
        if ($versions->isFailure()) {
            return Result::databaseFailure($versions->getMessage())->withCategory($category);
        }
        $reached = [self::TRACK_VERSION => 0, self::STARTER_VERSION => 0];
        foreach ($versions->getValue() as $row) {
            $reached[RowCast::string($row['setting_key'] ?? null)] = (int) RowCast::string($row['setting_value'] ?? null);
        }
        $tracks = $this->noteTracks($runner, $reached[self::TRACK_VERSION], $category);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $rules = $this->noteRules($runner, $reached[self::STARTER_VERSION], $category);
        if ($rules->isFailure()) {
            return $rules;
        }
        $dropped = $runner->execute(
            'DELETE FROM app_settings WHERE setting_key IN (:tracks, :starters)',
            [':tracks' => [self::TRACK_VERSION, SQLITE3_TEXT], ':starters' => [self::STARTER_VERSION, SQLITE3_TEXT]],
            'Drop the versions of the upgraded copies',
            $category,
        );
        if ($dropped->isFailure()) {
            return Result::databaseFailure($dropped->getMessage())->withCategory($category);
        }

        return Result::successWithArray(['tracks' => $tracks->getValue(), 'rules' => $rules->getValue()], 'Noted the templates of the saved track presets and rules.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<int> */
    private function noteTracks(SqliteStatementRunner $runner, int $reached, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, preset_name, description, options_json FROM task_presets WHERE task_key = :key AND builtin_key IS NULL AND template_json = '' ORDER BY id",
            [':key' => [self::EDIT_TRACKS, SQLITE3_TEXT]],
            'Read the Edit Tracks presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }
        $templates = self::decoded(self::TRACKS);
        $noted = 0;
        foreach ($read->getValue() as $row) {
            $name = RowCast::string($row['preset_name'] ?? null);
            $description = trim(RowCast::string($row['description'] ?? null));
            $options = Json::decodeValue(RowCast::string($row['options_json'] ?? null), $problem);
            // Templates' import writes the recipe alone, so any other option is one a person set.
            $recipe = is_array($options) && array_keys($options) === ['track_recipe'] && is_array($options['track_recipe'])
                ? self::comparable($options['track_recipe'])
                : null;
            if (!is_array($options) || $recipe === null) {
                continue;
            }
            $record = self::trackRecord($templates, $recipe, $description, $name, $reached);
            if ($record === null) {
                continue;
            }
            [$template, $language, $present, $templateName] = $record;
            $saved = V349TemplateCopiesFollowTheirTemplate::fingerprint(['config' => $options, 'description' => RowCast::string($row['description'] ?? null), 'name' => $name]);
            $written = self::write($runner, 'task_presets', RowCast::int($row['id'] ?? null), [
                'template' => $template,
                'template_fingerprint' => $present ?? $saved,
                'saved_fingerprint' => $saved,
                'template_name' => $templateName,
            ] + ($language === self::ENGLISH ? [] : ['language' => $language]), $category);
            if ($written->isFailure()) {
                return $written;
            }
            $noted++;
        }

        return Result::successWithInt($noted, 'Noted the track template copies.', LogLevel::Debug);
    }

    /** @return Result<int> */
    private function noteRules(SqliteStatementRunner $runner, int $reached, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json FROM tag_definitions WHERE kind = 'rule' AND template_json = '' ORDER BY id",
            [],
            'Read the Auto Tagging rules',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }
        $starters = self::decoded(self::STARTERS);
        $noted = 0;
        foreach ($read->getValue() as $row) {
            $name = trim(RowCast::string($row['name'] ?? null));
            $config = Json::decodeValue(RowCast::string($row['config_json'] ?? null), $problem);
            if (!is_array($config)) {
                continue;
            }
            $match = self::starterOf($starters, $config, $name, $reached);
            if ($match === null) {
                continue;
            }
            [$starter, $present, $starterName] = $match;
            $saved = V349TemplateCopiesFollowTheirTemplate::fingerprint(['config' => $config, 'description' => '', 'name' => RowCast::string($row['name'] ?? null)]);
            $written = self::write($runner, 'tag_definitions', RowCast::int($row['id'] ?? null), [
                'template' => $starter,
                'template_fingerprint' => $present ?? $saved,
                'saved_fingerprint' => $saved,
                'template_name' => $starterName,
            ], $category);
            if ($written->isFailure()) {
                return $written;
            }
            $noted++;
        }

        return Result::successWithInt($noted, 'Noted the starter rule copies.', LogLevel::Debug);
    }

    /**
     * The template a copy holds a form of, the language it was written for, the fingerprint of the template
     * as this version ships it when the copy holds the present form, and the template's name as Templates
     * wrote it for that language, without the number a second copy takes, or null for a preset that holds
     * no form of a template.
     *
     * @param array<string, mixed> $templates
     * @param array<array-key, mixed> $recipe
     * @return array{0: string, 1: string, 2: ?string, 3: string}|null
     */
    private static function trackRecord(array $templates, array $recipe, string $description, string $name, int $reached): ?array
    {
        $codes = [self::ENGLISH];
        foreach (self::languagesOf($recipe) as $code) {
            if (is_string($code) && $code !== self::ENGLISH && $code !== self::BESIDE_ENGLISH && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D', $code) === 1 && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        foreach ($templates as $id => $template) {
            $template = Cast::toStringKeyedArray($template);
            $templateName = Cast::toString($template['name'] ?? null);
            foreach (Cast::toList($template['forms'] ?? null) as $form) {
                $form = Cast::toStringKeyedArray($form);
                $formDescription = Cast::toString($form['description'] ?? null);
                $retired = Cast::toInt($form['retired_in'] ?? null);
                if ($retired !== 0 && $retired <= $reached) {
                    continue;
                }
                $formRecipe = Cast::toStringKeyedArray($form['recipe'] ?? null);
                $namesEnglish = in_array(self::ENGLISH, self::languagesOf($formRecipe), true);
                foreach ($codes as $code) {
                    $swaps = $code !== self::ENGLISH && $namesEnglish && !in_array($code, self::languagesOf($formRecipe), true);
                    if ($code !== self::ENGLISH && !$swaps) {
                        continue;
                    }
                    $written = $swaps ? self::mapLanguages($formRecipe, static fn(mixed $value): mixed => $value === self::ENGLISH || $value === self::BESIDE_ENGLISH ? $code : $value) : $formRecipe;
                    if ($written !== $recipe) {
                        continue;
                    }
                    $sameText = $swaps
                        ? self::sameLanguage($formDescription, $description, $templateName, $name)
                        : $formDescription === $description && self::isNameOrNumbered($templateName, $name);
                    if (!$sameText) {
                        continue;
                    }

                    return [(string) $id, $code, $retired === 0 ? Cast::toString($template['present'] ?? null) : null, $swaps ? (string) preg_replace('/ \(\d+\)$/Du', '', $name) : $templateName];
                }
            }
        }

        return null;
    }

    /**
     * The starter a rule holds a form of, the starter's fingerprint as this version ships it when the rule
     * holds the present form, and the starter's name that the rule's name is, or null for a rule that holds
     * no form of a starter.
     *
     * @param array<string, mixed> $starters
     * @param array<array-key, mixed> $config
     * @return array{0: string, 1: ?string, 2: string}|null
     */
    private static function starterOf(array $starters, array $config, string $name, int $reached): ?array
    {
        $conditions = is_array($config['conditions'] ?? null) ? self::comparable($config['conditions']) : null;
        $description = trim(is_string($config['description'] ?? null) ? $config['description'] : '');
        foreach ($starters as $id => $starter) {
            $starter = Cast::toStringKeyedArray($starter);
            foreach (Cast::toList($starter['forms'] ?? null) as $form) {
                $form = Cast::toStringKeyedArray($form);
                $retired = Cast::toInt($form['retired_in'] ?? null);
                if (($retired !== 0 && $retired <= $reached)
                    || ($config['assignment_mode'] ?? null) !== ($form['assignment_mode'] ?? null)
                    || ($config['file_match_mode'] ?? null) !== ($form['file_match_mode'] ?? null)
                    || ($config['file_extensions'] ?? '') !== ($form['file_extensions'] ?? null)
                    || $conditions !== ($form['conditions'] ?? null)
                    || ($description !== '' && $description !== ($form['description'] ?? null))) {
                    continue;
                }
                foreach (Cast::toList($starter['names'] ?? null) as $starterName) {
                    // A second copy of a starter takes its name with the next number.
                    if (is_string($starterName) && preg_match('/^' . preg_quote($starterName, '/') . '( \d+)?$/D', $name) === 1) {
                        return [(string) $id, $retired === 0 ? Cast::toString($starter['present'] ?? null) : null, $starterName];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Whether a copy's description and name are the template's written for one language, which
     * Templates names wherever the template names English, as "English" and as "english".
     */
    private static function sameLanguage(string $templateDescription, string $description, string $templateName, string $name): bool
    {
        $fromDescription = self::languageIn($templateDescription, $description, false);
        $fromName = self::languageIn($templateName, $name, true);
        if ($fromDescription === null || $fromName === null) {
            return false;
        }
        $upper = array_values(array_unique(array_filter([$fromDescription['upper'], $fromName['upper']], 'is_string')));
        $lower = array_values(array_unique(array_filter([$fromDescription['lower'], $fromName['lower']], 'is_string')));

        return count($upper) <= 1 && count($lower) <= 1
            && ($upper === [] || $lower === [] || mb_strtolower($upper[0]) === $lower[0]);
    }

    /**
     * What a text written for one language names where `$english` names English, the capitalized and
     * the lowercase name each null when `$english` has no such place, or null when `$written` is no
     * such text. A name may end in the number a second copy takes.
     *
     * @return array{upper: ?string, lower: ?string}|null
     */
    private static function languageIn(string $english, string $written, bool $numbered): ?array
    {
        $parts = preg_split('/\b(English|english)\b/', $english, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return null;
        }
        $pattern = '';
        foreach ($parts as $index => $part) {
            $pattern .= $index % 2 === 0 ? preg_quote($part, '/') : '(.+?)';
        }
        if (preg_match('/^' . $pattern . ($numbered ? '( \(\d+\))?' : '') . '$/Du', $written, $found) !== 1) {
            return null;
        }
        $named = ['upper' => [], 'lower' => []];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $named[$part === 'English' ? 'upper' : 'lower'][] = $found[intdiv($index + 1, 2)] ?? '';
            }
        }
        $upper = array_values(array_unique($named['upper']));
        $lower = array_values(array_unique($named['lower']));
        if (count($upper) > 1 || count($lower) > 1) {
            return null;
        }

        return ['upper' => $upper[0] ?? null, 'lower' => $lower[0] ?? null];
    }

    /** Whether a copy has the template's name, with or without the number a second copy takes. */
    private static function isNameOrNumbered(string $template, string $name): bool
    {
        return preg_match('/^' . preg_quote($template, '/') . '( \(\d+\))?$/Du', $name) === 1;
    }

    /**
     * Every language a recipe names, as the track templates of this version write them.
     *
     * @param array<array-key, mixed> $recipe
     * @return list<mixed>
     */
    private static function languagesOf(array $recipe): array
    {
        $found = [];
        self::mapLanguages($recipe, static function (mixed $value) use (&$found): mixed {
            if (is_string($value)) {
                $found[] = $value;
            }

            return $value;
        });

        return $found;
    }

    /**
     * The recipe with every language it names passed through `$map`, as Templates of this version writes a
     * template for another language, each list keeping a language once.
     *
     * @param array<array-key, mixed> $recipe
     * @param \Closure(mixed): mixed $map
     * @return array<array-key, mixed>
     */
    private static function mapLanguages(array $recipe, \Closure $map): array
    {
        $list = static function (array $values) use ($map): array {
            $mapped = [];
            foreach ($values as $value) {
                $value = $map($value);
                if (!in_array($value, $mapped, true)) {
                    $mapped[] = $value;
                }
            }

            return $mapped;
        };
        foreach (['audio', 'text', 'video'] as $kind) {
            if (!is_array($recipe[$kind] ?? null)) {
                continue;
            }
            $type = $recipe[$kind];
            if (is_array($type['keep'] ?? null) && is_array($type['keep']['languages'] ?? null)) {
                $type['keep']['languages'] = $list($type['keep']['languages']);
            }
            if (is_array($type['order'] ?? null) && is_array($type['order']['rules'] ?? null)) {
                $type['order']['rules'] = array_map(static function (mixed $rule) use ($list): mixed {
                    if (is_array($rule) && ($rule['by'] ?? '') === 'language' && is_array($rule['values'] ?? null)) {
                        $rule['values'] = $list($rule['values']);
                    }

                    return $rule;
                }, $type['order']['rules']);
            }
            foreach (['default', 'missing_language'] as $setting) {
                if (is_array($type[$setting] ?? null) && isset($type[$setting]['language'])) {
                    $type[$setting]['language'] = $map($type[$setting]['language']);
                }
            }
            $recipe[$kind] = $type;
        }
        if (is_array($recipe['custom_rules'] ?? null)) {
            $recipe['custom_rules'] = array_map(static function (mixed $rule) use ($map): mixed {
                if (!is_array($rule)) {
                    return $rule;
                }
                $rule['match'] = self::mapConditions($rule['match'] ?? [], $map);
                if (is_array($rule['edits'] ?? null) && is_array($rule['edits']['language'] ?? null) && isset($rule['edits']['language']['value'])) {
                    $rule['edits']['language']['value'] = $map($rule['edits']['language']['value']);
                }

                return $rule;
            }, $recipe['custom_rules']);
        }

        return $recipe;
    }

    /** @param \Closure(mixed): mixed $map */
    private static function mapConditions(mixed $node, \Closure $map): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (is_array($node['children'] ?? null)) {
            $node['children'] = array_map(static fn(mixed $child): mixed => self::mapConditions($child, $map), $node['children']);

            return $node;
        }
        $comparesAField = str_ends_with(is_string($node['operator'] ?? null) ? $node['operator'] : '', '_field');
        if (in_array($node['field'] ?? '', ['language', 'file_original_language'], true) && isset($node['value']) && !$comparesAField) {
            $node['value'] = is_array($node['value']) ? array_map($map, $node['value']) : $map($node['value']);
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $record
     * @return Result<null>
     */
    private static function write(SqliteStatementRunner $runner, string $table, int $id, array $record, string $category): Result
    {
        $written = $runner->execute(
            /* sql-identifier: $table is one of two literal table names */
            'UPDATE ' . $table . " SET template_json = :record WHERE id = :id AND template_json = ''",
            [':record' => [Json::encodeValue($record) ?? '', SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'Note the template of a saved copy',
            $category,
        );

        return $written->isFailure()
            ? Result::databaseFailure($written->getMessage())->withCategory($category)
            : Result::success('Noted.', LogLevel::Debug);
    }

    /** @return array<string, mixed> */
    private static function decoded(string $json): array
    {
        return Cast::toStringKeyedArray(Json::decodeValue($json, $problem));
    }

    /**
     * A stored recipe or list of conditions with its keys in order and every `id` left out, which the save
     * gives each custom rule and condition anew.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function comparable(array $value): array
    {
        unset($value['id']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $part): mixed => is_array($part) ? self::comparable($part) : $part, $value);
    }
}
