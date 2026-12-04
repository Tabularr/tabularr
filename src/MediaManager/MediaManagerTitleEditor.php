<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRef;

/**
 * Reads and changes a title's own settings in the media manager that holds it.
 *
 * {@see MediaManagerTitleEditors} holds one service per type that has an Edit Title dialog.
 * The service decides which fields a type has, so a caller renders the form's fields as given.
 */
interface MediaManagerTitleEditor extends ConnectionPort
{
    /**
     * The title's fields with the values the media manager holds now.
     *
     * A failure means the media manager could not be read, and the message names it.
     *
     * @return Result<MediaManagerTitleForm>
     */
    public function form(MediaManagerTitleRef $ref): Result;

    /**
     * Writes the changed fields over a fresh read of the title and reports what the media
     * manager kept.
     *
     * A refusal of the values is a success whose outcome carries the field errors and wrote
     * nothing. A failure means the media manager could not be reached or answered an error.
     *
     * @return Result<MediaManagerTitleEditOutcome>
     */
    public function save(MediaManagerTitleRef $ref, MediaManagerTitlePatch $patch): Result;
}
