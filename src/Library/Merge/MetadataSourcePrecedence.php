<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StoredJsonProblem;

/**
 * The single read and write authority for `metadata.source_precedence` and its per-field
 * overrides, `metadata.field_precedence`.
 *
 * The canonical merge, the artwork proxy and the Settings page all resolve the setting
 * through this class rather than each carrying its own copy of the rule.
 * {@see MetadataSource} owns the set of sources.
 *
 * The resolve contract takes the saved order, drops anything that is not a known source, and
 * inserts every known source the saved list omitted, as {@see complete()} describes. A partial
 * or stale list therefore still yields a total, deterministic ordering, and a media server
 * added after the list was saved ranks rather than vanishing from the merge.
 *
 * A field override maps one canonical title field to its own order, completed by the same
 * rule. It overrides the main order for that field alone, and one equal to the main order is
 * not kept. The sources after {@see UNUSED_MARK} in it are not read for the field.
 */
class MetadataSourcePrecedence
{
    public const string SETTING_KEY = 'metadata.source_precedence';

    public const string FIELD_SETTING_KEY = 'metadata.field_precedence';

    /** Parts a field's stored order in two. The field does not read the sources after it. */
    public const string UNUSED_MARK = '-';

    /** The name each canonical title field has in the Metadata Priority section. */
    private const array FIELD_LABELS = [
        'title'                        => 'Title',
        'original_title'               => 'Original Title',
        'release_date'                 => 'Release Date',
        'release_year'                 => 'Year',
        'original_language'            => 'Original Language',
        'status'                       => 'Status',
        'duration'                     => 'Runtime',
        'certification'                => 'Certification',
        'genres_json'                  => 'Genres',
        'studio'                       => 'Studio',
        'countries_json'               => 'Countries',
        'collection'                   => 'Collection',
        'tagline'                      => 'Tagline',
        'summary_id'                   => 'Summary',
        'rating_imdb'                  => 'IMDb Rating',
        'rating_tmdb'                  => 'TMDB Rating',
        'rating_rt_critic'             => 'Rotten Tomatoes Critics',
        'rating_rt_audience'           => 'Rotten Tomatoes Audience',
        'rating_metacritic'            => 'Metacritic',
        'tvdb_id'                      => 'TVDB ID',
        'tmdb_id'                      => 'TMDB ID',
        'imdb_id'                      => 'IMDb ID',
        'tvmaze_id'                    => 'TVmaze ID',
        'artist'                       => 'Artist',
        'release_kind'                 => 'Release Type',
        'musicbrainz_artist_id'        => 'MusicBrainz Artist ID',
        'musicbrainz_release_group_id' => 'MusicBrainz Release Group ID',
        'musicbrainz_release_id'       => 'MusicBrainz Release ID',
    ];

    private const string ID_REASON = 'By default TMDB and TVDB come last, so a provider never replaces the ID the title was matched by. NFO files come after the media servers.';

    /** Why a field ships with an order of its own, as the Field Order section says it. */
    private const array FIELD_REASONS = [
        'release_date'      => 'By default TMDB comes right after the media managers, because Radarr gives no premiere for many streaming and television films.',
        'original_language' => 'By default TMDB and TVDB come first, because Sonarr reports English for a language that is not on its list.',
        'tvdb_id'           => self::ID_REASON,
        'tmdb_id'           => self::ID_REASON,
        'imdb_id'           => self::ID_REASON,
        'tvmaze_id'         => 'By default NFO files come after the media servers, so a wrong file never replaces an ID a server gave.',
        'collection'        => 'By default Radarr comes first, then TMDB, and NFO files fill what both leave empty. The media servers are not used, because a collection there is often a list someone made.',
    ];

