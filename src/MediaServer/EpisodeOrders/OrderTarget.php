<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * A series of the app on a media server: what the server calls its items, which provider the
 * server reads its episodes from, and which order of that provider fits it best.
 */
final readonly class OrderTarget
{
    /**
     * @param list<string> $remoteIds The server's ids of its items in the libraries the app syncs.
     * @param string $bestOrder The order of {@see provider()} that fits best, or '' where none is
     *                          counted: of TMDB an episode group's id or `aired`, and of TVDB its
     *                          season type, such as `aired`, `dvd`, or `altdvd`.
     * @param ExternalIdScheme|null $readsFrom The provider the server reads the series' episodes from,
     *                                         as the IDs on the episodes it shows say, or null where
     *                                         they say neither TMDB nor TVDB.
     * @param string $status The series' status, such as `ended` or `continuing`, or '' where no
     *                       provider gave one, which says whether new episodes still come.
     * @param array<string, array{guid: string, ids: array<string, string>}> $items What the last read
     *        of the server stored of each of its items of the series, by the server's id: its GUID and
     *        its IDs of TMDB and TheTVDB, by {@see ExternalIdScheme} value.
     * @param string $bestGroup The kind of TMDB episode group the best order is, `dvd` or `absolute`,
     *                          where TMDB has one group of that kind, so it is what Jellyfin's order of
     *                          that kind shows ({@see ShowOrder::$tmdbGroup}), and '' otherwise.
     */
    public function __construct(
        public int $titleId,
        public string $name,
        public array $remoteIds,
        public string $bestOrder = '',
        public ?ExternalIdScheme $readsFrom = null,
        public string $status = '',
        public array $items = [],
        public string $bestGroup = '',
    ) {}

    /**
     * Whether the server's show is still the item Tabularr holds under this series, rather than an
     * item a person matched to another show since the last read. A Plex show whose GUID is now
     * another GUID of the same agent was matched again, whatever its IDs say, because Plex keeps the
     * IDs of the show before until it reads the new show's metadata. Otherwise an ID of TMDB or
     * TheTVDB that both hold and that agrees keeps it, as when a provider merged one ID of a show
     * into another, and IDs that both hold and that all differ say it moved, as the rule of an item that matched
     * another work reads them. Where no ID can be compared, a GUID that changed says it moved.
     * Jellyfin and Emby give an item no GUID of its own, so there the IDs alone tell it. A show the
     * last read stored nothing of, as another library's item of the same show, says nothing.
     */
    public function stillHolds(ServerShow $show): bool
    {
        $stored = $this->items[$show->remoteId] ?? null;
        if ($stored === null) {
            return true;
        }
        $known = !$show->numbersByFile && $stored['guid'] !== '' && $show->guid !== '';
        if ($this->heldBack($show)) {
            return false;
        }
        $compared = false;
        foreach ($stored['ids'] as $scheme => $id) {
            $now = $show->ids[$scheme] ?? '';
            if ($now === '' || $id === '') {
                continue;
            }
            if ($now === $id) {
                return true;
            }
            $compared = true;
        }

        return !$compared && (!$known || $stored['guid'] === $show->guid);
    }

    /**
     * Whether the server's show has another GUID of the same agent than the one Tabularr holds of the
     * item, which a sync holds back because a move to another show and a new GUID of the same show
     * look alike until Plex's list of the show's order tells them apart, see {@see SameShowCheck}.
     */
    public function heldBack(ServerShow $show): bool
    {
        $stored = $this->items[$show->remoteId] ?? null;

        return $stored !== null && !$show->numbersByFile && $stored['guid'] !== '' && $show->guid !== ''
            && $stored['guid'] !== $show->guid && self::agentOf($stored['guid']) === self::agentOf($show->guid);
    }

    /** The agent a GUID names, such as `plex` for `plex://show/...`, or the whole GUID where it names none. */
    private static function agentOf(string $guid): string
    {
        $at = strpos($guid, '://');

        return $at === false ? $guid : substr($guid, 0, $at);
    }

    /** Whether a provider says the series goes on, so new episodes still come. */
    public function goesOn(): bool
    {
        return !in_array($this->status, ['', 'ended'], true);
    }

    /**
     * The provider whose orders the best fit is counted from: the one the server reads the series
     * from, or TMDB where the episodes it shows say neither, because every media server offers
     * TMDB's aired order.
     */
    public function provider(): ExternalIdScheme
    {
        return self::countedFrom($this->readsFrom);
    }

    /** {@see provider()} for a series a server reads from the provider given, or from neither for null. */
    public static function countedFrom(?ExternalIdScheme $readsFrom): ExternalIdScheme
    {
        return $readsFrom === ExternalIdScheme::Tvdb ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb;
    }

    /**
     * The key the Set Episode Order in Media Servers dialog keeps its summary of the series under for a
     * wish. A summary of the best fit names the provider and the order that fitted best when it was
     * drawn, so its key holds both, and a summary drawn before Tabularr counted another order as the
     * best fit is never found, because the dialog would send the order it names.
     */
    public function summaryKey(string $wish): string
    {
        return $wish === OrderWishKind::Best->value ? $wish . ':' . $this->provider()->value . ':' . $this->bestOrder : $wish;
    }
}
