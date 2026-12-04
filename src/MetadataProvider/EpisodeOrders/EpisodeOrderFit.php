<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

/** Where one file stands in an order. */
enum EpisodeOrderFit: string
{
    /** Its episode has the file's own number. */
    case Same = 'same';

    /** Its episode has another number. */
    case Other = 'other';

    /** A person has to say which episode it is. */
    case Review = 'review';

    /** The order does not list its episode. */
    case Missing = 'missing';

    /** The label the orders' legend and the side by side list show. */
    public function label(): string
    {
        return match ($this) {
            self::Same    => 'Same Episode Number',
            self::Other   => 'Different Episode Number',
            self::Review  => 'Needs Review',
            self::Missing => 'Not in This Order',
        };
    }
}
