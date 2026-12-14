<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * Who made a change of a tag on a title, which `media_title_tags`, `title_tag_removals`, and the
 * history name in their `source_kind` column.
 */
enum TitleTagSourceKind: string
{
    /** A person here, in Edit Title Tags, the tag's titles, the API, or a section of an app in Edit Title Tags. */
    case Person = 'person';

    /** A change a read found in a connection: a person there, or another program that edits its tags. */
    case Connection = 'connection';

    /** An Auto Tagging rule. */
    case Rule = 'rule';

    /** Tabularr itself, such as a merge of two tags or a title folded into another. */
    case Tabularr = 'tabularr';
}
