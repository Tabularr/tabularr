<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Utils\Cast;
use App\Library\MetadataChoices\MetadataChoiceSet;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * The state of one metadata provider pass, made at its start and dropped at its end, so a
 * long-lived service holds none of it between scans.
 */
final class MetadataProviderSyncContext
{
    /** @var array<string, string> The pass's conversions, keyed by {@see MetadataProviderAnchors::conversionKey()}. */
    public array $conversions = [];

    /** @var array<string, true> The conversion keys the connection holds no title under, recorded or read. */
    public array $conversionAbsences = [];

    /** @var array<int, true> The titles whose search match the anchor check refused after its fetch. */
    public array $refusedSearches = [];

    /**
     * @var array<int, array{row: MetadataProviderTitleRow, kind: MediaKind}> Other titles' stored
     *      rows whose record a stronger anchor holds for a title the manager tells apart.
     */
    public array $displaced = [];

    /** @var array<int, true> The displaced titles the pass works again before it ends. */
    public array $rework = [];

    public bool $coversEveryTitle = false;

    /**
     * Whether the pass rechecks, as Deep Scan & Update does: it fetches every title of its scope and
     * writes a title's row, episodes, and orders only where the answer differs from what is stored,
     * so an answer that matches leaves every row and every fetch time as it was, and the daily
     * refresh and the expiry of old answers go on as if the pass had not asked.
     */
    public bool $recheck = false;

    /**
     * The property of the connection that keeps how far this pass came,
     * {@see MetadataProviderTitleRepository::placeKey()}, or null for a pass that keeps no place, which is
     * every one that does not ask about each title of its scope again.
     */
    public ?string $placeKey = null;

    /**
     * The title an earlier pass of the same kind that ended early was answered for last, as the
     * connection keeps it, or null when none did. This pass starts with the title after it in the order
     * of the IDs and goes round to the first one, so a provider that ends each pass early still answers
     * for every title in turn.
     */
    public ?int $startsAfter = null;

    /** The title this pass was answered for last, which the connection keeps if the pass ends early. */
    public ?int $reached = null;

    /**
     * The titles inside the fence of a scan over selected paths, as a set of ids, or null for a
     * pass that is not fenced. The owed list and the episode order retries of a fenced pass keep
     * only these titles, and every other owed title stays owed as it was, as
     * docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them" says.
     *
     * @var array<int, true>|null
     */
    public ?array $insideFence = null;

    /** Whether the pass searches for titles no source names, which every pass but the refresh does. */
    public bool $searches = false;

    /** @var array<string, list<string>|null> Each media server's library folders, keyed by config key, read once per pass. */
    public array $serverFolders = [];

    /**
     * Whether a round holds back each title only a source anchors until every source covering it
     * has answered, and leaves each title without an anchor for the round after the scan's sources.
     * A scan's provider lane sets it before its last round.
     */
    public bool $holdUnready = false;

    /** @var array<int, true> The titles the round left for a later one. */
    public array $left = [];

    /** @var array<int, true> The titles this pass sent a fetch for, so a second fetch of one is counted. */
    public array $fetchedTitles = [];

    /**
     * @var array<int, true> The titles the provider's change feed lists as changed, whose every
     *      order the pass fetches again, while a title fetched for any other reason is asked only
     *      for the orders Tabularr does not hold.
     */
    public array $feedChanged = [];

    /**
     * Whether the pass takes only a share of the owed list, as a scan's pass that does not fetch
     * every title does, so a provider turned on for a large library does not hold the scan for hours.
     * Get Latest's pass, which fetches every title, and the refresh take the whole list.
     */
    public bool $boundsOwed = false;

    /**
     * The titles of the owed list this pass took beyond its own scope, which a pass that bounds the
     * owed list keeps within {@see \App\Config\SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS}
     * across its rounds, so a title a round left counts once.
     *
     * @var array<int, true>
     */
    public array $owedTaken = [];

    /**
     * A row fetched at or after this instant whose anchor moves to another source naming the same
     * record keeps its answer and takes the new anchor without a request. Null fetches it again.
     */
    public ?string $reanchorSince = null;

    public readonly MetadataProviderPass $pass;

    public readonly MetadataProviderSyncStats $stats;

    /**
     * @param MetadataProviderLocale $locale What the install asks in, which a search and the check of a record's name use.
     * @param list<string> $sourceOrder
     */
    public function __construct(
        public readonly Connection $connection,
        public readonly int $connectionId,
        public readonly MetadataProviderLocale $locale,
        public readonly array $sourceOrder,
        public readonly string $startedAt,
        private readonly ?MetadataChoiceSet $choices = null,
        ?MetadataProviderPass $pass = null,
        ?MetadataProviderSyncStats $stats = null,
    ) {
        $this->pass = $pass ?? new MetadataProviderPass();
        $this->stats = $stats ?? new MetadataProviderSyncStats();
    }

