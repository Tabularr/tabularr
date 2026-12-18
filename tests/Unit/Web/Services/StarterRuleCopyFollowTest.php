<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaTable\Presets\TemplateRecord;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\StarterRuleCopyFollow;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An Auto Tagging rule added from a starter follows the starter while nobody changes it: when a newer
 * Tabularr ships another form of the starter, the next start gives the rule that form and keeps its name,
 * its On switch, and its tags, and a rule a person changed in any way, its name included, is their own for
 * good. Turning a rule on is no change of it.
 */
#[ReadsFolders('web/assets/templates')]
final class StarterRuleCopyFollowTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../../..';

    /** A newer form of 4K: a title with a video track at least 3800 pixels wide. */
    private const string NEWER_DESCRIPTION = 'Tags a title with a video track at least 3800 pixels wide.';

    private SqliteConnection $db;
    private MainDatabase $main;
    private TitleTagRuleRepository $rules;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $this->main = $main;
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->rules = new TitleTagRuleRepository($main, $logger, new SqliteRunnerFactory(), new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A rule added from 4K, and one saved unchanged from Start From with the next number, take the newer
     * form and keep their names and switches, and a rule that is on reconciles again. The shipped starter,
     * and a second start, change nothing.
     */
    public function testAnUnchangedCopyFollowsANewerStarter(): void
    {
        $off = $this->add('4K');
        $on = $this->add('4K 2');
        self::assertTrue($this->db->exec("UPDATE tag_definitions SET enabled = 1 WHERE id = $on"));
        self::assertSame(0, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()), 'The shipped starter is the one saved.');
        $newer = $this->newerStarter();

        self::assertSame(2, $this->assertSucceeded($this->follow($newer)->follow()));

        foreach ([$off => ['4K', false], $on => ['4K 2', true]] as $ruleId => [$name, $enabled]) {
            $copy = $this->assertSucceeded($this->rules->storedCopy($ruleId));
            self::assertSame($name, $copy['name']);
            self::assertSame($enabled, $copy['enabled']);
            self::assertSame(self::NEWER_DESCRIPTION, $copy['config']['description'] ?? null);
            self::assertSame(['3800'], Cast::toStringKeyedArray(Cast::toList($copy['config']['conditions'] ?? [])[0] ?? [])['values'] ?? null);
        }
        self::assertSame([$on], $this->queued(), 'Only the rule that is on reconciles again.');
        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()), 'A second start changes nothing.');
    }

    /**
     * A start at which no starter rule changed reads the copies once and opens no write, because every
     * FrankenPHP worker runs the follow when it starts, before the first page it serves.
     */
    public function testAStartAtWhichNoStarterChangedOpensNoWrite(): void
    {
        $this->add('4K');
        $this->add('4K 2');

        [$followed, $statements] = $this->db->recordingStatements(fn(): int => $this->assertSucceeded($this->follow(self::APP_DIR)->follow()));

        self::assertSame(0, $followed);
        self::assertSame([], array_values(array_filter($statements, static fn(string $sql): bool => preg_match('/^\s*(BEGIN|SAVEPOINT|INSERT|UPDATE|DELETE)\b/i', $sql) === 1)), 'A start at which no template changed opens no write.');
        self::assertCount(1, $statements, 'It reads the copies once.');
    }

    /**
     * A rule that step 352 found under a name the starter had before takes the starter's present name when it
     * follows, as a copy of a column template does, while a rule with that name and a number keeps its name,
     * and a rule keeps the earlier name while another rule has the present one.
     */
    public function testACopyWithItsStartersEarlierNameTakesThePresentName(): void
    {
        $earlier = $this->saveFrom('Ultra HD');
        $numbered = $this->saveFrom('Ultra HD 2');
        foreach ([$earlier, $numbered] as $ruleId) {
            $copy = $this->assertSucceeded($this->rules->storedCopy($ruleId));
            $this->assertSucceeded($this->rules->noteTemplateRecord($ruleId, new TemplateRecord('4k', hash('sha256', 'an earlier form'), TemplateRecord::fingerprintOf($copy['config'], '', $copy['name']), 'Ultra HD')->json()));
        }

        self::assertSame(2, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()));

        self::assertSame('4K', $this->assertSucceeded($this->rules->storedCopy($earlier))['name']);
        self::assertSame('4K', TemplateRecord::fromJson($this->assertSucceeded($this->rules->storedCopy($earlier))['template_json'])?->templateName);
        self::assertSame('Ultra HD 2', $this->assertSucceeded($this->rules->storedCopy($numbered))['name']);
    }

    /** A rule keeps the starter's earlier name while another rule has the present one. */
    public function testACopyKeepsItsNameWhileAnotherRuleHasThePresentOne(): void
    {
        $this->saveFrom('4K', 'sync');
        $earlier = $this->saveFrom('Ultra HD');
        $copy = $this->assertSucceeded($this->rules->storedCopy($earlier));
        $this->assertSucceeded($this->rules->noteTemplateRecord($earlier, new TemplateRecord('4k', hash('sha256', 'an earlier form'), TemplateRecord::fingerprintOf($copy['config'], '', $copy['name']), 'Ultra HD')->json()));

        self::assertSame(1, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()));

        self::assertSame('Ultra HD', $this->assertSucceeded($this->rules->storedCopy($earlier))['name']);
        self::assertSame('Ultra HD', TemplateRecord::fromJson($this->assertSucceeded($this->rules->storedCopy($earlier))['template_json'])?->templateName);
    }

    /** A rule a person renamed, or changed and set back, is theirs, while one they only turned on follows. */
    public function testAChangedCopyIsThePersonsOwn(): void
    {
        $renamed = $this->add('4K');
        $this->save($renamed, 'Ultra HD');
        $setBack = $this->add('4K 2');
        $this->save($setBack, '4K 2', 'sync');
        $this->save($setBack, '4K 2');
        $turnedOn = $this->add('4K 3');
        $this->save($turnedOn, '4K 3', null, true);

        self::assertSame(1, $this->assertSucceeded($this->follow($this->newerStarter())->follow()));

        self::assertNull(TemplateRecord::fromJson($this->assertSucceeded($this->rules->storedCopy($renamed))['template_json']));
        self::assertNull(TemplateRecord::fromJson($this->assertSucceeded($this->rules->storedCopy($setBack))['template_json']));
        self::assertSame(self::NEWER_DESCRIPTION, $this->assertSucceeded($this->rules->storedCopy($turnedOn))['config']['description'] ?? null);
    }

    /** A rule saved from a starter with a change, or under another name, keeps no record from the start. */
    public function testARuleSavedWithAChangeKeepsNoRecord(): void
    {
        $changed = $this->saveFrom('4K', 'sync');
        $named = $this->saveFrom('Big Pictures');

        self::assertFalse($this->assertSucceeded($this->follow(self::APP_DIR)->noteCopy('4k', $changed)));
        self::assertFalse($this->assertSucceeded($this->follow(self::APP_DIR)->noteCopy('4k', $named)));
    }

    /**
     * A starter a later version renames keeps its ID, so a rule saved unchanged from it follows it and takes
     * its new name, as a copy of a track template does, while a rule with the name and a number keeps its
     * name and a rule a person changed stays as it is.
     */
    public function testACopyFollowsItsStarterThroughARename(): void
    {
        $copy = $this->add('4K');
        $numbered = $this->add('4K 2');
        $changed = $this->add('4K 3');
        $this->save($changed, '4K 3', 'sync');
        $renamed = $this->newerStarter(rename: 'Ultra HD');

        self::assertSame(2, $this->assertSucceeded($this->follow($renamed)->follow()));

        $followed = $this->assertSucceeded($this->rules->storedCopy($copy));
        self::assertSame('Ultra HD', $followed['name']);
        self::assertSame(self::NEWER_DESCRIPTION, $followed['config']['description'] ?? null);
        $record = TemplateRecord::fromJson($followed['template_json']);
        self::assertNotNull($record);
        self::assertSame('4k', $record->template, 'The record still names the starter by its ID.');
        self::assertSame('Ultra HD', $record->templateName);
        self::assertSame('Ultra HD', $this->assertSucceeded($this->starters($renamed)->find('4k'))['name'] ?? null);
        self::assertSame('4K 2', $this->assertSucceeded($this->rules->storedCopy($numbered))['name']);
        self::assertSame(self::NEWER_DESCRIPTION, $this->assertSucceeded($this->rules->storedCopy($numbered))['config']['description'] ?? null);
        self::assertNull(TemplateRecord::fromJson($this->assertSucceeded($this->rules->storedCopy($changed))['template_json']));
        self::assertSame(0, $this->assertSucceeded($this->follow($renamed)->follow()), 'A second start changes nothing.');
    }

    /** A rule whose starter this version no longer ships stays as it is. */
    public function testACopyOfAStarterNoLongerShippedStaysAsItIs(): void
    {
        $ruleId = $this->add('4K');
        $before = $this->assertSucceeded($this->rules->storedCopy($ruleId));

        self::assertSame(0, $this->assertSucceeded($this->follow($this->newerStarter(remove: true))->follow()));

        self::assertSame($before, $this->assertSucceeded($this->rules->storedCopy($ruleId)));
    }

    /** @return list<int> The rules queued to reconcile with every title. */
    private function queued(): array
    {
        $result = $this->db->query("SELECT definition_id FROM tag_definition_titles WHERE kind = 'queued' AND media_title_id IS NULL ORDER BY definition_id");
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = Cast::toInt($row['definition_id'] ?? null);
        }

        return $ids;
    }

    /** Saves 4K as the starter installer does and notes it, as Add and Start From do. */
    private function add(string $name): int
    {
        $ruleId = $this->saveFrom($name);
        self::assertTrue($this->assertSucceeded($this->follow(self::APP_DIR)->noteCopy('4k', $ruleId)));

        return $ruleId;
    }

    private function saveFrom(string $name, ?string $mode = null): int
    {
        $starter = $this->starter(self::APP_DIR);

        return $this->assertSucceeded($this->rules->saveRow(
            null,
            $name,
            TitleTagRuleService::normalizedName($name),
            false,
            $mode ?? $starter['assignment_mode'],
            $starter['file_match_mode'],
            TitleTagFileScope::normalize($starter['file_extensions']),
            TitleTagRuleService::normalizeConditions($starter['conditions']),
            $starter['description'],
        ));
    }

    /** Saves a rule as the rule dialog does, with the starter's settings or another mode. */
    private function save(int $ruleId, string $name, ?string $mode = null, bool $enabled = false): void
    {
        $starter = $this->starter(self::APP_DIR);
        $this->assertSucceeded($this->rules->saveRow(
            $ruleId,
            $name,
            TitleTagRuleService::normalizedName($name),
            $enabled,
            $mode ?? $starter['assignment_mode'],
            $starter['file_match_mode'],
            TitleTagFileScope::normalize($starter['file_extensions']),
            TitleTagRuleService::normalizeConditions($starter['conditions']),
            $starter['description'],
        ));
    }

    /** @return array{id: string, name: string, category: string, description: string, keywords: list<string>, tag: array{label: string, color: string, icon: string}, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} */
    private function starter(string $appDir): array
    {
        $found = $this->assertSucceeded($this->starters($appDir)->find('4k'));
        self::assertNotNull($found);

        return $found;
    }

    private function starters(string $appDir): StarterRuleRepository
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);

        return new StarterRuleRepository(new IncludedTagSets($config, self::createStub(LoggerInterface::class)));
    }

    private function follow(string $appDir): StarterRuleCopyFollow
    {
        $logger = self::createStub(LoggerInterface::class);

        return new StarterRuleCopyFollow($this->rules, $this->starters($appDir), new MediaWriteTransaction($this->main, $logger, new SqliteRunnerFactory()), new ResultHandler($logger), $logger);
    }

    /** An app folder whose 4K starter is a newer form, under another name when one is given, or that ships no 4K. */
    private function newerStarter(bool $remove = false, ?string $rename = null): string
    {
        $dir = $this->createTemporaryDirectory('newer-starters');
        mkdir($dir . '/web/assets/templates/tag_set', 0o777, true);
        foreach (glob(self::APP_DIR . '/web/assets/templates/tag_set/*.json') ?: [] as $file) {
            self::assertTrue(copy($file, $dir . '/web/assets/templates/tag_set/' . basename($file)));
        }
        $path = $dir . '/web/assets/templates/tag_set/starter-rules.json';
        $set = Cast::toStringKeyedArray(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
        $config = Cast::toStringKeyedArray($set['config']);
        $rules = [];
        foreach (Cast::toList($config['rules']) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            if ($rule['name'] === '4K') {
                if ($remove) {
                    continue;
                }
                $rule['name'] = $rename ?? $rule['name'];
                $rule['description'] = self::NEWER_DESCRIPTION;
                $rule['conditions'] = [['source' => 'video', 'field' => 'width', 'operator' => 'gte', 'values' => ['3800'], 'track' => 'same']];
            }
            $rules[] = $rule;
        }
        $config['rules'] = $rules;
        $set['config'] = $config;
        self::assertNotFalse(file_put_contents($path, json_encode($set, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)));

        return $dir;
    }
}
