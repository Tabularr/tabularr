<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/** What the episode map says of one media entry and one metadata provider. */
enum EpisodeMatchState: string
{
    /** Two proofs agree. */
    case Sure = 'sure';

    /** One proof or none, or proofs that disagree, so a person decides. */
    case Review = 'review';

    /** The provider lists no episode it could be. */
    case None = 'none';

    /** A person decided, and no pass changes it. */
    case Person = 'person';
}
