<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The provider's own id of the record each title stands on, for a compare with its NFO file's.
 *
 * It answers for the records the merge holds a file against: a provider's winning row that is fetched,
 * that stands neither on a file's id nor on a search nobody confirmed.
 */
class NfoRecordIds
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * Each given title's records, by title id and then by provider type. The list is a chunk.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<string, array{scheme: ExternalIdScheme, id: string, confirmed: bool}>>>
     */
    public function of(array $titleIds): Result
    {
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the fragment's column is a literal of this class */
            'SELECT p.media_title_id, p.service, p.match_kind, p.match_source, p.provider_id,
                    CASE p.provider_id WHEN CAST(p.tmdb_id AS TEXT) THEN :tmdb WHEN CAST(p.tvdb_id AS TEXT) THEN :tvdb END AS scheme
               FROM metadataprovider_titles p
              WHERE ' . $in->sql . ' AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . ' ORDER BY p.connection_id DESC, p.id DESC',
            [
                ...$in->bindings,
                ':tmdb' => [ExternalIdScheme::Tmdb->value, SQLITE3_TEXT],
                ':tvdb' => [ExternalIdScheme::Tvdb->value, SQLITE3_TEXT],
            ],
            'nfoRecordIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        // The lowest connection's row of a provider that is on comes last, as the one the merge reads.
        $winning = [];
        foreach ($rows->getValue() as $row) {
            $winning[RowCast::int($row['media_title_id'] ?? null)][RowCast::string($row['service'] ?? null)] = $row;
        }
        $out = [];
        foreach ($winning as $titleId => $services) {
            foreach ($services as $service => $row) {
                $scheme = ExternalIdScheme::tryFrom(RowCast::string($row['scheme'] ?? null));
                $matchKind = MetadataProviderMatchKind::tryFrom(RowCast::string($row['match_kind'] ?? null));
                if ($scheme !== null && $matchKind !== MetadataProviderMatchKind::Search && ($row['match_source'] ?? null) !== MetadataProviderAnchor::NFO_SOURCE) {
                    $out[$titleId][$service] = [
                        'scheme'    => $scheme,
                        'id'        => RowCast::string($row['provider_id'] ?? null),
                        'confirmed' => $matchKind === MetadataProviderMatchKind::User,
                    ];
                }
            }
        }

        return Result::successWithArray($out, 'Provider records read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
