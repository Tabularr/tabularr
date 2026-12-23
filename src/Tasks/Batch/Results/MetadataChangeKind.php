<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * Domain metadata-change kind: which durable change a task made to the records about a file
 * rather than to the file itself.
 *
 * It is the non-file half of the `changed` evidence contract. A task's intended change is
 * either a media mutation, covering bytes and identity through {@see MediaMutationKind}
 * produced by the output-identity boundary, or a metadata change through this enum, produced
 * by the task at the moment it performs the write. Both make an evaluated item `changed`,
 * neither is inferred, and they are not alternatives: a task that rewrites a file and
 * updates Sonarr records both.
 *
 * Without it, `changed` is reachable only with a `FileReplacement` or a declared
 * `OutputFile`, so a task whose whole job is a Servarr tag has no legal way to claim it and
 * reports an accomplished run as `1 file processed`, which is indistinguishable from a
 * no-op.
 *
 * The backing value is the `media_file_events.kind` string, so the durable log and
 * this vocabulary cannot drift. Add a case only when a task needs it, because an unused kind
 * is a wording decision nobody has made yet.
 */
enum MetadataChangeKind: string
{
    /** A tag was added to the file's title in Sonarr/Radarr/Lidarr. */
    case MediaManagerTagAdded = 'media_manager_tag_added';

    /** A tag was removed from the file's title, during duplicate deduplication. */
    case MediaManagerTagRemoved = 'media_manager_tag_removed';

    /** A release profile was added to the media manager of the file's title. */
    case ReleaseProfileAdded = 'release_profile_added';

    /** A Servarr field on the file record was updated: language, quality or monitored. */
    case MediaManagerFieldUpdated = 'media_manager_field_updated';

    /** A sidecar file describing the media was written, such as .mediainfo or .nfo. */
    case SidecarWritten = 'sidecar_written';

    /** The title path field was accepted by the media manager. */
    case MediaManagerTitlePathUpdated = 'media_manager_title_path_updated';
    /** Tabularr renamed the folder of the file's title with a Naming Format. */
    case TitleFolderRenamed = 'title_folder_renamed';

    /** The file's title was added to a media manager that no longer held it. */
    case MediaManagerTitleAdded = 'media_manager_title_added';

    /** Titles or summaries of the file's series were locked on a media server. */
    case MediaServerFieldsLocked = 'media_server_fields_locked';

    /** Titles or summaries of the file's series were unlocked on a media server. */
    case MediaServerFieldsUnlocked = 'media_server_fields_unlocked';

    /** The checksum of the file's bytes was recorded, with its size and modified time. */
    case ChecksumRecorded = 'checksum_recorded';

    /**
     * Human wording for the file-history modal, such as "Tag added". The detail on the
     * {@see MetadataChangeFact} supplies the specific value.
     */
    public function label(): string
    {
        return match ($this) {
            self::MediaManagerTagAdded      => 'Media manager tag added',
            self::MediaManagerTagRemoved    => 'Media manager tag removed',
            self::ReleaseProfileAdded       => 'Release profile added',
            self::MediaManagerFieldUpdated  => 'Media manager field updated',
            self::SidecarWritten       => 'Sidecar written',
            self::MediaManagerTitlePathUpdated => 'Media manager title path updated',
            self::TitleFolderRenamed => 'Title folder renamed',
            self::MediaManagerTitleAdded => 'Title added to a media manager',
            self::MediaServerFieldsLocked => 'Locked on a media server',
            self::MediaServerFieldsUnlocked => 'Unlocked on a media server',
            self::ChecksumRecorded => 'Checksum recorded',
        };
    }
}
