<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** What a connection's stored data describes, as {@see ConnectionDataCount} counts it. */
enum ConnectionDataKind
{
    case Titles;
    case Episodes;
    case Files;
    case AlternateTitles;
    case Tags;
    case CustomFormats;
    case AutoTaggingRules;
    case Labels;
    case Collections;
    case Credits;
}
