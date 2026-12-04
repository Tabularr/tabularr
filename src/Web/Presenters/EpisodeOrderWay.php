<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * One way out of a series on Metadata Matches' Episode Matching area: its icon, its name, why it
 * fits or does not, how it stands, and the buttons that take it. The icon stands where a number
 * would, so each way is told apart at a glance while the heading above them says the order to try
 * them in.
 */
final readonly class EpisodeOrderWay
{
    /**
     * @param list<string> $sentences Why the way fits this series, or why it does not.
     * @param list<EpisodeOrderWayAction> $actions The buttons, in the order they are drawn.
     * @param string $mark The mark beside the name of a way that is out, such as Not needed or Not offered, or ''.
     */
    public function __construct(
        public Icon $icon,
        public string $name,
        public array $sentences,
        public EpisodeOrderWayState $state,
        public array $actions = [],
        public string $mark = '',
    ) {}

    /** The sentences as one paragraph. */
    public function why(): string
    {
        return implode(' ', $this->sentences);
    }
}
