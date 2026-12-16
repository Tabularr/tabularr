<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

/**
 * What {@see TitleFolderTemplateRename} found a title folder needs, which each task that renames
 * title folders with the Naming Formats words in its own reasons.
 */
enum TitleFolderTemplateState: string
{
    /** The folder, or one of its season folders, gets a new name. */
    case Changes = 'changes';

    /** The folder and its season folders already have the names the formats give. */
    case AlreadyNamed = 'already_named';

    /** A Sonarr or Radarr root folder holds the title, so the media manager renames it. */
    case Managed = 'managed';

    /** The folder still has the name a person kept on purpose in Find Renamed Title Folders. */
    case Kept = 'kept';

    /** The folder still has the shorter name Shorten Long Paths for Windows gave it. */
    case Shortened = 'shortened';

    /** The folder still has the name Replace Special Characters or Shorten Long Titles gave it, which the plan's detail names. */
    case GivenByOption = 'given_by_option';

    /** The file sits directly in a library root or outside every library. */
    case NoTitleFolder = 'no_title_folder';

    /** No file of the title has a library record, so the format has nothing to fill in. */
    case NotInLibrary = 'not_in_library';

    /**
     * The title's only match is one TMDB or TVDB found by searching its name, which a person has not
     * confirmed, so no format names its folder from that guess. The plan's detail names the providers.
     * See {@see \App\MetadataProvider\Support\SearchMatchHold}.
     */
    case MatchNotConfirmed = 'match_not_confirmed';

    /** The title is neither a series nor a movie, which no folder format names. */
    case NoFormat = 'no_format';

    /** The format gives the folder no usable name, for the reason the plan's detail holds. */
    case FormatGivesNoName = 'format_gives_no_name';

    /** The new name drops an ID tag a media server matches the folder by. */
    case DropsId = 'drops_id';

    /** Shorten Long Titles would cut the title of a name that holds no ID tag each media server reads. */
    case NoIdToShorten = 'no_id_to_shorten';

    /** A folder or file already stands at the new name on the disk, or the library holds a title there. */
    case TargetExists = 'target_exists';

    /** The library could not be read to check the new folder name, so nothing moves. */
    case LibraryUnread = 'library_unread';

    /** A file of the title is in use, which the plan's in-use answer names. */
    case InUse = 'in_use';
}
