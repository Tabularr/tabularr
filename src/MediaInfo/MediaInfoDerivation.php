<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MusicTagNormalizer;

/**
 * Works out the values Tabularr stores from a MediaInfo read rather than reads, and keeps the version
 * of the rules that works them out, so a fix of a rule is a new {@see VERSION} and needs no schema
 * step.
 *
 * The values are a file's length, frame count, and overall bitrate counted from the start of its
 * clock and each video and audio track's start and length taken from its source
 * ({@see LateClockLength}), the bitrate of each video track and where it comes from
 * ({@see VideoBitrate}), each track's language as a two-letter code, whether an audio track carries
 * ReplayGain, an Opus track's bitrate mode, which its encoder options give where MediaInfo gives
 * none, and the music tags of a song, which {@see MusicTagNormalizer} works out of the tags
 * MediaInfo gave in its dialects. Every read goes through {@see derive()}, and the background runner's
 * MediaInfoDerivationDuty works out again, through {@see again()}, every file whose general row
 * stamps an older version. A track count MediaInfo leaves out is 0 as the read takes it, not by a
 * rule here, because a change of what a count of none means changes the saved rules that ask for it,
 * which a schema step rewrites.
 *
 * Where a rule puts its value in place of MediaInfo's own, the row keeps MediaInfo's value in its
 * `given_json`, which holds only the fields a rule changed, so the next version works from what
 * MediaInfo gave and never from what an earlier rule made of it. A row stored before Tabularr kept
 * MediaInfo's own values has a
 * general row whose `given_json` is NULL, and its values are taken as MediaInfo's, except that one
 * whose length rule already ran, a row of version 1 or later whose file starts late, keeps the
 * lengths it has, because its own are lost and the rule would take the start off twice.
 *
 * A version may also move a value a stored row keeps elsewhere into its own column, as version 2
 * moves the common video and audio fields a read before step 192 kept in `misc_json`, which needs
 * no read and no schema step, see {@see PROMOTED}.
 *
 * {@see CHANGED} names the columns each version's rules changed, so a file whose stamp is older waits
 * only for those columns and its other values are current. A filter, a tag rule, and a Folder view
 * count leave such a file out of a condition on a waiting column, and a column shows its value
 * faded, as {@see WaitingMediaInfo} says.
 */
final class MediaInfoDerivation
{
    /** The version of the rules every read stores, which a fix of a rule raises with a new entry in {@see CHANGED}. */
    public const int VERSION = 5;

    /**
     * The columns each version's rules changed, by table. Version 1 holds every value the rules work
     * out, because a row stored before a version was kept may hold the values of any earlier rule.
     */
    public const array CHANGED = [
        1 => [
            'mediainfo_general_tracks' => ['duration', 'overall_bit_rate', 'frame_count'],
            'mediainfo_video_tracks'   => ['delay', 'delay_source', 'duration', 'frame_count', 'language_normalized', 'bit_rate_figure', 'bit_rate_figure_source'],
            'mediainfo_audio_tracks'   => ['delay', 'delay_source', 'duration', 'language_normalized', 'has_replay_gain'],
            'mediainfo_text_tracks'    => ['duration', 'language_normalized'],
        ],
        // An Opus track's bitrate mode from its encoder options, and the fields a read before step 192
        // kept in misc_json, which move into their columns. A filter names the encoder settings by the
        // field and the table holds them by their shared string's id, so both names are listed.
        2 => [
            'mediainfo_video_tracks' => ['bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop', 'misc', 'misc_json'],
            'mediainfo_audio_tracks' => ['bit_rate_mode', 'bit_rate_minimum', 'encoded_library_settings', 'encoded_library_settings_id', 'misc', 'misc_json'],
        ],
        // The bitrate mode of an Opus track in an Ogg file, whose encoder options are on the General track.
        3 => [
            'mediainfo_audio_tracks' => ['bit_rate_mode'],
        ],
        // The bitrate mode of an Opus track whose encoder options are opusenc's and name no mode,
        // which is opusenc's default, a variable bitrate.
        4 => [
            'mediainfo_audio_tracks' => ['bit_rate_mode'],
        ],
        // The music tags, which the rules work out from the tags MediaInfo gave, kept in the music
        // row's `given_json`, and for a row stored before that from the values it holds.
        5 => [
            'mediainfo_music_tags' => ['album', 'album_performer', 'album_performer_sort', 'track_title', 'track_position', 'track_position_total',
                'part_position', 'part_position_total', 'performer', 'performer_sort', 'composer', 'composer_sort', 'conductor', 'lyricist', 'arranger',
                'producer', 'mixer', 'remixer', 'label', 'genre', 'recorded_date', 'original_released_date', 'original_year', 'work', 'isrc', 'barcode',
                'catalog_number', 'media', 'script', 'release_status', 'release_country', 'release_type', 'cover', 'cover_type', 'cover_mime',
                'musicbrainz_artist_id', 'musicbrainz_album_artist_id', 'musicbrainz_release_id', 'musicbrainz_release_group_id',
                'musicbrainz_recording_id', 'musicbrainz_track_id', 'musicbrainz_work_id', 'musicbrainz_disc_id', 'musicbrainz_original_artist_id',
                'musicbrainz_original_album_id', 'disc_subtitle', 'acoustid_id'],
        ],
    ];

