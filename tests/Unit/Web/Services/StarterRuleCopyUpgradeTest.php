<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\RetiredStarterRuleForms;
use App\Web\Services\StarterRuleCopyUpgrade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A copy of a starter Auto Tagging rule that nobody changed takes the starter's present form
 * once, and a rule a person changed or made stays as they made it.
 */
final class StarterRuleCopyUpgradeTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TitleTagRuleRepository $rules;
    private AppSettingsRepository $settings;
    private StarterRuleCopyUpgrade $upgrade;
    private StarterRuleRepository $starters;
    /** @var array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} */
    private array $starter;
    /** @var array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} */
    private array $fourK;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new SqliteConnectionFactory())->configure($this->db, $logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $handler = new ResultHandler($logger);
        $factory = new SqliteRunnerFactory();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $starters = new StarterRuleRepository(new IncludedTagSets($config, $logger));
        $this->starters = $starters;
        $found = $this->assertSucceeded($starters->find('no-english-subtitles'));
        self::assertNotNull($found);
        $this->starter = $found;
        $fourK = $this->assertSucceeded($starters->find('4k'));
        self::assertNotNull($fourK);
        $this->fourK = $fourK;

        $this->rules = new TitleTagRuleRepository($main, $logger, $factory, $handler);
        $this->settings = new AppSettingsRepository($main, $logger, $factory, $cache, $handler);
        $this->upgrade = new StarterRuleCopyUpgrade($this->settings, $this->rules, $starters, new MediaWriteTransaction($main, $logger, $factory), $handler, $logger);
        self::assertTrue($this->db->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (7, 'needs-subs', 'Needs Subs', 'needs subs', '2026-11-29', '2026-11-29')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A copy of each earlier form, renamed or on, takes the present form with the video files and
     * disc images the starter looks at, and keeps its name, switch, and tag. The forms before
     * version 2 looked at every file, and the form of version 2 at the video files alone.
     */
    public function testAnUnchangedCopyOfEachEarlierFormTakesThePresentForm(): void
    {
        [$first, $second, $third, $fourth] = RetiredStarterRuleForms::forms()['no-english-subtitles'];
        self::assertSame('@video', $fourth['file_extensions'] ?? null);
        // A copy saved before Tabularr kept a rule's description holds none.
        $old = $this->save('No English Subtitles', $first, false, '');
        $renamed = $this->save('Subs Needed', $second, true, $second['description']);
        $anyFile = $this->save('No English Subtitles 2', $third, false, $third['description']);
        $videoOnly = $this->save('No English Subtitles 3', $fourth, false, $fourth['description']);

        self::assertSame(4, $this->assertSucceeded($this->upgrade->upgradeIfPending()));

        foreach ([[$old, 'No English Subtitles', false], [$renamed, 'Subs Needed', true], [$anyFile, 'No English Subtitles 2', false], [$videoOnly, 'No English Subtitles 3', false]] as [$id, $name, $enabled]) {
            $rule = $this->rule($id);
            self::assertSame([$name, $enabled, [7]], [$rule->name, $rule->enabled, $rule->tagIds]);
            self::assertSame([$this->starter['description'], 'any_file', 'maintain', '@video, @disc'], [$rule->description, $rule->fileMatchMode, $rule->assignmentMode, $rule->fileExtensions]);
            self::assertSame(TitleTagRuleService::normalizeConditions($this->starter['conditions']), $rule->conditions);
        }
        // Only the rule that is on reconciles again.
        self::assertSame([$renamed], array_map(Cast::toInt(...), $this->column("SELECT definition_id FROM tag_definition_titles WHERE kind = 'queued'")));
    }

    /**
     * Every video starter upgrades its copies to the video files and disc images, as 4K does from
     * every file and from the video files alone, and Atmos keeps the music files as well.
     */
    public function testACopyOfAnotherStarterTakesItsFileExtensions(): void
    {
        [$everyFile, $videoOnly] = RetiredStarterRuleForms::forms()['4k'];
        $ids = [
            $this->save('4K', $everyFile, false, $everyFile['description']),
            $this->save('4K 2', $videoOnly, false, $videoOnly['description']),
        ];
        $atmos = RetiredStarterRuleForms::forms()['atmos'][1];
        $atmosId = $this->save('Atmos', $atmos, false, $atmos['description']);

        self::assertSame(3, $this->assertSucceeded($this->upgrade->upgradeIfPending()));

        foreach ($ids as $id) {
            $rule = $this->rule($id);
            self::assertSame(['@video, @disc', $this->fourK['description']], [$rule->fileExtensions, $rule->description]);
            self::assertSame(TitleTagRuleService::normalizeConditions($this->fourK['conditions']), $rule->conditions);
        }
        self::assertSame('@video, @audio, @disc', $this->rule($atmosId)->fileExtensions);
    }

    /**
     * A starter on file names or a server's match keeps looking at the video files alone, so it has
     * no form of version 2. Wrong Media Server Match took the place of Wrong Plex Match at version 4,
     * so both forms of Wrong Plex Match are its earlier forms.
     */
    public function testTheStartersThatKeepTheVideoFilesHaveNoSecondForm(): void
    {
        self::assertCount(1, RetiredStarterRuleForms::forms()['remux-by-file-name']);
        self::assertSame([2, 4], array_column(RetiredStarterRuleForms::forms()['wrong-media-server-match'], 'retired_in'));
        self::assertSame(['Wrong Plex Match', 'Wrong Plex Match'], array_column(RetiredStarterRuleForms::forms()['wrong-media-server-match'], 'name'));
    }

    /**
     * An unchanged copy of Wrong Plex Match, which looked only at Plex, looks at every media server
     * after the update, and keeps its name, its switch, and its tag. A copy a person changed stays.
     */
    public function testAnUnchangedWrongPlexMatchLooksAtEveryMediaServer(): void
    {
        $this->assertSucceeded($this->settings->compareAndSetString(StarterRuleCopyUpgrade::SETTING_KEY, '', '3'));
        $plexOnly = RetiredStarterRuleForms::forms()['wrong-media-server-match'][1];
        $copy = $this->save('Wrong Plex Match', $plexOnly, true, $plexOnly['description']);
        $changed = $plexOnly;
        $changed['conditions'][0]['values'] = ['another', 'unmatched'];
        $edited = $this->save('Wrong Plex Match 2', $changed, false, $plexOnly['description']);
        $before = $this->rule($edited);

        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));

        $rule = $this->rule($copy);
        $present = $this->present('Wrong Media Server Match');
        self::assertSame(['Wrong Plex Match', true, [7]], [$rule->name, $rule->enabled, $rule->tagIds]);
        self::assertSame(['plex_entry', 'jellyfin_entry', 'emby_entry'], array_column($rule->conditions, 'source'));
        self::assertSame(TitleTagRuleService::normalizeConditions($present['conditions']), $rule->conditions);
        self::assertSame($present['description'], $rule->description);
        self::assertEquals($before, $this->rule($edited));
    }

    /** An install that took an earlier version upgrades the copies of the next ones once more. */
    public function testAnInstallOnAnEarlierVersionUpgradesAgain(): void
    {
        $this->assertSucceeded($this->settings->compareAndSetString(StarterRuleCopyUpgrade::SETTING_KEY, '', '2'));
        $fourth = RetiredStarterRuleForms::forms()['no-english-subtitles'][3];
        $id = $this->save('No English Subtitles', $fourth, false, $fourth['description']);

        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame('@video, @disc', $this->rule($id)->fileExtensions);
        self::assertSame(StarterRuleCopyUpgrade::VERSION, Cast::toInt($this->assertSucceeded($this->settings->getByKey(StarterRuleCopyUpgrade::SETTING_KEY))['value'] ?? null));
    }

    /** The ids the rule dialog gives each condition do not make a copy a changed one. */
    public function testACopySavedFromTheRuleDialogIsUnchanged(): void
    {
        $form = RetiredStarterRuleForms::forms()['no-english-subtitles'][1];
        $form['conditions'] = array_map(static fn(array $condition): array => ['id' => bin2hex(random_bytes(4))] + $condition, $form['conditions']);
        $id = $this->save('No English Subtitles', $form, false, $form['description']);

        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame('any_file', $this->rule($id)->fileMatchMode);
    }

    /** A changed condition, a changed mode, or a rule of a person's own that reads the same stays as it is. */
    public function testARuleAPersonChangedOrMadeStaysAsItIs(): void
    {
        [$first, $second] = RetiredStarterRuleForms::forms()['no-english-subtitles'];
        $widened = $second;
        $widened['conditions'][0]['values'] = ['EN', 'FR'];
        $addOnly = $second;
        $addOnly['assignment_mode'] = 'add_only';
        // Copies whose files a person named: the disc images beside every file, and one kind of disc image.
        $withDiscs = RetiredStarterRuleForms::forms()['no-english-subtitles'][2];
        $withDiscs['file_extensions'] = '@video, @disc';
        $withIso = RetiredStarterRuleForms::forms()['no-english-subtitles'][3];
        $withIso['file_extensions'] = '@video, iso';
        $kept = [
            $this->save('No English Subtitles', $widened, false, $second['description']),
            $this->save('No English Subtitles 2', $addOnly, false, $second['description']),
            $this->save('No English Subtitles 3', $withDiscs, false, $withDiscs['description']),
            $this->save('No English Subtitles 4', $withIso, false, $withIso['description']),
            // A person's own rule has no description, and its name is not the starter's.
            $this->save('My English Check', $first, false, ''),
        ];
        $before = array_map(fn(int $id): TitleTagRule => $this->rule($id), $kept);

        self::assertSame(0, $this->assertSucceeded($this->upgrade->upgradeIfPending()));

        self::assertEquals($before, array_map(fn(int $id): TitleTagRule => $this->rule($id), $kept));
    }

    /** The upgrade runs once per version, so a copy set back to an earlier form by hand stays. */
    public function testTheUpgradeRunsOncePerVersion(): void
    {
        $this->assertSucceeded($this->upgrade->upgradeIfPending());
        self::assertSame(StarterRuleCopyUpgrade::VERSION, Cast::toInt($this->assertSucceeded($this->settings->getByKey(StarterRuleCopyUpgrade::SETTING_KEY))['value'] ?? null));
        $form = RetiredStarterRuleForms::forms()['no-english-subtitles'][1];
        $id = $this->save('No English Subtitles', $form, false, $form['description']);

        self::assertSame(0, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame('no_file', $this->rule($id)->fileMatchMode);
    }

    /**
     * A write that fails leaves the version where it was, so the next boot upgrades the copy, and
     * an install that had no version yet is left with none in effect.
     */
    #[DataProvider('versionsBeforeAFailure')]
    public function testAnUpgradeWhoseWriteFailsIsTriedAgainAtTheNextBoot(?int $installed): void
    {
        if ($installed !== null) {
            $this->assertSucceeded($this->settings->upsertRaw(StarterRuleCopyUpgrade::SETTING_KEY, (string) $installed));
        }
        $form = RetiredStarterRuleForms::forms()['4k'][1];
        $id = $this->save('4K', $form, false, $form['description']);
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_rule_write BEFORE UPDATE ON tag_definitions BEGIN SELECT RAISE(ABORT, 'write refused'); END"));

        $failed = $this->upgrade->upgradeIfPending();

        self::assertTrue($failed->isFailure(), 'An upgrade whose write failed answered success.');
        self::assertSame($installed ?? 0, Cast::toInt($this->assertSucceeded($this->settings->getByKey(StarterRuleCopyUpgrade::SETTING_KEY))['value'] ?? 0));
        self::assertTrue($this->db->exec('DROP TRIGGER refuse_rule_write'));
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame('@video, @disc', $this->rule($id)->fileExtensions);
    }

    /** @return iterable<string, array{?int}> */
    public static function versionsBeforeAFailure(): iterable
    {
        yield 'an install that never upgraded' => [null];
        yield 'an install at version 2' => [2];
    }

    /** A list of the rules that the database does not answer leaves the version where it was. */
    public function testAnUpgradeWhoseListFailsIsTriedAgainAtTheNextBoot(): void
    {
        $form = RetiredStarterRuleForms::forms()['4k'][1];
        $id = $this->save('4K', $form, false, $form['description']);
        self::assertTrue($this->db->exec('ALTER TABLE tag_definitions RENAME TO unreadable_tag_definitions'));

        self::assertTrue($this->upgrade->upgradeIfPending()->isFailure());
        self::assertSame(0, Cast::toInt($this->assertSucceeded($this->settings->getByKey(StarterRuleCopyUpgrade::SETTING_KEY))['value'] ?? 0));
        self::assertTrue($this->db->exec('ALTER TABLE unreadable_tag_definitions RENAME TO tag_definitions'));
        self::assertSame(1, $this->assertSucceeded($this->upgrade->upgradeIfPending()));
        self::assertSame('@video, @disc', $this->rule($id)->fileExtensions);
    }

    /** @return iterable<string, array{int}> */
    public static function installVersions(): iterable
    {
        foreach (range(0, StarterRuleCopyUpgrade::VERSION) as $version) {
            yield 'an install at version ' . $version => [$version];
        }
    }

    /**
     * Each of the twelve starters on an install that has reached a version and holds the form that
     * version shipped, which `shipped-forms.json` keeps as the Starter Rules set held it then. A copy
     * nobody changed takes the present form, with the description it was added with and with none,
     * because a copy saved before Tabularr kept a rule's description has none. A copy a person changed
     * at that version stays exactly as they left it: one with another Assignment Mode at every version,
     * and from version 2, when a rule first named its files, one with its File Extensions emptied so it
     * looks at every file, which is the form such a starter had before version 2.
     */
    #[DataProvider('installVersions')]
    public function testEachStarterAtEachVersionAnInstallCanHold(int $installed): void
    {
        if ($installed > 0) {
            $this->assertSucceeded($this->settings->compareAndSetString(StarterRuleCopyUpgrade::SETTING_KEY, '', (string) $installed));
        }
        $shipped = self::shippedForms()[$installed];
        self::assertCount(12, $shipped);
        $unchanged = [];
        $changed = [];
        $same = [];
        foreach ($shipped as $form) {
            $present = $this->present($form['name']);
            if (self::shape($form) === self::shape($present)) {
                // A starter this version shipped as it is now has nothing to take, so its copies stay too.
                $changed[] = $this->save($form['name'], $form, false, $form['description']);
                $changed[] = $this->save($form['name'] . ' 2', $form, false, '');
                $same[] = $form['name'];
            } else {
                $unchanged[] = [$this->save($form['name'], $form, false, $form['description']), $present];
                $unchanged[] = [$this->save($form['name'] . ' 2', $form, false, ''), $present];
            }
            $otherMode = $form;
            $otherMode['assignment_mode'] = 'add_only';
            $changed[] = $this->save($form['name'] . ' 3', $otherMode, false, $form['description']);
            if ($installed >= 2 && $form['file_extensions'] !== '') {
                $everyFile = $form;
                $everyFile['file_extensions'] = '';
                $changed[] = $this->save($form['name'] . ' 4', $everyFile, false, $form['description']);
            }
        }
        $before = array_map(fn(int $id): TitleTagRule => $this->rule($id), $changed);
        // Anime by Folder and Missing Episodes never changed, Remux by File Name has looked at the video
        // files alone since version 2, version 3 shipped every starter as it is now but Wrong Plex
        // Match, and the newest version shipped every starter as it is now.
        self::assertSame(match ($installed) {
            StarterRuleCopyUpgrade::VERSION => 12,
            3 => 11,
            2 => 3,
            default => 2,
        }, count($same));

        self::assertSame(count($unchanged), $this->assertSucceeded($this->upgrade->upgradeIfPending()));

        foreach ($unchanged as [$id, $present]) {
            $rule = $this->rule($id);
            self::assertSame(self::shape($present), self::shape($rule), $rule->name . ' at version ' . $installed . ' takes the present form');
        }
        foreach ($before as $rule) {
            self::assertEquals($rule, $this->rule($rule->id), $rule->name . ' at version ' . $installed . ' stays as the person left it');
        }
        self::assertSame(StarterRuleCopyUpgrade::VERSION, Cast::toInt($this->assertSucceeded($this->settings->getByKey(StarterRuleCopyUpgrade::SETTING_KEY))['value'] ?? null));
    }

    /**
     * Each form a version stopped shipping is listed as retired at the next version, so the upgrade
     * reaches every install that could hold it, and the newest shipped forms are the present starters.
     */
    public function testEachFormAVersionStoppedShippingIsRetiredAtTheNext(): void
    {
        $shipped = self::shippedForms();
        self::assertSame(range(0, StarterRuleCopyUpgrade::VERSION), array_keys($shipped));
        foreach ($shipped[StarterRuleCopyUpgrade::VERSION] as $form) {
            self::assertSame(self::shape($this->present($form['name'])), self::shape($form), $form['name'] . ' as the newest version shipped it');
        }
        $retired = RetiredStarterRuleForms::forms();
        foreach (range(0, StarterRuleCopyUpgrade::VERSION - 1) as $version) {
            foreach ($shipped[$version] as $index => $form) {
                $next = $shipped[$version + 1][$index];
                self::assertSame(self::starterIdOf($form['name']), self::starterIdOf($next['name']));
                if (self::shape($form) === self::shape($next)) {
                    continue;
                }
                $listed = array_values(array_filter(
                    $retired[self::starterIdOf($form['name'])] ?? [],
                    static fn(array $old): bool => self::shape($old) === self::shape($form),
                ));
                self::assertCount(1, $listed, $form['name'] . ' as version ' . $version . ' shipped it is a retired form');
                self::assertSame($version + 1, $listed[0]['retired_in'], $form['name'] . ' as version ' . $version . ' shipped it was retired at ' . ($version + 1));
            }
        }
        foreach ($retired as $id => $forms) {
            $versions = array_column($forms, 'retired_in');
            self::assertSame($versions, array_values(array_filter($versions, static fn(int $v): bool => $v >= 1 && $v <= StarterRuleCopyUpgrade::VERSION)), $id . ' names versions that exist');
            $sorted = $versions;
            sort($sorted);
            self::assertSame($sorted, $versions, $id . ' lists its forms oldest first');
        }
    }

    /**
     * The id of the starter a rule of that name is a copy of now: the starter whose earlier forms
     * carry the name, as Wrong Plex Match's are Wrong Media Server Match's, or else the starter of
     * that name.
     */
    private static function starterIdOf(string $name): string
    {
        foreach (RetiredStarterRuleForms::forms() as $id => $forms) {
            if ($id !== StarterRuleRepository::id($name) && in_array($name, array_column($forms, 'name'), true)) {
                return $id;
            }
        }

        return StarterRuleRepository::id($name);
    }

    /**
     * The forms of the Starter Rules set as each version shipped them, by version.
     *
     * @return array<int, list<array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}>>
     */
    private static function shippedForms(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/StarterRules/shipped-forms.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $forms = [];
        foreach ($decoded as $version => $rules) {
            self::assertIsArray($rules);
            $forms[Cast::toInt($version)] = array_values($rules);
        }

        /** @var array<int, list<array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}>> $forms */
        return $forms;
    }

    /**
     * The starter's present form, by its rule's name.
     *
     * @return array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>}
     */
    private function present(string $name): array
    {
        $starter = $this->assertSucceeded($this->starters->find(self::starterIdOf($name)));
        self::assertNotNull($starter, $name . ' is a starter');

        return $starter;
    }

    /**
     * What the upgrade compares and writes of a rule or a form: its description, modes, file
     * extensions, and conditions as they are stored.
     *
     * @param TitleTagRule|array{description: string, assignment_mode: string, file_match_mode: string, file_extensions?: string, conditions: list<array<string, mixed>>} $rule
     * @return array{string, string, string, string, list<array<string, mixed>>}
     */
    private static function shape(TitleTagRule|array $rule): array
    {
        return $rule instanceof TitleTagRule
            ? [$rule->description, $rule->assignmentMode, $rule->fileMatchMode, $rule->fileExtensions, $rule->conditions]
            : [$rule['description'], $rule['assignment_mode'], $rule['file_match_mode'], TitleTagFileScope::normalize($rule['file_extensions'] ?? ''), TitleTagRuleService::normalizeConditions($rule['conditions'])];
    }

    /**
     * @param array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions?: string, conditions: list<array<string, mixed>>} $form
     */
    private function save(string $name, array $form, bool $enabled, string $description): int
    {
        $id = $this->assertSucceeded($this->rules->saveRow(
            null,
            $name,
            TitleTagRuleService::normalizedName($name),
            $enabled,
            $form['assignment_mode'],
            $form['file_match_mode'],
            $form['file_extensions'] ?? '',
            TitleTagRuleService::normalizeConditions($form['conditions']),
            $description,
        ));
        $this->assertSucceeded($this->rules->replaceOutputTags($id, [7]));

        return $id;
    }

    private function rule(int $id): TitleTagRule
    {
        $rule = $this->assertSucceeded($this->rules->findById($id));
        self::assertInstanceOf(TitleTagRule::class, $rule);

        return $rule;
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = $row[0];
        }

        return $values;
    }
}
