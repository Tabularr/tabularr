<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Library\Files\WrittenStamp;

/**
 * A typed record of one durable metadata change a task performed. It is the non-file
 * evidence for a `changed` outcome or for accepted work before a failure, parallel to
 * {@see MediaMutationFact}.
 *
 * The task produces it at the moment of the write, unlike a mutation fact, which the
 * reconciler produces after persistence. Only the task knows it just added the tag `-flux`,
 * and nothing downstream can rediscover it.
 *
 * A fact means the change happened. Never record one for:
 *  - a dry run, which uses `markWouldChange()`, kept mutually exclusive with `changed`;
 *  - an already-satisfied state, such as a tag that was already present, which is an
 *    evaluated no-op that would otherwise report a no-op run as work;
 *  - an attempt that failed, even when earlier accepted changes have their own facts.
 *
 * Each fact becomes one `media_file_events` row keyed on the kind, so the file history modal
 * still shows what the task did to the file long after the job row is pruned.
 */
final readonly class MetadataChangeFact
{
    /**
     * @param string $path The whole path of a sidecar the task wrote, which the task monitor
     *                     opens it by, or '' for every other change.
     * @param WrittenStamp|null $written The time and size of that sidecar right after the task
     *                     wrote it, which the task monitor compares the file with later, or null.
     */
    private function __construct(
        public MetadataChangeKind $kind,
        public string             $detail,
        public string             $path = '',
        public ?WrittenStamp      $written = null,
    ) {}

    /** A locking or organizational tag was added to the title in Servarr. */
    public static function mediaManagerTagAdded(string $tag): self
    {
        return new self(MetadataChangeKind::MediaManagerTagAdded, $tag);
    }

    /** A tag was removed from the title in Servarr, during duplicate cleanup. */
    public static function mediaManagerTagRemoved(string $tag): self
    {
        return new self(MetadataChangeKind::MediaManagerTagRemoved, $tag);
    }

    /** A release profile of this name was added to the media manager of the title. */
    public static function releaseProfileAdded(string $name): self
    {
        return new self(MetadataChangeKind::ReleaseProfileAdded, $name);
    }

    /** A field on the Servarr file record was updated, such as `language`. */
    public static function mediaManagerFieldUpdated(string $field): self
    {
        return new self(MetadataChangeKind::MediaManagerFieldUpdated, $field);
    }

    /** The media manager accepted a new path for the file's title. */
    public static function mediaManagerTitlePathUpdated(string $folder): self
    {
        return new self(MetadataChangeKind::MediaManagerTitlePathUpdated, $folder);
    }

    /** Tabularr renamed the folder of the file's title to the folder this names. */
    public static function titleFolderRenamed(string $folder): self
    {
        return new self(MetadataChangeKind::TitleFolderRenamed, $folder);
    }

    /** The title was added to the media manager this names, such as `Sonarr Main`. */
    public static function mediaManagerTitleAdded(string $manager): self
    {
        return new self(MetadataChangeKind::MediaManagerTitleAdded, $manager);
    }

    /** Fields of the file's series were locked on a media server, as "52 titles and 52 summaries". */
    public static function mediaServerFieldsLocked(string $fields): self
    {
        return new self(MetadataChangeKind::MediaServerFieldsLocked, $fields);
    }

    /** Fields of the file's series were unlocked on a media server. */
    public static function mediaServerFieldsUnlocked(string $fields): self
    {
        return new self(MetadataChangeKind::MediaServerFieldsUnlocked, $fields);
    }

    /**
     * A sidecar describing the media was written, such as `mediainfo`, a `.plexmatch`, or an NFO
     * file. A task that names its whole path lets the task monitor's row open the file it wrote,
     * and the row opens no file whose path the run did not record. The task records the write
     * right after it, so the file's time and size are read here, and the task monitor later says
     * the file changed only when they no longer match.
     */
    public static function sidecarWritten(string $sidecar, string $path = ''): self
    {
        return new self(MetadataChangeKind::SidecarWritten, $sidecar, $path, WrittenStamp::ofFile($path));
    }

    /**
     * The checksum of the file's bytes was recorded, named by its kind and value, as
     * "xxh128 1f58c640eaaa3d9a…", which File History shows beside the date it was read.
     */
    public static function checksumRecorded(string $kind, string $checksum): self
    {
        return new self(MetadataChangeKind::ChecksumRecorded, $kind . ' ' . $checksum);
    }

    /** One line for the file-history modal, such as "Tag added: -flux". */
    public function describe(): string
    {
        return $this->detail === ''
            ? $this->kind->label()
            : $this->kind->label() . ': ' . $this->detail;
    }
}
