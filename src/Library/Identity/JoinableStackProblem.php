<?php

declare(strict_types=1);

namespace App\Library\Identity;

/** Why a video's stack is not one that can be joined. */
enum JoinableStackProblem
{
    /** The library holds no live row for the video. */
    case NotIndexed;

    /** The video is not a part of a film or an episode beside another part. */
    case NoStack;

    /** The name stacks at two places, two names hold one part number, or there are more parts than it states. */
    case Ambiguous;

    /** A part on disk is not in the library, or is another episode or has another part number there. */
    case LibraryDiffers;

    /** A video outside the stack has the parts' name but for how its part number or extension is written. */
    case LooseSibling;

    /** A part number between 1 and the last part, or the count the name states, has no file. */
    case MissingPart;

    /** The name holds nothing but its part index. */
    case NoName;
}
