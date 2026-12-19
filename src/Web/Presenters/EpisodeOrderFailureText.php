<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;

/** Why an episode order could not be fetched and what asks for it again, as sentences. */
final class EpisodeOrderFailureText
{
    /** The sentences, with the order's name, such as TMDB Seasons, kept apart for the view. */
    public static function sentence(string $provider, StoredEpisodeOrder $order): OrderNamedText
    {
        $again = $order->failures >= SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT
            ? 'It failed ' . CountFormatter::withNoun($order->failures, 'time', 'times') . NameMark::fromStars(', so a scan no longer asks for it. *Scan & Update* and *Fetch Other Orders* do.')
            : 'A scan asks again after a wait.';

        return OrderNamedText::of(OrderNamedText::name($provider . ' ' . $order->label()), ' could not be fetched: ' . rtrim($order->failure, '.') . '. ' . $again);
    }
}
