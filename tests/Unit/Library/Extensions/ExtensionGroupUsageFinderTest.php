<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupUsageFinder;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class ExtensionGroupUsageFinderTest extends TestCase
{
    private Config&Stub $config;
    private SqliteConnection $db;
    private TitleTagRuleRepository $rules;
    private ExtensionGroupUsageFinder $finder;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->rules = new TitleTagRuleRepository($main, $logger, new SqliteRunnerFactory(), new ResultHandler($logger));
        $this->finder = new ExtensionGroupUsageFinder($this->config, $this->rules);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @param array<string, string> $answers */
    private function settingAnswers(array $answers): void
    {
        $this->config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $answers[$key] ?? '',
        );
    }

    public function testFindsNoUsageWhenNoFieldReferencesTheGroup(): void
    {
        $this->settingAnswers(['library.exclude.ignore_extensions' => 'nfo, txt']);

        self::assertSame([], $this->finder->describeUsage('subtitle'));
    }

    public function testFindsTheOneFieldThatReferencesTheGroup(): void
    {
        $this->settingAnswers(['library.exclude.ignore_extensions' => '@subtitle, nfo']);

        self::assertSame([NameMark::fromStars('*Exclude Extensions* under *Indexing Scope*')], $this->finder->describeUsage('subtitle'));
    }

    public function testFindsEveryFieldThatReferencesTheGroup(): void
    {
        $this->settingAnswers([
            'library.exclude.ignore_extensions'    => '@video',
            'library.exclude.no_enrich_extensions' => '@video, nfo',
            'library.index.only_extensions'        => 'mkv',
            'library.enrich.only_extensions'       => '@video',
        ]);

        self::assertSame(
            [NameMark::fromStars('*Exclude Extensions* under *Indexing Scope*'), NameMark::fromStars('*Exclude Extensions* under *MediaInfo and Matching*'), NameMark::fromStars('*Only These Extensions* under *MediaInfo and Matching*')],
            $this->finder->describeUsage('video'),
        );
    }

    public function testIsCaseInsensitiveAndIgnoresAPartialNameMatch(): void
    {
        $this->settingAnswers(['library.exclude.ignore_extensions' => '@Video, @videotape']);

        self::assertSame([NameMark::fromStars('*Exclude Extensions* under *Indexing Scope*')], $this->finder->describeUsage('video'));
    }

    public function testAnEmptyGroupNameFindsNothing(): void
    {
        $this->settingAnswers(['library.exclude.ignore_extensions' => '@']);

        self::assertSame([], $this->finder->describeUsage(''));
    }

    /** A rule names a group in its File Extensions, in any case, and a longer name or a rule on every file does not count. */
    public function testNamesTheAutoTaggingRulesWhoseFileExtensionsNameTheGroup(): void
    {
        foreach (['4K' => '@video, @disc', 'Tapes' => '@videotape', 'Every File' => '', 'Shouted' => '@VIDEO'] as $name => $fileExtensions) {
            $saved = $this->rules->saveRow(null, $name, TitleTagRuleService::normalizedName($name), true, 'maintain', 'any_file', $fileExtensions, []);
            self::assertTrue($saved->isSuccess(), $saved->getMessage());
        }

        self::assertSame(['4K', 'Shouted'], $this->finder->titleTagRulesNaming('Video')->getValue());
        self::assertSame(['4K'], $this->finder->titleTagRulesNaming('disc')->getValue());
        self::assertSame([], $this->finder->titleTagRulesNaming('')->getValue());
    }

    public function testARuleListThatCannotBeReadIsAFailure(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tag_definition_tags'));
        self::assertTrue($this->db->exec('DROP TABLE tag_definitions'));

        self::assertTrue($this->finder->titleTagRulesNaming('video')->isFailure());
    }
}