    public function __construct(
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /**
     * The effective ordering, highest precedence first. It covers every source in
     * {@see MetadataSource::cases()}.
     *
     * @return list<MetadataSource>
     */
    public function resolve(): array
    {
        $result = $this->appSettingsRepository->getByKey(self::SETTING_KEY);
        $this->resultHandler->log($result, __METHOD__);

        $raw = null;
        if ($result->isSuccess()) {
            $payload = $result->getValue();
            $raw = is_array($payload) ? ($payload['value'] ?? null) : null;
        }

        $saved = is_array($raw) ? MetadataSource::fromValues($raw) : [];

        // An absent, unreadable or unrecognized setting falls back to the shipped order, and
        // routing through defaults() keeps SettingsRegistry the single owner of that answer.
        if ($saved !== []) {
            return self::complete($saved);
        }
        $defaults = self::defaults($problem);
        Result::success($problem ?? '', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        return $defaults;
    }

    /**
     * The effective ordering as raw setting values, for a caller that walks source keys
     * rather than cases, such as the merge's per-source column maps.
     *
     * @return list<string>
     */
    public function resolveValues(): array
    {
        return MetadataSource::toValues($this->resolve());
    }

    /**
     * Each overridden field's effective order, highest first, without the sources it does not use.
     *
     * @return array<string, list<MetadataSource>>
     */
    public function resolveFields(): array
    {
        return array_map(static fn(array $order): array => $order['used'], $this->fieldOrders());
    }

    /**
     * The sources each overridden field does not use, for the fields that leave any out.
     *
     * @return array<string, list<MetadataSource>>
     */
    public function resolveUnused(): array
    {
        return array_filter(array_map(static fn(array $order): array => $order['unused'], $this->fieldOrders()), static fn(array $unused): bool => $unused !== []);
    }

    /**
     * Each overridden field's order. An absent or unreadable setting reads as the shipped overrides.
     *
     * @return array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}>
     */
    private function fieldOrders(): array
    {
        $result = $this->appSettingsRepository->getByKey(self::FIELD_SETTING_KEY);
        $this->resultHandler->log($result, __METHOD__);
        $payload = $result->isSuccess() ? $result->getValue() : null;
        $raw = is_array($payload) ? ($payload['value'] ?? null) : null;
        if (!is_array($raw)) {
            $defaults = self::shippedFieldOrders($problem);
            Result::success($problem ?? '', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return $defaults;
        }

        return self::completeFields($raw);
    }

    /**
     * {@see resolveFields()} as raw setting values, for the merge's per-source column maps.
     *
     * @return array<string, list<string>>
     */
    public function resolveFieldValues(): array
    {
        return array_map(MetadataSource::toValues(...), $this->resolveFields());
    }

    /**
     * Saves one field's own order, completed. An order equal to the main one is removed, as
     * {@see resetField()} removes one. A source the caller does not name keeps its side of
     * {@see UNUSED_MARK}, because the settings page lists only the sources that have a connection.
     *
     * @param list<MetadataSource> $used Highest first.
     * @param list<MetadataSource> $unused The sources the field does not read.
     * @return Result<bool>
     */
    public function saveField(string $field, array $used, array $unused): Result
    {
        if (!isset(self::FIELD_LABELS[$field])) {
            return Result::invalidArgumentFailure('No metadata field is called ' . $field . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $orders = $this->fieldOrders();
        $before = $orders[$field]['unused'] ?? [];
        $unnamed = static fn(MetadataSource $source): bool => !in_array($source, $used, true) && !in_array($source, $unused, true);
        $unused = [...$unused, ...array_values(array_filter($before, $unnamed))];
        $used = array_values(array_filter(
            self::complete($used, $field),
            static fn(MetadataSource $source): bool => !in_array($source, $unused, true),
        ));
        if ($unused === [] && $used === self::giving($this->resolve(), $field)) {
            unset($orders[$field]);
        } else {
            $orders[$field] = ['used' => $used, 'unused' => $unused];
        }

        return $this->storeFields($orders);
    }

    /**
     * Removes a field's own order, so it follows the main one and uses every source.
     *
     * @return Result<bool>
     */
    public function resetField(string $field): Result
    {
        $orders = $this->fieldOrders();
        unset($orders[$field]);

        return $this->storeFields($orders);
    }

    /**
     * @param array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}> $orders
     * @return Result<bool>
     */
    private function storeFields(array $orders): Result
    {
        return $this->appSettingsRepository->upsertJson(self::FIELD_SETTING_KEY, array_map(
            static fn(array $order): array => [
                ...MetadataSource::toValues($order['used']),
                ...($order['unused'] === [] ? [] : [self::UNUSED_MARK, ...MetadataSource::toValues($order['unused'])]),
            ],
            $orders,
        ));
    }

    /**
     * Whether a field's order is the one the app ships: its shipped override, or no order of its
     * own for a field that ships following Metadata Priority.
     *
     * @param list<MetadataSource>|null $used The field's own order, or null when it follows Metadata Priority.
     * @param list<MetadataSource> $unused The sources the field does not use.
     */
    public static function isShippedFieldOrder(string $field, ?array $used, array $unused): bool
    {
        $shipped = self::shippedFieldOrders($problem)[$field] ?? null;

        return $shipped === null ? $used === null : $used === $shipped['used'] && $unused === $shipped['unused'];
    }

    /**
     * The shipped field overrides' orders, without the sources a field does not use.
     *
     * @return array<string, list<MetadataSource>>
     */
    public static function fieldDefaults(?string &$problem): array
    {
        return array_map(static fn(array $order): array => $order['used'], self::shippedFieldOrders($problem));
    }

    /**
     * The shipped field overrides, from the one declared default in {@see SettingsRegistry},
     * each completed against {@see MetadataSource::cases()}.
     *
     * @return array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}>
     */
    private static function shippedFieldOrders(?string &$problem): array
    {
        $problem = null;
        $decoded = Json::decodeValue(SettingsRegistry::defaultFor(self::FIELD_SETTING_KEY), $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::file('Shipped metadata field precedence default', dirname(__DIR__, 2) . '/Config/SettingsRegistry.php', $jsonError ?? 'Expected an object.', 'no field overrides');
        }

        return self::completeFields(is_array($decoded) ? $decoded : []);
    }

    /** The name a canonical title field has in the Metadata Priority section. */
    public static function fieldLabel(string $field): string
    {
        return self::FIELD_LABELS[$field] ?? $field;
    }

    /**
     * The unlisted sources a field's order ranks against a listed one otherwise than the main
     * order does. While every one of them is unlisted, the field resolves as the main order does.
     *
     * @param list<MetadataSource> $field The field's order.
     * @param list<MetadataSource> $main The main order.
     * @param list<MetadataSource> $listed The sources that have a connection.
     * @return list<MetadataSource>
     */
    public static function fieldOrderWaitsOn(array $field, array $main, array $listed): array
    {
        $listedAbove = static function (array $order, MetadataSource $source) use ($listed): array {
            $above = [];
            foreach ($order as $candidate) {
                if ($candidate === $source) {
                    break;
                }
                if (in_array($candidate, $listed, true)) {
                    $above[] = $candidate->value;
                }
            }
            sort($above);

            return $above;
        };

        $waits = [];
        foreach ($field as $source) {
            if (!in_array($source, $listed, true) && $listedAbove($field, $source) !== $listedAbove($main, $source)) {
                $waits[] = $source;
            }
        }

        return $waits;
    }

    /** Why a field ships with an order of its own, or '' for a field that ships with none. */
    public static function fieldReason(string $field): string
    {
        return self::FIELD_REASONS[$field] ?? '';
    }

    /**
     * Every canonical title field a field override may name, in the order the section lists them.
     *
     * @return list<string>
     */
    public static function fields(): array
    {
        return array_keys(self::FIELD_LABELS);
    }

    /**
     * Persists an ordering. The stored list is completed first, so a caller that posts a
     * partial order cannot drop a source from the merge.
     *
     * @param list<MetadataSource> $sources
     * @return Result<bool>
     */
    public function save(array $sources): Result
    {
        return $this->appSettingsRepository->upsertJson(
            self::SETTING_KEY,
            MetadataSource::toValues(self::complete($sources)),
        );
    }

    /**
     * The shipped order, decoded from the one declared default in {@see SettingsRegistry} and
     * completed against {@see MetadataSource::cases()}. The registry owns the order of today's
     * sources and the catalog owns the set, so a media server the default omits still ranks.
     *
     * @return list<MetadataSource>
     */
    public static function defaults(?string &$problem): array
    {
        $problem = null;
        $decoded = Json::decodeValue(SettingsRegistry::defaultFor(self::SETTING_KEY), $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = StoredJsonProblem::file('Shipped metadata source precedence default', dirname(__DIR__, 2) . '/Config/SettingsRegistry.php', $jsonError ?? 'Expected an array or object.', 'the complete source order');
        }

        return self::complete(is_array($decoded) ? MetadataSource::fromValues($decoded) : []);
    }

    /**
     * The sources that may give a field.
     *
     * @param list<MetadataSource> $sources
     * @return list<MetadataSource>
     */
    private static function giving(array $sources, string $field): array
    {
        return array_values(array_filter($sources, static fn(MetadataSource $source): bool => $source->mayGive($field)));
    }

    /**
     * The known fields of a stored map, each order completed. A source the stored order omits goes
     * where {@see complete()} puts it, so one that follows an unused source is unused too.
     *
     * @param array<mixed> $raw
     * @return array<string, array{used: list<MetadataSource>, unused: list<MetadataSource>}>
     */
    private static function completeFields(array $raw): array
    {
        $fields = [];
        foreach ($raw as $field => $order) {
            if (!is_string($field) || !isset(self::FIELD_LABELS[$field]) || !is_array($order)) {
                continue;
            }
            $sides = self::sidesOf($order);
            $all = self::complete([...$sides['used'], ...$sides['unused']], $field);
            $from = array_find_key($all, static fn(MetadataSource $source): bool => in_array($source, $sides['unused'], true)) ?? count($all);
            $fields[$field] = ['used' => array_slice($all, 0, $from), 'unused' => array_slice($all, $from)];
        }

        return $fields;
    }

    /**
     * The two sides of a posted or stored list, parted at {@see UNUSED_MARK}.
     *
     * @param array<mixed> $values
     * @return array{used: list<MetadataSource>, unused: list<MetadataSource>}
     */
    public static function sidesOf(array $values): array
    {
        $mark = array_search(self::UNUSED_MARK, array_values($values), true);

        return [
            'used'   => MetadataSource::fromValues($mark === false ? $values : array_slice($values, 0, $mark)),
            'unused' => $mark === false ? [] : MetadataSource::fromValues(array_slice($values, $mark + 1)),
        ];
    }

    /**
     * Inserts every source the given list omits right after the last listed source that
     * {@see MetadataSource::cases()} ranks ahead of it, or last when none is listed.
     *
     * A new media server therefore follows the listed media servers. In the shipped order and
     * in any saved order that keeps `mediainfo` below them, it lands above `mediainfo`. NFO files
     * follow the media servers in the order of an id, and the metadata providers in the
     * order of the collection. A source that never gives the field leaves its order.
     *
     * @param list<MetadataSource> $sources
     * @return list<MetadataSource>
     */
    private static function complete(array $sources, string $field = ''): array
    {
        $ahead = [];
        $cases = match (true) {
            in_array($field, ChosenSourceOrders::ID_FIELDS, true) => self::idCases(),
            $field === 'collection'                               => self::collectionCases(),
            default                                               => MetadataSource::cases(),
        };
        $sources = self::giving($sources, $field);
        foreach (self::giving($cases, $field) as $source) {
            if (!in_array($source, $sources, true)) {
                $position = count($sources);
                foreach ($sources as $index => $listed) {
                    if (in_array($listed, $ahead, true)) {
                        $position = $index + 1;
                    }
                }
                array_splice($sources, $position, 0, [$source]);
            }
            $ahead[] = $source;
        }

        return $sources;
    }

    /**
     * Every source, with the metadata providers and then NFO files right after the media managers.
     *
     * @return list<MetadataSource>
     */
    private static function collectionCases(): array
    {
        $managers = MetadataSource::from(MetadataSource::SERVARR);
        $nfo = MetadataSource::from(MetadataSource::NFO);
        $providers = array_filter(MetadataSource::cases(), static fn(MetadataSource $source): bool => $source->isMetadataProvider());
        $first = [$managers, ...array_values($providers), $nfo];

        return [...$first, ...array_values(array_filter(MetadataSource::cases(), static fn(MetadataSource $source): bool => !in_array($source, $first, true)))];
    }

    /**
     * Every source, with NFO files after the media servers.
     *
     * @return list<MetadataSource>
     */
    private static function idCases(): array
    {
        $nfo = MetadataSource::from(MetadataSource::NFO);
        $sources = array_values(array_filter(MetadataSource::cases(), static fn(MetadataSource $source): bool => $source !== $nfo));
        $afterServers = array_find_key($sources, static fn(MetadataSource $source): bool => $source->isMetadataProvider() || $source->value === MetadataSource::MEDIAINFO);
        array_splice($sources, $afterServers ?? count($sources), 0, [$nfo]);

        return $sources;
    }
}
