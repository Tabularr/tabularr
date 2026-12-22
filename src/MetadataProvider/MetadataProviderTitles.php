<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * Reads titles from a metadata provider by its ids, converts another scheme's id, searches by
 * name and year, and lists the ids that changed on a day. Every metadata provider type
 * implements it.
 *
 * Each call takes the caller's {@see MetadataProviderPass}, which a refused key or a run of
 * network failures ends. A call on an ended pass answers its failure without a request.
 */
interface MetadataProviderTitles extends ConnectionPort
{
    /** The id scheme the provider's own ids belong to. */
    public function idScheme(): ExternalIdScheme;

    /**
     * The titles the provider holds under its own ids, keyed as the requests are. A failure
     * whose reason is {@see MetadataProviderFailure::NotFound} means the provider holds no
     * title under that id. Each request names the locale it is asked in, so one call can ask one
     * id in two languages. A request whose `credits` is true also answers the title's people, and
     * any other answers them as null.
     *
     * @param array<int, array{kind: MediaKind, id: string, locale: MetadataProviderLocale, credits?: bool}> $requests
     * @return array<int, Result<MetadataProviderTitle>>
     */
    public function titles(Connection $connection, array $requests, MetadataProviderPass $pass): array;

    /**
     * The provider's id for the title another scheme's id names, or an empty string when the
     * provider knows no such title.
     *
     * @return Result<string>
     */
    public function convert(Connection $connection, MediaKind $kind, ExternalIdScheme $scheme, string $externalId, MetadataProviderPass $pass): Result;

    /**
     * The provider's id for the title of `$kind` that one of the provider's own web addresses
     * names, or an empty string when the address is not one of its title pages or names no
     * title the provider holds. An address that names the title by a slug costs a request.
     *
     * @return Result<string>
     */
    public function addressId(Connection $connection, MediaKind $kind, string $address, MetadataProviderPass $pass): Result;

    /**
     * The forms of a name this provider's search is retried in after every form the matcher
     * tries for all providers has found nothing.
     *
     * @return list<MatchQueryForm>
     */
    public function searchRetries(): array;

    /**
     * The provider's candidates for each name and optional year, keyed as the requests are,
     * each list in the provider's own order. A blank name answers an empty list without a
     * request. Titles the provider marks as adult are candidates too, because the matcher
     * matches files the user already has.
     *
     * @param array<int, array{kind: MediaKind, name: string, year: ?int}> $requests
     * @return array<int, Result<list<MetadataProviderCandidate>>>
     */
    public function searches(Connection $connection, array $requests, MetadataProviderLocale $locale, MetadataProviderPass $pass): array;

    /**
     * The ids of the titles of one kind the provider changed on one UTC day, `Y-m-d`.
     *
     * A failure whose reason is {@see MetadataProviderFailure::FeedDayUnlisted} is a day the
     * provider cannot list in full, and the caller asks each title of that kind about the day
     * through {@see changedOnDay()}. Any other failure, a status of 500 or a page that is no JSON
     * included, is a read that failed, and the caller reads the day again later.
     *
     * @return Result<list<string>>
     */
    public function changedIds(Connection $connection, MediaKind $kind, string $day, MetadataProviderPass $pass): Result;

    /**
     * Whether each title changed on one UTC day, `Y-m-d`, asked of the title's own change list,
     * for a day {@see changedIds()} cannot list in full. The answers are keyed as the provider ids
     * are. A failed answer says nothing of the title, so the caller fetches that title in full.
     * A provider that keeps no change list per title answers null, and the caller fetches every
     * title of that kind it fetched before the day ended.
     *
     * @param array<int, string> $providerIds Provider id by the caller's own key.
     * @return array<int, Result<bool>>|null
     */
    public function changedOnDay(Connection $connection, MediaKind $kind, array $providerIds, string $day, MetadataProviderPass $pass): ?array;
}
