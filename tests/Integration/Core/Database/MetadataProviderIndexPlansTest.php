<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeText\SeriesTextRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Web\Query\FilterSetSourceBuilder;
use App\Web\Repositories\EpisodeOrderReviewRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each index of the `metadataprovider_` tables that a statement reads is the one SQLite picks for
 * that statement on the statistics of a large library, so removing it fails here, see
 * {@see EveryIndexIsNamedByAPlanTestTest}. A case runs the reader the app runs and plans every
 * statement it ran with EXPLAIN QUERY PLAN, or plans the key set of the filter rule the table
 * builds. A filter on a provider's Keywords, Companies, Ratings, or Official Lists finds the
 * matching names through the name's index and the titles linked to them through the link's.
 */
final class MetadataProviderIndexPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('metadataprovider-index-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /** @return array<string, array{0: \Closure(self): string, 1: string}> */
    public static function plans(): array
    {
        return [
            'the companies a Companies filter names' => [static fn(self $test): string => $test->planOfRule('thetvdb_details', 'companies', 'eq', ['HBO']), 'idx_metadataprovider_companies_name'],
            'the titles linked to the companies a filter names' => [static fn(self $test): string => $test->planOfRule('thetvdb_details', 'companies', 'eq', ['HBO']), 'idx_metadataprovider_title_companies_company'],
            'the keywords a Keywords filter names' => [static fn(self $test): string => $test->planOfRule('themoviedb_details', 'keywords', 'eq', ['heist']), 'idx_metadataprovider_keywords_name'],
            'the titles linked to the keywords a filter names' => [static fn(self $test): string => $test->planOfRule('themoviedb_details', 'keywords', 'eq', ['heist']), 'idx_metadataprovider_title_keywords_keyword'],
            'the lists an Official Lists filter names' => [static fn(self $test): string => $test->planOfRule('thetvdb_details', 'lists', 'eq', ['Marvel Cinematic Universe']), 'idx_metadataprovider_lists_name'],
            'the titles linked to the lists a filter names' => [static fn(self $test): string => $test->planOfRule('thetvdb_details', 'lists', 'eq', ['Marvel Cinematic Universe']), 'idx_metadataprovider_title_lists_list'],
            'the ratings a Ratings filter names' => [static fn(self $test): string => $test->planOfRule('themoviedb_details', 'ratings', 'eq', ['US: TV-MA']), 'idx_metadataprovider_ratings_label'],
            'the titles linked to the ratings a filter names' => [static fn(self $test): string => $test->planOfRule('themoviedb_details', 'ratings', 'eq', ['US: TV-MA']), 'idx_metadataprovider_title_ratings_rating'],
            'the provider seasons of the titles an episode order review shows' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(EpisodeOrderReviewRepository::class)->seasons([7, 8])->isSuccess()), 'idx_metadataprovider_entries_absolute'],
            'the provider episodes fetched before a time' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MetadataProviderEpisodeRepository::class)->deleteFetchedBefore('2026-11-01 00:00:00', 500)->isSuccess()), 'idx_metadataprovider_entries_fetched'],
            'the provider seasons fetched before a time' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MetadataProviderEpisodeRepository::class)->deleteFetchedBefore('2026-11-01 00:00:00', 500)->isSuccess()), 'idx_metadataprovider_volumes_fetched'],
            'the episode texts of a series by provider id' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(SeriesTextRepository::class)->episodes(7, 2, ['3254671', '3254672'])->isSuccess()), 'idx_metadataprovider_entries_provider_id'],
            'the episode orders fetched before a time' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(EpisodeOrderRepository::class)->deleteFetchedBefore('2026-11-01 00:00:00')->isSuccess()), 'idx_metadataprovider_episode_orders_fetched'],
            'the titles of a provider connection marked for a refetch' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MetadataProviderTitleRepository::class)->markRefetchDue(2, '2026-12-05 00:00:00', '2026-12-06')->isSuccess()), 'idx_metadataprovider_titles_provider_id'],
            'the titles due for a refetch on each day' => [static fn(self $test): string => $test->plansOfWhatRuns(static fn(): bool => $test->service(MetadataProviderTitleRepository::class)->titlesPerRefetchDueDay(2)->isSuccess()), 'idx_metadataprovider_titles_refetch_due'],
        ];
    }

    /** @param \Closure(self): string $plan */
    #[DataProvider('plans')]
    public function testTheStatementReadsItsIndex(\Closure $plan, string $index): void
    {
        self::assertMatchesRegularExpression('/USING (COVERING )?INDEX ' . $index . '\b/', $plan($this));
    }

    /**
     * The plan of the key set a filter rule reads, as the table's filter builds it.
     *
     * @param list<string> $values
     */
    private function planOfRule(string $source, string $field, string $operator, array $values): string
    {
        $set = FilterSetSourceBuilder::filterSetSourceForRule('plan', ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values], true);
        self::assertNotNull($set, 'The rule on ' . $source . '.' . $field . ' builds no key set.');

        return $this->explain($this->appDb(), $set->keySelectSql);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, by its text, one
     * plan after the other.
     *
     * @param callable(): bool $read
     */
    private function plansOfWhatRuns(callable $read): string
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH|UPDATE|DELETE|INSERT)\b/i', $sql) === 1) {
                $plans[] = $sql . "\n  => " . $this->explain($db, $sql);
            }
        }

        return implode("\n", $plans);
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
