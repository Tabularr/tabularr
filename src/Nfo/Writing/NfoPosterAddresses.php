<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Artwork\ProviderArtworkSources;
use App\MetadataProvider\MetadataProviderArtworkRegistry;

/**
 * The public addresses of a title's poster, its seasons' posters, and its episodes' pictures, from TMDB and
 * TheTVDB alone, in the order Metadata Priority ranks them. See docs/NFO_FILES.md "Poster addresses".
 *
 * An address comes from the provider's own public image host, which its adapter builds and checks, so none
 * names a media server, a media manager, or Tabularr, and none holds a key.
 */
class NfoPosterAddresses
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ProviderArtworkSources $sources,
        private readonly MetadataProviderArtworkRegistry $artwork,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param list<string> $without The providers to leave out.
     * @return Result<NfoPosters>
     */
    public function of(int $titleId, array $without): Result
    {
        $title = null;
        foreach ($this->sources->title($titleId) as $row) {
            $title ??= $this->address($row['type'], $row['poster_path'], $without);
        }
        $numbers = $this->runner->fetchAll(
            'SELECT me.id, mv.number AS season, me.number AS episode FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE me.media_title_id = :title AND mv.number IS NOT NULL ORDER BY mv.number, me.number',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'nfoPosterEpisodes',
            LogCategory::forClass(self::class),
        );
        if ($numbers->isFailure()) {
            return $numbers;
        }
        $seasons = [];
        $entries = [];
        foreach ($numbers->getValue() as $row) {
            $season = RowCast::int($row['season'] ?? null);
            if (!array_key_exists($season, $seasons)) {
                $seasons[$season] = $this->first(array_map(static fn(array $source): array => ['type' => $source['type'], 'path' => $source['path']], $this->sources->season($titleId, $season)), $without);
            }
            $entries[RowCast::int($row['id'] ?? null)] = $this->first($this->sources->episode($titleId, $season, RowCast::int($row['episode'] ?? null)), $without);
        }

        return Result::successWithObject(new NfoPosters($title, array_filter($seasons), array_filter($entries)), '', LogLevel::Debug);
    }

    /**
     * @param list<array{type: string, path: string}> $rows
     * @param list<string> $without
     * @return array{address: string, source: string}|null
     */
    private function first(array $rows, array $without): ?array
    {
        foreach ($rows as $row) {
            $address = $this->address($row['type'], $row['path'], $without);
            if ($address !== null) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @param list<string> $without
     * @return array{address: string, source: string}|null
     */
    private function address(string $type, string $path, array $without): ?array
    {
        if ($path === '' || in_array($type, $without, true)) {
            return null;
        }
        $address = $this->artwork->forType($type)?->publicAddress($path);

        return $address === null ? null : ['address' => $address, 'source' => $type];
    }
}
