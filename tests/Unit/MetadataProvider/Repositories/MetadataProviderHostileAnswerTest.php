<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tvdb\TvdbEpisodeMapper;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\Core\Utils\Cast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeWrite;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Recorded TMDB and TheTVDB answers with some of their values replaced by ones a provider should
 * never send, read by the mappers and written by the repositories.
 *
 * Each round swaps a few values, anywhere in the answer, for a null, an empty list, a list where a
 * text belongs, a text where a number belongs, a number past 64 bits, a negative number, a very
 * long text, or a text of odd characters. The mapper must read every such answer without a PHP
 * warning or an exception, and the repositories must store what it read, because one refused
 * statement fails the whole chunk of titles a pass writes together. The seed is fixed, so a
 * failure names the same answer on every run.
 */
final class MetadataProviderHostileAnswerTest extends LibraryMutationDatabaseTest
{
    private const int ROUNDS = 150;

    private MetadataProviderTitleRepository $titles;
    private MetadataProviderDetailRepository $details;
    private MetadataProviderEpisodeRepository $episodes;

    /** @var list<string> The PHP warnings and notices the mappers raised. */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/library/T1', 'series', '2026-01-01', '2026-01-01')");
        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $this->titles = new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, $owed);
        $this->details = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
        $this->episodes = new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, $owed);
        set_error_handler(function (int $level, string $message, string $file, int $line): bool {
            $this->warnings[] = $message . ' at ' . basename($file) . ':' . $line;

            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    public function testATitleAnswerWithValuesNoProviderShouldSendIsReadAndStored(): void
    {
        $random = new Randomizer(new Mt19937(20261129));
        foreach (['themoviedb', 'thetvdb'] as $product) {
            foreach (glob(dirname(__DIR__, 3) . '/Fixtures/Contracts/' . $product . '/title-*.json') ?: [] as $file) {
                $case = basename($file, '.json');
                $kind = str_contains($case, 'movie') ? MediaKind::Movie : MediaKind::Series;
                $answer = self::answer($product, $case);
                for ($round = 0; $round < self::ROUNDS; $round++) {
                    $hostile = self::spoiled($answer, $random);
                    $title = $product === 'themoviedb'
                        ? TmdbTitleMapper::title($hostile, $kind, 'US', true)
                        : TvdbTitleMapper::title(Cast::toStringKeyedArray($hostile['data'] ?? null), $kind, 'eng', 'usa', true, true);
                    $this->storeTitle($product === 'themoviedb' ? 3 : 4, $product, $title, $case . ' round ' . $round);
                }
            }
        }

        self::assertSame([], array_values(array_unique($this->warnings)));
    }

    public function testAnEpisodeAnswerWithValuesNoProviderShouldSendIsReadAndStored(): void
    {
        $random = new Randomizer(new Mt19937(20261130));
        $order = new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, EpisodeOrder::Aired->label());
        $cases = [
            ['themoviedb', 'episodes-aired'], ['themoviedb', 'episodes-finales'], ['themoviedb', 'episodes-group'],
            ['thetvdb', 'episodes-official'], ['thetvdb', 'episodes-specials-2'], ['thetvdb', 'episodes-alternate'],
        ];
        foreach ($cases as [$product, $case]) {
            $answer = self::answer($product, $case);
            for ($round = 0; $round < self::ROUNDS; $round++) {
                $hostile = self::spoiled($answer, $random);
                $list = match (true) {
                    $case === 'episodes-group' => TmdbEpisodeMapper::groupList($hostile, $order),
                    $product === 'themoviedb'  => TmdbEpisodeMapper::airedList([$hostile], $order),
                    default                    => TvdbEpisodeMapper::list([$hostile], $order),
                };
                $this->storeEpisodes($product === 'themoviedb' ? 3 : 4, $product, $list, $case . ' round ' . $round);
            }
        }

        self::assertSame([], array_values(array_unique($this->warnings)));
    }

    private function storeTitle(int $connection, string $service, MetadataProviderTitle $title, string $round): void
    {
        $saved = $this->titles->saveMany([new MetadataProviderTitleWrite(
            1,
            $connection,
            $service,
            new MetadataProviderAnchor($title->providerId === '' ? '1' : $title->providerId, MetadataProviderMatchKind::SourceId, 'servarr', ExternalIdScheme::Tmdb),
            null,
            $title,
            new MetadataProviderLocale('en-US', 'US'),
            true,
        )]);
        self::assertTrue($saved->isSuccess(), $round . ': ' . $saved->getMessage());
        if ($title->details !== null) {
            $rows = $this->details->replace(1, $connection, $title->details);
            self::assertTrue($rows->isSuccess(), $round . ': ' . $rows->getMessage());
        }
    }

    private function storeEpisodes(int $connection, string $service, MetadataProviderEpisodeList $list, string $round): void
    {
        if ($this->rows("SELECT 1 FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = {$connection}") === []) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                VALUES (1, {$connection}, '{$service}', '1', 'source_id', '2026-01-01', '2026-01-01', '2026-01-01')");
        }
        $saved = $this->episodes->saveMany([new MetadataProviderEpisodeWrite(
            1,
            $connection,
            $service,
            new ResolvedEpisodeOrder(EpisodeOrder::Aired, EpisodeOrderSource::Default),
            [],
            $list,
            'en-US',
            true,
        )]);
        self::assertTrue($saved->isSuccess(), $round . ': ' . $saved->getMessage());
    }

    /**
     * The answer with a few of its values, at any depth, swapped for hostile ones.
     *
     * @param array<array-key, mixed> $answer
     * @return array<array-key, mixed>
     */
    private static function spoiled(array $answer, Randomizer $random): array
    {
        $paths = [];
        self::paths($answer, [], $paths);
        $swaps = $random->getInt(1, 12);
        for ($swap = 0; $swap < $swaps && $paths !== []; $swap++) {
            $path = $paths[$random->getInt(0, count($paths) - 1)];
            self::set($answer, $path, self::hostileValue($random));
        }

        return $answer;
    }

    /**
     * Every path to a value of the answer, a list or an object counting as a value too.
     *
     * @param array<array-key, mixed> $node
     * @param list<array-key> $prefix
     * @param list<list<array-key>> $paths
     */
    private static function paths(array $node, array $prefix, array &$paths): void
    {
        foreach ($node as $key => $value) {
            $path = [...$prefix, $key];
            $paths[] = $path;
            if (is_array($value) && count($path) < 6) {
                self::paths($value, $path, $paths);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<array-key> $path
     */
    private static function set(array &$node, array $path, mixed $value): void
    {
        $key = array_shift($path);
        if ($key === null || !array_key_exists($key, $node)) {
            return;
        }
        if ($path === []) {
            $node[$key] = $value;

            return;
        }
        if (is_array($node[$key])) {
            self::set($node[$key], $path, $value);
        }
    }

    private static function hostileValue(Randomizer $random): mixed
    {
        $values = [
            null, [], [[]], ['a' => ['b' => 1]], [1, 'two', null], true, false, 0, -1, -2147483649, PHP_INT_MAX, PHP_INT_MIN,
            1.0e30, -1.0e30, 0.5, '', ' ', '0', '-5', '1e30', '99999999999999999999', '0000-00-00', '2026-13-45',
            '9999-12-31T23:59:59.999Z', str_repeat('x', 5000), "line\nbreak\ttab", "nul\0byte", "' OR 1=1 --", '"><script>', "\u{202E}reversed",
            "\u{1F600}", "\xC3\x28", 'http://', 'javascript:alert(1)', 'https://example.com/' . str_repeat('a', 3000), 'TT0000001', 'Q', '10.5240/zzzz',
        ];

        return $values[$random->getInt(0, count($values) - 1)];
    }

    /** @return array<string, mixed> */
    private static function answer(string $product, string $case): array
    {
        $recorded = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $recorded, is_string($recorded) ? $recorded : '');

        return Cast::toStringKeyedArray($recorded->bodyArray());
    }
}
