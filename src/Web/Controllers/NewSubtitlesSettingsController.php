<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\ExistingSubtitlesListed;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;

/**
 * List Existing Subtitles, in the New Subtitles section of the Scanning settings page, which
 * lists the subtitles one library already holds, or every library's when All Libraries is chosen,
 * and answers with a line under its button, as Measure Now does in the trash's settings.
 */
final readonly class NewSubtitlesSettingsController
{
    /** The value of All Libraries in the library menu. */
    public const string ALL_LIBRARIES = 'all';

    public function __construct(
        private SubtitleChecks $checks,
        private NewSubtitlesNotifier $notifier,
        private ResultHandler $resultHandler,
    ) {}

    /** POST /ui/settings/scanning/new-subtitles/list-existing with `library_id`, a library's id or `all`. */
    public function listExisting(Request $request): Response
    {
        $every = $request->getStringInput('library_id') === self::ALL_LIBRARIES;
        $libraryId = $every ? 0 : $request->getIntInput('library_id', 0);
        if (!$every && $libraryId <= 0) {
            return Response::html(InlineStatus::error('Choose a library whose subtitles to list.'));
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Listing a large library takes a while, and the session lock would hold every
            // other request of this browser until it ends.
            session_write_close();
        }

        $listed = ($every ? $this->checks->listEveryLibrary() : $this->checks->listLibrary($libraryId))->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Response::html(InlineStatus::error('The existing subtitles could not be listed: ' . ReaderMessage::of($listed)));
        }
        $answer = $listed->getValue();
        if (!$answer instanceof ExistingSubtitlesListed) {
            return Response::html(InlineStatus::error('The existing subtitles could not be listed.'));
        }
        if ($answer->listed() > 0) {
            $this->notifier->changed();
        }

        return Response::html(InlineStatus::html($answer->sentence(), $answer->listed() > 0 ? StatusTone::Success : StatusTone::Neutral));
    }
}
