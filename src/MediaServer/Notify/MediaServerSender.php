<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/**
 * What asked Tabularr to send a media server a scan request, so a request that
 * {@see LibraryFolderGuard} keeps out is logged with the work that asked for it, and a rescan a
 * person asked for keeps its plain scan of a library's own folder.
 */
enum MediaServerSender: string
{
    case MoveOrRename = 'move-or-rename';
    case Renumber = 'renumber';
    case Copy = 'copy';
    case ChangeInPlace = 'change-in-place';
    case Deletion = 'deletion';
    case LibraryScan = 'library-scan';
    case FollowUpRead = 'follow-up-read';
    case MatchDecision = 'match-decision';
    case PersonRescan = 'person-rescan';
    case NfoRead = 'nfo-read';
    case Plexmatch = 'plexmatch';
    case WaitingFolderMarked = 'waiting-folder-marked';

    /** The work that asked, as a log line names it after "asked for by". */
    public function words(): string
    {
        return match ($this) {
            self::MoveOrRename => 'a move or rename of files',
            self::Renumber => 'new episode numbers for files',
            self::Copy => 'a copy of files',
            self::ChangeInPlace => 'a change to files in place',
            self::Deletion => 'a deletion of files',
            self::LibraryScan => 'a library scan',
            self::FollowUpRead => 'a check that the server holds the changed files',
            self::MatchDecision => 'a match decision',
            self::PersonRescan => 'a rescan a person asked for',
            self::NfoRead => 'a read of NFO files',
            self::Plexmatch => 'a .plexmatch file',
            self::WaitingFolderMarked => 'an .ignore file given to a folder a copy waits in',
        };
    }

    /** Whether a person asked for the scan itself, so a scan of a library's own folder is sent. */
    public function byPerson(): bool
    {
        return $this === self::PersonRescan;
    }
}
