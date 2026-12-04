<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What is to become of one NFO file. */
enum NfoPlanKind
{
    /** There is none, and one is written. */
    case Create;

    /** Tabularr wrote it and would write it otherwise now. */
    case Change;

    /** Somebody else wrote it, and it goes to the trash for another. */
    case Replace;

    /** Tabularr wrote it, and it says the same already. */
    case Same;

    /** Somebody else wrote it, or changed it since, and it stays. */
    case SomeoneElses;

    /** It says its tool may not change it. */
    case Locked;

    /** A link, a folder, or anything else that is no regular file stands in its place. */
    case NotAFile;

    /** Nothing names the title. */
    case NoValues;

    /** The run writes only files Tabularr wrote, and this is none, or none yet. */
    case NotOwn;

    /** Somebody else wrote it, it goes to the trash, and the same bytes with the tags it lacks take its place. */
    case Fill;

    /** Somebody else wrote it, and it holds every tag a fill would add. */
    case Full;

    /** Somebody else wrote it, and a fill cannot add to it whole. {@see NfoPlan::$refusal} says why. */
    case Unfillable;

    /** Whether a run writes the file. */
    public function writes(): bool
    {
        return in_array($this, [self::Create, self::Change, self::Replace, self::Fill], true);
    }
}