    /**
     * The fields step 192 gave columns of their own, by table, each property with the MediaInfo field
     * a read before that step kept in `misc_json` and the type of its column. {@see again()} moves each
     * such field into its column, because a read since the step fills the column and leaves the field
     * out of `misc_json`.
     */
    private const array PROMOTED = [
        'mediainfo_video_tracks' => [
            'bitRateMode'           => ['BitRate_Mode', 'string'],
            'bitRateMaximum'        => ['BitRate_Maximum', 'int'],
            'bitRateNominal'        => ['BitRate_Nominal', 'int'],
            'bufferSize'            => ['BufferSize', 'int'],
            'frameRateModeOriginal' => ['FrameRate_Mode_Original', 'string'],
            'frameRateOriginal'     => ['FrameRate_Original', 'float'],
            'storedWidth'           => ['Stored_Width', 'int'],
            'storedHeight'          => ['Stored_Height', 'int'],
            'formatSettingsGop'     => ['Format_Settings_GOP', 'string'],
        ],
        'mediainfo_audio_tracks' => [
            'bitRateMinimum'         => ['BitRate_Minimum', 'int'],
            'encodedLibrarySettings' => ['Encoded_Library_Settings', 'string'],
        ],
    ];

    /** The options of an Opus encoder that set a variable bitrate, and those that set a constant one. */
    private const array OPUS_VARIABLE = ['--cvbr', '--vbr', '--cabr'];

    private const array OPUS_CONSTANT = ['--ccbr', '--hard-cbr'];

    /**
     * The long options opusenc's manual lists, which opusenc writes into the encoder options of
     * what it encodes, so options made only of these are opusenc's, and opusenc encodes with a
     * variable bitrate when they name no mode.
     */
    private const array OPUSENC_OPTIONS = [
        '--help', '--help-picture', '--version', '--license', '--quiet',
        '--bitrate', '--vbr', '--cvbr', '--hard-cbr', '--music', '--speech', '--comp', '--framesize', '--expect-loss',
        '--downmix-mono', '--downmix-stereo', '--no-phase-inv', '--max-delay',
        '--title', '--artist', '--album', '--tracknumber', '--genre', '--date', '--comment', '--picture', '--padding',
        '--discard-comments', '--discard-pictures',
        '--raw', '--raw-bits', '--raw-rate', '--raw-chan', '--raw-endianness', '--ignorelength',
        '--serial', '--save-range', '--set-ctl-int',
    ];

    /** The key of `given_json` that keeps the ReplayGain_Gain MediaInfo gave an audio track, which the ReplayGain flag reads and no column holds. */
    public const string REPLAY_GAIN_KEY = 'ReplayGain_Gain';

    /** The tags of an audio track's extra fields that say it carries ReplayGain or its EBU R 128 equivalent. */
    public const array REPLAY_GAIN_TAGS = ['REPLAYGAIN_GAIN', 'replaygain_track_gain', 'replaygain_album_gain', 'R128_TRACK_GAIN', 'R128_ALBUM_GAIN'];

    /** The columns whose value a rule puts in place of MediaInfo's own, by table, with the property that holds each. */
    private const array IN_PLACE = [
        'mediainfo_general_tracks' => ['duration' => 'duration', 'overall_bit_rate' => 'overallBitRate', 'frame_count' => 'frameCount'],
        'mediainfo_video_tracks'   => ['delay' => 'delay', 'delay_source' => 'delaySource', 'duration' => 'duration', 'frame_count' => 'frameCount'],
        'mediainfo_audio_tracks'   => ['delay' => 'delay', 'delay_source' => 'delaySource', 'duration' => 'duration', 'bit_rate_mode' => 'bitRateMode'],
        'mediainfo_text_tracks'    => ['duration' => 'duration'],
    ];