    /**
     * What the pass carries from one round to the next, which a scan's provider lane saves when
     * it ends its process to wait. See docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane".
     *
     * Each part saves a request or keeps a count: the conversions and the misses read or
     * recorded, each media server's library folders, which cost one request each, the titles
     * already fetched, the pass's counts, and its stats. The connection is saved by its config
     * key only, so no key or token is written. The rest of the context is read again or set by
     * each round. {@see $displaced}, {@see $rework}, and {@see $refusedSearches} are empty
     * between rounds, because each chunk settles them.
     *
     * @return array<string, mixed>
     */
    public function toSaved(): array
    {
        return [
            'connection' => $this->connection->id,
            'startedAt' => $this->startedAt,
            'coversEveryTitle' => $this->coversEveryTitle,
            'recheck' => $this->recheck,
            'placeKey' => $this->placeKey,
            'startsAfter' => $this->startsAfter,
            'reached' => $this->reached,
            'insideFence' => $this->insideFence === null ? null : array_keys($this->insideFence),
            'reanchorSince' => $this->reanchorSince,
            'conversions' => $this->conversions,
            'conversionAbsences' => array_keys($this->conversionAbsences),
            'serverFolders' => $this->serverFolders,
            'fetchedTitles' => array_keys($this->fetchedTitles),
            'boundsOwed' => $this->boundsOwed,
            'owedTaken' => array_keys($this->owedTaken),
            'pass' => $this->pass->toSaved(),
            'stats' => $this->stats->toSaved(),
        ];
    }

    /**
     * The context {@see toSaved()} saved, on the connection, locale, source order, and choices
     * the process that resumes it read.
     *
     * @param array<array-key, mixed> $saved
     * @param list<string> $sourceOrder
     */
    public static function fromSaved(
        array $saved,
        Connection $connection,
        int $connectionId,
        MetadataProviderLocale $locale,
        array $sourceOrder,
        ?MetadataChoiceSet $choices,
    ): self {
        $context = new self(
            $connection,
            $connectionId,
            $locale,
            $sourceOrder,
            Cast::toString($saved['startedAt'] ?? ''),
            $choices,
            MetadataProviderPass::fromSaved(is_array($saved['pass'] ?? null) ? $saved['pass'] : []),
            MetadataProviderSyncStats::fromSaved(is_array($saved['stats'] ?? null) ? $saved['stats'] : []),
        );
        $context->coversEveryTitle = ($saved['coversEveryTitle'] ?? false) === true;
        $context->recheck = ($saved['recheck'] ?? false) === true;
        $context->placeKey = Cast::toString($saved['placeKey'] ?? '') ?: null;
        $context->startsAfter = Cast::toInt($saved['startsAfter'] ?? 0) ?: null;
        $context->reached = Cast::toInt($saved['reached'] ?? 0) ?: null;
        $insideFence = $saved['insideFence'] ?? null;
        $context->insideFence = is_array($insideFence) ? array_fill_keys(array_map(Cast::toInt(...), array_values($insideFence)), true) : null;
        $reanchorSince = $saved['reanchorSince'] ?? null;
        $context->reanchorSince = is_string($reanchorSince) ? $reanchorSince : null;
        foreach (is_array($saved['conversions'] ?? null) ? $saved['conversions'] : [] as $key => $value) {
            $context->conversions[(string) $key] = Cast::toString($value);
        }
        $context->conversionAbsences = array_fill_keys(Cast::toStringList($saved['conversionAbsences'] ?? []), true);
        foreach (is_array($saved['serverFolders'] ?? null) ? $saved['serverFolders'] : [] as $server => $folders) {
            $context->serverFolders[(string) $server] = is_array($folders) ? Cast::toStringList($folders) : null;
        }
        $context->fetchedTitles = array_fill_keys(Cast::toPositiveIntList($saved['fetchedTitles'] ?? []), true);
        $context->boundsOwed = ($saved['boundsOwed'] ?? false) === true;
        $context->owedTaken = array_fill_keys(Cast::toPositiveIntList($saved['owedTaken'] ?? []), true);

        return $context;
    }

    /** What a title is asked in. Its requests, its stored row, and its due fetch all follow it. */
    public function localeFor(int $mediaTitleId): MetadataProviderLocale
    {
        $chosen = $this->choices?->byTitle[$mediaTitleId] ?? null;

        return $chosen === null ? $this->locale : new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry);
    }
}
