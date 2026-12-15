<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/** What {@see TitlePosterSaver::save()} did about one title's poster. */
enum PosterSaveOutcome
{
    /** The artwork cache holds the poster. */
    case Saved;

    /** Every source answered, and none holds a poster. */
    case NoPoster;

    /** A source that may hold the poster did not answer, or was not asked because it is down. */
    case Unanswered;

    /** The poster was fetched, and the artwork cache could not keep it. */
    case NotKept;
}
