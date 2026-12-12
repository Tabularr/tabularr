<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsRepository;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleContentFactsServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SRT = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:41:58,000 --> 00:42:01,250\nThe last thing anyone says.\n\n";

    private SqliteConnection $db;
    private SubtitleContentFactsService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $this->service = new SubtitleContentFactsService(
            new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview), new SubtitleFactsRules($config)),
            new SubtitleContentFactsRepository($main, $logger, new SqliteRunnerFactory()),
            new SubtitleComparisonRepository($main, $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
            $logger,
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private static function hashOf(string $bytes): string
    {
        return SubtitleContentHash::ofBytes($bytes);
    }

    private function rows(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_subtitle_content_facts');
    }

    /** @return list<mixed> The first column of each row the query returns. */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $sql);
        $rows = $result->fetchAll();
        self::assertNotFalse($rows, $sql);

        return array_map(static fn(array $row): mixed => reset($row), $rows);
    }

    public function testRememberedFactsAreKnownWithoutTheFile(): void
    {
        $facts = $this->service->remember(self::hashOf(self::SRT), self::SRT, 'srt');

        self::assertSame(1, $facts->cleanRemovals);
        self::assertEquals([self::hashOf(self::SRT) => $facts], $this->service->known([self::hashOf(self::SRT), 'other']));
    }

    /** The same content arriving again is not read again, which a second Bazarr call of the same upgrade does. */
    public function testRememberingTheSameContentTwiceKeepsOneRow(): void
    {
        $this->service->remember('h', self::SRT, 'srt');
        $this->service->remember('h', 'not read again', 'srt');

        self::assertSame(1, $this->rows());
        self::assertSame(2, $this->service->known(['h'])['h']->cueCount);
    }

    public function testMissingFactsAreReadFromTheFile(): void
    {
        $path = $this->createTemporaryFile('facts', 'Show - S01E02.en.srt');
        file_put_contents($path, self::SRT);

        $found = $this->service->readMissing([self::hashOf(self::SRT) => $path])->getValue();

        self::assertSame(2, $found[self::hashOf(self::SRT)]->cueCount);
        self::assertSame(1, $this->rows());
    }

    /** A file that changed since its row was listed keeps no facts under the old hash. */
    public function testAFileThatChangedKeepsNoFactsUnderTheOldHash(): void
    {
        $path = $this->createTemporaryFile('facts', 'Show - S01E02.en.srt');
        file_put_contents($path, self::SRT . "3\n00:43:00,000 --> 00:43:01,000\nAdded later.\n\n");

        $found = $this->service->readMissing([self::hashOf(self::SRT) => $path])->getValue();

        self::assertSame([], $found);
        self::assertSame(0, $this->rows());
    }

    public function testAFileThatIsGoneIsSkipped(): void
    {
        $found = $this->service->readMissing(['h' => $this->createTemporaryDirectory('facts') . '/gone.srt']);

        self::assertTrue($found->isSuccess());
        self::assertSame([], $found->getValue());
    }

    /** One request reads at most READ_LIMIT files, so a page of many unread rows fills over several requests. */
    public function testOneRequestReadsAtMostTheLimit(): void
    {
        $dir = $this->createTemporaryDirectory('facts');
        $paths = [];
        for ($i = 0; $i < SubtitleContentFactsService::READ_LIMIT + 5; $i++) {
            $bytes = "1\n00:00:01,000 --> 00:00:02,000\nCue " . $i . ".\n\n";
            file_put_contents($dir . '/' . $i . '.srt', $bytes);
            $paths[self::hashOf($bytes)] = $dir . '/' . $i . '.srt';
        }

        self::assertCount(SubtitleContentFactsService::READ_LIMIT, $this->service->readMissing($paths)->getValue());
        self::assertCount(SubtitleContentFactsService::READ_LIMIT + 5, $this->service->readMissing($paths)->getValue());
    }

    /** A lost table answers no facts rather than a failure, so the page shows its rows as not read yet. */
    public function testALostTableAnswersNoFacts(): void
    {
        $this->db->exec('DROP TABLE runtime.cache_subtitle_content_facts');

        self::assertSame([], $this->service->known(['h']));
        self::assertSame(2, $this->service->remember('h', self::SRT, 'srt')->cueCount);
    }

    /** A row listed from a whole library carries an edge key, and its facts are kept under it and the content hash. */
    public function testAnEdgeKeyedRowIsReadAndKeptUnderBothKeys(): void
    {
        $path = $this->createTemporaryFile('facts', 'Show - S01E02.en.srt');
        file_put_contents($path, self::SRT);
        $edgeKey = SubtitleChecks::EDGE_KEY_PREFIX . 'ab12:' . strlen(self::SRT);

        $found = $this->service->readMissing([$edgeKey => $path])->getValue();

        self::assertSame(2, $found[$edgeKey]->cueCount);
        self::assertEqualsCanonicalizing([$edgeKey, self::hashOf(self::SRT)], array_keys($this->service->known([$edgeKey, self::hashOf(self::SRT)])));
        self::assertSame(2, $this->rows());
    }

    /**
     * A subtitle another program rewrote in place keeps its facts under a key of its listed hash
     * and its stamp. Storing a new version deletes the facts and the timing comparisons of the
     * file's other versions, and keeps the rows of other files and the facts kept under the
     * content hash, which another file may share.
     */
    public function testANewVersionOfARewrittenFileDeletesTheRowsOfItsOtherVersions(): void
    {
        $listed = str_repeat('a', 32);
        $other = str_repeat('b', 32);
        foreach ([$listed . '@10:1', $listed . '@11:2', $other . '@10:1'] as $key) {
            $this->service->keep($key, $this->service->remember('seed', self::SRT, 'srt'));
            $this->db->exec("INSERT INTO runtime.cache_subtitle_timing_comparisons
                (subtitle_key, video_file_id, video_stamp, rules_key, status, reference_name, reference_key, method, offset_ms, speed,
                 agreeing, subject_lines, reference_lines, confidence, compared_at)
                VALUES ('" . $key . "', 7, '1:1', 'r', 'agrees', '', '', '', 0, 'none', 0, 0, 0, 0.0, 1)");
        }
        $path = $this->createTemporaryFile('facts', 'Show - S01E02.en.srt');
        file_put_contents($path, self::SRT);
        $now = SubtitleContentFactsService::versionKey($listed, (string) strlen(self::SRT) . ':3');

        self::assertTrue($this->service->readMissing([$now => $path])->isSuccess());

        $facts = $this->column('SELECT content_hash FROM runtime.cache_subtitle_content_facts ORDER BY content_hash');
        $comparisons = $this->column('SELECT subtitle_key FROM runtime.cache_subtitle_timing_comparisons ORDER BY subtitle_key');
        self::assertEqualsCanonicalizing([self::hashOf(self::SRT), $now, $other . '@10:1', 'seed'], $facts);
        self::assertSame([$other . '@10:1'], $comparisons);
    }
}
