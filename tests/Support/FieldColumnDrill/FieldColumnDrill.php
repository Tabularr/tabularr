<?php

declare(strict_types=1);

namespace Tests\Support\FieldColumnDrill;

/**
 * The columns the rename drill renames, and the names it gives them.
 *
 * The parent test renames each field's current column in a fresh schema, and the child
 * process maps each field to its new name through the drill's `MediaFieldColumns`. The set
 * covers every JSON column that only field-driven SQL reads, one plain column on every other
 * group table, the two `number` columns the derived episode field reads, the side table,
 * and the shared media-server tables. A column holding a shared string id is left out,
 * because {@see \App\Core\Database\SharedStrings} names it as well as the map.
 * A column the query builder's own structure names, such as `media_titles.title`, is left
 * out, because that SQL names the column explicitly and changes with the rename step.
 * Calculated fields name their columns the same way, so the probe leaves them out of its
 * projection. The drill's stand-in replaces the real map, so a field the real map renames
 * and the probe reads has to be in the set.
 */
final class FieldColumnDrill
{
    /** The environment variable carrying the drilled database's path to the child. */
    public const string DATABASE_ENV = 'FIELD_COLUMN_DRILL_DB';

    /**
     * Table, then field key, then the column the drill renames that field's column to.
     *
     * @var array<string, array<string, string>>
     */
    public const array COLUMNS = [
        'mediainfo_general_tracks' => [
            'extra' => 'extra_drill',
            'misc' => 'misc_drill',
            'format' => 'format_drill',
            'duration' => 'duration_drill',
        ],
        'mediainfo_video_tracks' => ['extra' => 'extra_drill', 'misc' => 'misc_drill', 'scan_type' => 'scan_type_drill'],
        'mediainfo_audio_tracks' => ['extra' => 'extra_drill', 'misc' => 'misc_drill', 'channel_layout' => 'channel_layout_drill'],
        'mediainfo_text_tracks' => ['extra' => 'extra_drill', 'misc' => 'misc_drill', 'service_kind' => 'service_kind_drill'],
        'mediainfo_music_tags' => ['label' => 'label_drill'],
        'media_titles' => ['artist' => 'artist_drill', 'musicbrainz_release_id' => 'musicbrainz_release_id_drill'],
        'media_title_details' => [
            'studio' => 'studio_drill',
            'certification' => 'certification_drill',
            'sub_type' => 'release_kind_drill',
        ],
        'media_volumes' => ['name' => 'name_drill', 'number' => 'number_drill'],
        'media_entries' => ['absolute_number' => 'absolute_number_drill', 'number' => 'number_drill'],
        'media_file_releases' => ['edition' => 'edition_drill'],
        'mediamanager_titles' => [
            'tags' => 'tags_drill',
            'genres' => 'genres_drill',
            'metadata_language' => 'metadata_language_drill',
            'sub_type' => 'album_type_drill',
            'certification' => 'certification_drill',
        ],
        'mediamanager_volumes' => ['monitored' => 'monitored_drill'],
        'mediamanager_entries' => ['explicit' => 'explicit_drill'],
        'mediamanager_files' => ['languages' => 'languages_drill'],
        'mediaserver_titles' => [
            'genres' => 'genres_drill',
            'labels' => 'labels_drill',
            'collections' => 'collections_drill',
            'studio' => 'studio_drill',
        ],
        'mediaserver_volumes' => ['title' => 'title_drill'],
        'mediaserver_entries' => ['chapter_source' => 'chapter_source_drill'],
        'mediaserver_files' => ['edition_title' => 'edition_title_drill'],
    ];
}