    /**
     * The record a read stores: `$given` as MediaInfo or ffprobe gave it, with every value the rules
     * work out, the version of those rules, and MediaInfo's own value of each field a rule changed.
     */
    public static function derive(MediaInfoRecord $given): MediaInfoRecord
    {
        return self::workOut($given, true, []);
    }

    /**
     * The record `$stored` holds once the present rules work it out again from MediaInfo's own values,
     * which its rows keep where a rule changed them, for a file whose stamp is older than {@see VERSION}.
     * A task reads it before it judges such a file, and the duty stores it.
     */
    public static function again(MediaInfoRecord $stored): MediaInfoRecord
    {
        $general = $stored->general;
        if ($general === null) {
            return $stored;
        }
        $known = $general->given !== null;
        // A row whose length rule already ran without keeping MediaInfo's own lengths keeps them when
        // its file starts late, because the rule would take the start off a second time.
        $lateClock = $known || $general->derivationVersion === 0 || !LateClockLength::startsLate($stored);
        $restored = new MediaInfoRecord(
            general    : $general->withDerived(self::givenValues('mediainfo_general_tracks', $general->given ?? [])),
            videoTracks: array_map(static fn(MediaInfoVideo $track): MediaInfoVideo => $track->withDerived([
                ...self::promoted('mediainfo_video_tracks', $track),
                ...self::givenValues('mediainfo_video_tracks', $track->given),
            ]), $stored->videoTracks),
            audioTracks: array_map(static fn(MediaInfoAudio $track): MediaInfoAudio => $track->withDerived([
                ...self::promoted('mediainfo_audio_tracks', $track),
                ...self::givenValues('mediainfo_audio_tracks', $track->given),
                // A row stored before Tabularr kept ReplayGain_Gain keeps the flag that value gave it.
                'given' => !$known && $track->hasReplayGain === true && !array_key_exists(self::REPLAY_GAIN_KEY, $track->given)
                    ? [...$track->given, self::REPLAY_GAIN_KEY => '']
                    : $track->given,
            ]), $stored->audioTracks),
            textTracks : array_map(static fn(MediaInfoText $track): MediaInfoText => $track->withDerived(self::givenValues('mediainfo_text_tracks', $track->given)), $stored->textTracks),
            music      : $stored->music,
        );

        return self::workOut($restored, $lateClock, $general->given ?? []);
    }

    /**
     * The version whose rules last changed `$column` of `$table`, or 0 when no rule works it out, so a
     * file waits for the column while its stamp is below that version.
     */
    public static function lastChanged(string $table, string $column): int
    {
        $last = 0;
        foreach (self::CHANGED as $version => $tables) {
            if (in_array($column, $tables[$table] ?? [], true)) {
                $last = max($last, $version);
            }
        }

        return $last;
    }

    /**
     * Whether the file `$fileId` names waits for `$column` of `$table`: its general row stamps a
     * version below the one that last changed the column, or, with `$read`, a value of it waits for a
     * read MediaInfo does not make, as the bitrate figure waits for the program that wrote the file's
     * statistics tags. Null for a column no rule works out and that waits for no read.
     *
     * The test first asks whether any file waits, which SQLite answers once for the statement from an
     * index, so while none waits it reads no file's row and a query costs what it did.
     */
    public static function waitsSql(string $table, string $column, string $fileId, bool $read = false): ?string
    {
        $version = self::lastChanged($table, $column);
        $terms = [];
        if ($version > 0) {
            $terms[] = 'derivation_version < ' . $version;
        }
        if ($read) {
            $terms[] = 'waits_for_read = 1';
        }
        if ($terms === []) {
            return null;
        }
        $any = implode(' OR ', array_map(static fn(string $term): string => 'EXISTS (SELECT 1 FROM mediainfo_general_tracks WHERE ' . $term . ')', $terms));
        $file = implode(' OR ', array_map(static fn(string $term): string => '_wait.' . $term, $terms));

        return '((' . $any . ') AND EXISTS (SELECT 1 FROM mediainfo_general_tracks _wait WHERE _wait.media_file_id = ' . $fileId . ' AND (' . $file . ')))';
    }

