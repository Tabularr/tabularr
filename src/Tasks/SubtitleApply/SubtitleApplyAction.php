<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EditEmbeddedSubtitles;
use App\Tasks\User\Subtitles\EditSubtitleFiles;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;

/**
 * An Apply of Edit Subtitles, and the task that carries it out for each file kind.
 *
 * An external subtitle and a video are two different files, so each action has one task per
 * kind. See docs/SUBTITLE_MANAGER.md "Tasks".
 */
enum SubtitleApplyAction: string
{
    case Name = 'name';
    case Clean = 'clean';
    case Fix = 'fix';
    case Edit = 'edit';
    case Sync = 'sync';
    case Convert = 'convert';
    case Cover = 'cover';
    case Upload = 'upload';
    case Extract = 'extract';
    case Embed = 'embed';
    case Trash = 'trash';

    /**
     * The class of the task that applies this action to a source of this kind. Move to Trash
     * removes an embedded track through Edit Tracks. Cover names its one task for
     * both kinds, and the gates refuse an embedded track, which the task does not read.
     *
     * @return class-string
     */
    public function taskClass(SubtitleOrigin $kind, ?SubtitleFormat $format = null): string
    {
        $external = $kind === SubtitleOrigin::External;

        return match ($this) {
            self::Name => $external ? RenameSubtitles::class : EditTracks::class,
            self::Clean => $external ? CleanSubtitleFiles::class : CleanEmbeddedSubtitles::class,
            self::Fix => $external ? FixSubtitleFiles::class : FixEmbeddedSubtitles::class,
            self::Edit => $external ? EditSubtitleFiles::class : EditEmbeddedSubtitles::class,
            self::Sync => $external ? SyncSubtitleFiles::class : SyncEmbeddedSubtitles::class,
            self::Convert => $external ? ConvertSubtitles::class
                : ($format === SubtitleFormat::WebVtt ? ConvertVttToSrt::class : ConvertAssToSrt::class),
            self::Cover => CoverBurnedInSubtitles::class,
            self::Upload => UploadSubtitles::class,
            self::Extract => ExtractSubtitles::class,
            self::Embed => EmbedSubtitles::class,
            self::Trash => $external ? MoveToTrash::class : EditTracks::class,
        };
    }

    /**
     * The class of the task that applies this action to this source: {@see taskClass()} for its
     * kind and format, and Edit Subtitle Tracks in Staged Files for an Edit of a track of a copy
     * that waits in Staged Files, which no other action changes.
     *
     * @return class-string
     */
    public function taskClassFor(SubtitleSource $source): string
    {
        return $this === self::Edit && $source->isWaitingTrack()
            ? EditSubtitleTracksInStagedFiles::class
            : $this->taskClass($source->origin, $source->format);
    }

    /** Whether a plan entry of this action may carry Keep and Remove choices. */
    public function acceptsLineOverrides(): bool
    {
        return $this === self::Clean;
    }

    /** Whether a plan entry of this action may carry the cues a person edited by hand. */
    public function acceptsCueEdits(): bool
    {
        return $this === self::Clean || $this === self::Fix;
    }

    /** Whether a plan entry of this action carries the whole cue list a person left in the Edit step. */
    public function acceptsEditedCues(): bool
    {
        return $this === self::Edit;
    }

    /** Whether a plan entry of this action may carry the changes a person left out. */
    public function acceptsUndoneChanges(): bool
    {
        return $this === self::Fix;
    }

    /** Whether a selection of this action carries a name change, and an image track may take one. */
    public function changesNames(): bool
    {
        return $this === self::Name;
    }

    /** The verb a refusal reads with, as in "can't be cleaned". */
    public function pastParticiple(): string
    {
        return match ($this) {
            self::Name => 'renamed or retagged',
            self::Clean => 'cleaned',
            self::Fix => 'fixed',
            self::Edit => 'edited',
            self::Sync => 'synced',
            self::Convert => 'converted',
            self::Cover => 'covered',
            self::Upload => 'uploaded',
            self::Extract => 'extracted',
            self::Embed => 'embedded',
            self::Trash => 'moved to the trash',
        };
    }
}
