<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

/** Which of a series' offered orders a fetch asks for. */
enum EpisodeOrderAsk
{
    /** Every one, those that wait after a failure too, as a person or a forced pass asks. */
    case Every;

    /** Every one but those that wait, as a pass asks that fetched the series again. */
    case Due;

    /** The due ones that never answered or failed last, as a pass asks for nothing else. */
    case Missing;
}