    /**
     * @param array<string, mixed> $generalGiven MediaInfo's own values of the general row that the restored record holds again.
     */
    private static function workOut(MediaInfoRecord $given, bool $lateClock, array $generalGiven): MediaInfoRecord
    {
        $generalOf = $given->general;
        $languages = new LanguageUtils();
        $builder = new MediaInfoRecordBuilder();
        if ($generalOf !== null) {
            $builder->setGeneral($generalOf);
        }
        $builder->setVideoTracks(array_map(static fn(MediaInfoVideo $track): MediaInfoVideo => $track->withDerived([
            'languageNormalized' => self::code($track->language, $languages),
        ]), $given->videoTracks));
        // An Ogg file keeps its comments on the General track, so with one audio track they are its own.
        $fileOptions = count($given->audioTracks) === 1 ? Cast::toStringOrNull($generalOf?->extra['ENCODER_OPTIONS'] ?? null) : null;
        $builder->setAudioTracks(array_map(static fn(MediaInfoAudio $track): MediaInfoAudio => $track->withDerived([
            'languageNormalized' => self::code($track->language, $languages),
            'hasReplayGain'      => self::carriesReplayGain($track) ?: null,
            'bitRateMode'        => self::bitRateMode($track, $fileOptions),
        ]), $given->audioTracks));
        $builder->setTextTracks(array_map(static fn(MediaInfoText $track): MediaInfoText => $track->withDerived([
            'languageNormalized' => self::code($track->language, $languages),
        ]), $given->textTracks));
        $builder->setMusic(self::music($given->music));
        if ($lateClock) {
            LateClockLength::apply($builder);
        }
        $worked = $builder->build();
        $general = $worked->general;

        return new MediaInfoRecord(
            general    : $general === null || $generalOf === null ? null : $general->withDerived([
                'derivationVersion' => self::VERSION,
                'waitsForRead'      => VideoBitrate::needsStatisticsWriter($worked),
                'given'             => self::changed('mediainfo_general_tracks', $generalOf, $general, $generalGiven),
            ]),
            videoTracks: array_map(static function (MediaInfoVideo $track) use ($given, $worked): MediaInfoVideo {
                $figure = VideoBitrate::of($track, $worked);
                $from = self::trackAt($given->videoTracks, $worked->videoTracks, $track);

                return $track->withDerived([
                    'bitRateFigure'       => $figure->stored(),
                    'bitRateFigureSource' => $figure->source?->value,
                    'given'               => self::changed('mediainfo_video_tracks', $from, $track, $from->given),
                ]);
            }, $worked->videoTracks),
            audioTracks: array_map(static function (MediaInfoAudio $track) use ($given, $worked): MediaInfoAudio {
                $from = self::trackAt($given->audioTracks, $worked->audioTracks, $track);

                return $track->withDerived(['given' => self::changed('mediainfo_audio_tracks', $from, $track, $from->given)]);
            }, $worked->audioTracks),
            textTracks : array_map(static function (MediaInfoText $track) use ($given, $worked): MediaInfoText {
                $from = self::trackAt($given->textTracks, $worked->textTracks, $track);

                return $track->withDerived(['given' => self::changed('mediainfo_text_tracks', $from, $track, $from->given)]);
            }, $worked->textTracks),
            music      : $worked->music,
        );
    }

    /**
     * The track of `$before` at the place `$track` holds in `$after`, which is the same track before
     * the rules worked it out.
     *
     * @template T of object
     * @param array<int, T> $before
     * @param array<int, T> $after
     * @param T $track
     * @return T
     */
    private static function trackAt(array $before, array $after, object $track): object
    {
        $key = array_search($track, $after, true);

        return $key !== false && isset($before[$key]) ? $before[$key] : $track;
    }

    /**
     * MediaInfo's own value of each column of `$table` that a rule changed from `$given` to
     * `$worked`, beside the values `$kept` held that no column holds, as the ReplayGain_Gain an
     * audio track was given.
     *
     * @param array<string, mixed> $kept
     * @return array<string, mixed>
     */
    private static function changed(string $table, object $given, object $worked, array $kept): array
    {
        $values = array_diff_key($kept, self::IN_PLACE[$table]);
        $before = get_object_vars($given);
        $after = get_object_vars($worked);
        foreach (self::IN_PLACE[$table] as $column => $property) {
            $own = array_key_exists($column, $kept) ? $kept[$column] : ($before[$property] ?? null);
            if ($own !== ($after[$property] ?? null)) {
                $values[$column] = $own;
            }
        }

        return $values;
    }

