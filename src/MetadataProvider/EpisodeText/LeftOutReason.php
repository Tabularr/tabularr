<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/** Why the text a field shows in Tabularr is not handed to another program. */
enum LeftOutReason: string
{
    /** TheTVDB's text, which TheTVDB lets be passed on only when the person's own key fetched it. */
    case OwnKey = 'own_key';

    /** A metadata provider's text of a match Tabularr is not sure of, such as one found by name alone. */
    case NotSure = 'not_sure';

    /** A metadata provider's text of an episode the episode map is not sure the file is, of a show Tabularr is sure of. */
    case EpisodeNotSure = 'episode_not_sure';

    /** A value no source holds any longer, or one only a file Tabularr wrote holds, so where it came from is not known. */
    case NoSource = 'no_source';

    /** The reason as a clause that follows "because", for a tooltip and the Recent Requests list. */
    public function because(): string
    {
        return match ($this) {
            self::OwnKey         => "TVDB's text needs a key of your own in the TVDB connection",
            self::NotSure        => 'Tabularr is not sure that the metadata provider matched the right show or movie',
            self::EpisodeNotSure => 'Tabularr is not sure which episode this file is',
            self::NoSource       => 'no source holds it any longer, so Tabularr cannot tell where it came from',
        };
    }
}
