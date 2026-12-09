<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

/** Which of a series' offered orders a fetch asks for. */
enum EpisodeOrderAsk
{
    /**
     * Every one, those that wait after a failure too, as a person asks, and as a pass asks for a
     * series the provider's change feed lists.
     */
    case Every;

    /** Those Tabularr does not hold: never answered, or failed last and done waiting, as any other pass asks. */
    case Missing;
}