    /**
     * The properties `$given` names back at MediaInfo's own values, so the rules work them out again.
     *
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private static function givenValues(string $table, array $given): array
    {
        $values = [];
        foreach (self::IN_PLACE[$table] as $column => $property) {
            if (array_key_exists($column, $given)) {
                $values[$property] = $given[$column];
            }
        }

        return $values;
    }

    /**
     * The values of `$track` that a read before step 192 kept in its `misc_json`, as the properties of
     * their columns, with `misc` left holding every other field, or nothing when it kept none. A
     * column that holds a value keeps it, and its field still leaves `misc`.
     *
     * @return array<string, mixed>
     */
    private static function promoted(string $table, MediaInfoVideo|MediaInfoAudio $track): array
    {
        $misc = $track->misc;
        $values = [];
        $now = get_object_vars($track);
        foreach (self::PROMOTED[$table] as $property => [$field, $type]) {
            if (!array_key_exists($field, $misc)) {
                continue;
            }
            if ($now[$property] === null) {
                $values[$property] = match ($type) {
                    'int'   => Cast::toIntOrNull($misc[$field]),
                    'float' => Cast::toFloatOrNull($misc[$field]),
                    default => Cast::toStringOrNull($misc[$field]),
                };
            }
            unset($misc[$field]);
        }

        return $misc === $track->misc ? [] : [...$values, 'misc' => $misc];
    }

    /**
     * An audio track's bitrate mode: for an Opus track whose encoder options name a variable or a
     * constant bitrate, the mode they name, because MediaInfo gives Opus no mode, for one whose
     * options are opusenc's and name no mode a variable bitrate, which is opusenc's default, and else
     * the mode MediaInfo gave. The options are the track's own, which Matroska keeps on the track, or else
     * `$fileOptions`, the General track's, which an Ogg file keeps there and which are the track's
     * when the file holds no other audio track.
     */
    private static function bitRateMode(MediaInfoAudio $track, ?string $fileOptions): ?string
    {
        $options = $track->format === 'Opus' ? Cast::toStringOrNull($track->extra['ENCODER_OPTIONS'] ?? null) ?? $fileOptions : null;
        if ($options === null) {
            return $track->bitRateMode;
        }
        if (array_any(self::OPUS_VARIABLE, static fn(string $option): bool => str_contains($options, $option))) {
            return 'VBR';
        }
        if (array_any(self::OPUS_CONSTANT, static fn(string $option): bool => str_contains($options, $option))) {
            return 'CBR';
        }

        return self::areOpusencOptions($options) ? 'VBR' : $track->bitRateMode;
    }

    /**
     * Whether encoder options are opusenc's: at least one option, and every word that starts with a
     * dash one of {@see OPUSENC_OPTIONS}, its value after an equals sign set apart. The other words
     * are the options' values.
     */
    private static function areOpusencOptions(string $options): bool
    {
        $names = array_map(
            static fn(string $word): string => explode('=', $word, 2)[0],
            array_values(array_filter(preg_split('/\s+/', trim($options)) ?: [], static fn(string $word): bool => str_starts_with($word, '-'))),
        );

        return $names !== [] && array_all($names, static fn(string $name): bool => in_array($name, self::OPUSENC_OPTIONS, true));
    }

    /**
     * The music tags the rules work out of the tags MediaInfo gave, which `$music` keeps, or of the
     * values it holds when it was stored before Tabularr kept those tags. A row whose tags hold no
     * music tag any more keeps what it holds.
     */
    private static function music(?MediaInfoMusic $music): ?MediaInfoMusic
    {
        if ($music === null) {
            return null;
        }
        $worked = MusicTagNormalizer::fromGiven($music->given !== [] ? $music->given : MusicTagNormalizer::givenOfStored($music), $music->mediaFileId);

        return $worked === null ? $music : new MediaInfoMusic(...[...get_object_vars($worked), 'id' => $music->id, 'createdAt' => $music->createdAt, 'updatedAt' => $music->updatedAt]);
    }

    /** A track's language as a two-letter code, or null for a track whose language is not known. */
    private static function code(?string $language, LanguageUtils $languages): ?string
    {
        return $language === null ? null : $languages->normalizeToIso2($language);
    }

    /** Whether MediaInfo gave the audio track a ReplayGain_Gain, or its tags carry ReplayGain or its EBU R 128 equivalent. */
    private static function carriesReplayGain(MediaInfoAudio $track): bool
    {
        if (array_key_exists(self::REPLAY_GAIN_KEY, $track->given)) {
            return true;
        }

        return array_any(self::REPLAY_GAIN_TAGS, static fn(string $tag): bool => isset($track->extra[$tag]));
    }
}
