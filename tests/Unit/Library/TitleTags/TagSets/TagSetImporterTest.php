<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\TagSets;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetExporter;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Library\TitleTags\TagSets\TagSetImporter;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryTitleTagPinStore;
use Tests\Support\RemoteTagPushFixture;

/**
 * Importing a tag set adds its groups, tags, and rules, every rule off, and sends nothing. A tag
 * whose name is taken here waits for Use Yours or Rename, and a refusal adds nothing at all. Export
 * writes what Import reads back.
 */
final class TagSetImporterTest extends TestCase
{
    private SqliteConnection $db;
    private TagSetImporter $importer;
    private TagSetExporter $exporter;
    private TitleTagService $tags;
    private TagGroupRepository $groups;
    private TitleTagRuleRepository $rules;

    protected function setUp(): void
    {
        [$this->db, $this->importer, $this->exporter, $this->tags, $this->groups, $this->rules] = self::library();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return array{0: SqliteConnection, 1: TagSetImporter, 2: TagSetExporter, 3: TitleTagService, 4: TagGroupRepository, 5: TitleTagRuleRepository} */
    private static function library(): array
    {
        $db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $tagRepository = new TitleTagRepository($main, $logger, $factory);
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $enqueuer = new TitleTagPushEnqueuer($main, $logger, $factory, new TitleTagOwedPushRepository($main, $logger, $factory));
        $tags = new TitleTagService(
            $tagRepository,
            new TitleTagAssignmentRepository($main, $logger, $factory),
            new UiPresetRepository($main, $logger, new ResultHandler($logger), $factory),
            new InMemoryTitleTagPinStore(),
            $transaction,
            $enqueuer,
            RemoteTagPushFixture::drainer($main, $logger, $factory, $transaction),
            new ResultHandler($logger),
        );
        $groups = new TagGroupRepository($main, $logger, $factory);
        $rules = new TitleTagRuleRepository($main, $logger, $factory, resultHandler: new ResultHandler($logger));

        return [$db, new TagSetImporter($tagRepository, $tags, $groups, $rules, $transaction), new TagSetExporter($tagRepository, $groups, $rules), $tags, $groups, $rules];
    }

    private static function set(): TagSet
    {
        $read = (new TagSetFileReader())->read((string) json_encode([
            'version' => 1, 'made_with' => '0.1.0', 'preset_type' => 'tag_set', 'name' => 'Video Quality',
            'config'  => [
                'groups' => [['key' => 'video', 'name' => 'Video', 'color' => 'style-blue', 'icon' => 'fa-film']],
                'tags'   => [
                    ['key' => 'dv', 'label' => 'Dolby Vision', 'description' => 'Dynamic HDR.', 'color' => 'style-violet', 'icon' => 'fa-sun', 'group' => 'video', 'media_panel' => true],
                    ['key' => 'remux', 'label' => 'Remux', 'color' => 'style-amber', 'icon' => 'fa-compact-disc', 'group' => 'video', 'media_panel' => false],
                ],
                'rules'  => [
                    ['name' => 'Dolby Vision', 'tags' => ['dv'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'video', 'field' => 'hdr_format', 'operator' => 'contains', 'values' => ['Dolby Vision']]]],
                    ['name' => 'Remux', 'tags' => ['remux'], 'assignment_mode' => 'add_only', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['Remux']]]],
                ],
            ],
        ]));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    private function number(string $sql): int
    {
        return (int) $this->db->querySingle($sql);
    }

    public function testAnImportAddsGroupsTagsAndRulesOffAndSendsNothing(): void
    {
        $plan = $this->importer->plan(self::set());
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(0, $plan->getValue()->takenCount());
        self::assertSame(['Dolby Vision', 'Remux'], array_column($plan->getValue()->toArray()['rules'], 'saved_as'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tags'), 'A plan writes nothing.');

        $imported = $this->importer->apply(self::set(), []);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame('Added 2 tags, 1 group, and 2 rules, each off. Preview in a rule’s menu shows the titles it would tag, and turning the rule on tags them.', $imported->getMessage());
        self::assertSame(
            [['Dolby Vision', 'Dynamic HDR.', 'style-violet', 'fa-sun', 'Video', 1], ['Remux', '', 'style-amber', 'fa-compact-disc', 'Video', 0]],
            $this->rows('SELECT t.label, t.description, t.color, t.icon, g.name, t.show_in_media_panel FROM tags t JOIN tag_groups g ON g.id = t.group_id ORDER BY t.label'),
        );
        self::assertSame([['Dolby Vision', 0, 'Dolby Vision'], ['Remux', 0, 'Remux']], $this->rows(
            "SELECT d.name, d.enabled, t.label FROM tag_definitions d JOIN tag_definition_tags dt ON dt.definition_id = d.id JOIN tags t ON t.id = dt.tag_id WHERE d.kind = 'rule' ORDER BY d.name",
        ));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'policy'"));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM media_title_tags'), 'Nothing is tagged.');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_owed_pushes'), 'Nothing is sent.');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_mappings'), 'Nothing is linked.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM tag_definition_titles WHERE kind = 'queued'"), 'No rule is queued to run.');
    }

    public function testATakenNameWaitsForAChoiceAndARefusalAddsNothing(): void
    {
        self::ok($this->tags->save(null, 'dolby vision', '', 'style-red', 'fa-star'));

        $plan = self::ok($this->importer->plan(self::set()))->toArray();
        $refused = $this->importer->apply(self::set(), []);

        self::assertSame(['label' => 'dolby vision', 'color' => 'style-red', 'icon' => 'fa-star', 'archived' => false], $plan['tags'][0]['taken']);
        self::assertSame('Dolby Vision 2', $plan['tags'][0]['rename']);
        self::assertNull($plan['tags'][1]['taken']);
        self::assertTrue($refused->isFailure());
        self::assertSame('“Dolby Vision” is a tag here. Choose Use Yours or Rename for it.', $refused->getMessage());
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_groups'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_definitions'));
    }

    public function testMergeGivesTheRuleTheTagHereAndKeepsItsLooks(): void
    {
        $here = self::ok($this->tags->save(null, 'Dolby Vision', '', 'style-red', 'fa-star'));

        $imported = $this->importer->apply(self::set(), ['dv' => ['choice' => 'yours']]);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertStringContainsString('and 1 tag joins the tag of the same name here', $imported->getMessage());
        self::assertSame([['Dolby Vision', 'style-red', 'fa-star', null], ['Remux', 'style-amber', 'fa-compact-disc', 'Video']], $this->rows(
            'SELECT t.label, t.color, t.icon, g.name FROM tags t LEFT JOIN tag_groups g ON g.id = t.group_id ORDER BY t.label',
        ));
        self::assertSame($here->id, $this->number("SELECT dt.tag_id FROM tag_definition_tags dt JOIN tag_definitions d ON d.id = dt.definition_id WHERE d.name = 'Dolby Vision'"));
    }

    public function testRenameAddsTheSetsTagUnderTheNewName(): void
    {
        self::ok($this->tags->save(null, 'Dolby Vision', '', 'style-red', 'fa-star'));

        $imported = $this->importer->apply(self::set(), ['dv' => ['choice' => 'rename', 'label' => 'DV Video']]);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame('DV Video', $this->db->querySingle("SELECT t.label FROM tag_definition_tags dt JOIN tag_definitions d ON d.id = dt.definition_id JOIN tags t ON t.id = dt.tag_id WHERE d.name = 'Dolby Vision'"));
        self::assertSame('style-violet', $this->db->querySingle("SELECT color FROM tags WHERE label = 'DV Video'"));
        self::assertSame(3, $this->number('SELECT COUNT(*) FROM tags'));
    }

    public function testRenameToANameTakenHereOrInTheSetIsRefused(): void
    {
        self::ok($this->tags->save(null, 'Dolby Vision', ''));
        self::ok($this->tags->save(null, 'HDR', ''));

        $here = $this->importer->apply(self::set(), ['dv' => ['choice' => 'rename', 'label' => 'hdr']]);
        $inSet = $this->importer->apply(self::set(), ['dv' => ['choice' => 'rename', 'label' => 'REMUX']]);
        $blank = $this->importer->apply(self::set(), ['dv' => ['choice' => 'rename', 'label' => ' ']]);

        self::assertTrue($here->isFailure());

        self::assertSame('“hdr” is a tag here too. Choose another name for “Dolby Vision”.', $here->getMessage());
        self::assertTrue($inSet->isFailure());
        self::assertSame('Two tags of the set would be named “Remux”. Choose another name for one.', $inSet->getMessage());
        self::assertTrue($blank->isFailure());
        self::assertSame('Give “Dolby Vision” a new name.', $blank->getMessage());
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM tags'));
    }

    public function testASaveThatFailsPartWayTakesBackWhatWasAdded(): void
    {
        self::ok($this->tags->save(null, 'Dolby Vision', ''));

        $refused = $this->importer->apply(self::set(), ['dv' => ['choice' => 'rename', 'label' => str_repeat('V', 81)]]);

        self::assertTrue($refused->isFailure());
        self::assertSame('Title tag labels must be 80 characters or fewer.', $refused->getMessage());
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM tag_groups'), 'The group added before the refusal is gone.');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM tags'));
    }

    public function testAGroupOfTheSameNameIsTheOneHereAndATakenRuleNameGetsANumber(): void
    {
        $group = self::ok($this->groups->create('video', 'video', 'style-green', '{}', null));
        self::ok($this->rules->saveRow(null, 'Remux', 'remux', true, 'add_only', 'any_file', '', [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['x'], 'connector' => 'and', 'enabled' => true]]));

        $plan = self::ok($this->importer->plan(self::set()))->toArray();
        $imported = $this->importer->apply(self::set(), []);

        self::assertTrue($plan['groups'][0]['here']);
        self::assertSame(['Dolby Vision', 'Remux 2'], array_column($plan['rules'], 'saved_as'));
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM tag_groups'));
        self::assertSame($group, $this->number("SELECT group_id FROM tags WHERE label = 'Remux'"));
        self::assertSame([['Dolby Vision', 0], ['Remux', 1], ['Remux 2', 0]], $this->rows("SELECT name, enabled FROM tag_definitions WHERE kind = 'rule' ORDER BY name"));
    }

    public function testExportWritesASetImportReadsBackElsewhere(): void
    {
        self::ok($this->importer->apply(self::set(), []));
        $ruleIds = array_map(static fn(TitleTagRule $rule): int => $rule->id, self::ok($this->rules->listRules()));

        $exported = $this->exporter->export('My Video Tags', [], $ruleIds);

        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame([], $exported->getValue()['notes']);
        $json = (string) json_encode($exported->getValue()['file']);
        self::assertStringNotContainsString('"id"', $json, 'No row id of this library leaves it.');
        [$db, $importer] = self::library();
        $read = (new TagSetFileReader())->read($json);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::ok($importer->apply($read->getValue(), []));
        self::assertSame(
            [['Dolby Vision', 'style-violet', 'Video', 'Dolby Vision', 0], ['Remux', 'style-amber', 'Video', 'Remux', 0]],
            self::rowsOf($db, "SELECT t.label, t.color, g.name, d.name, d.enabled FROM tags t JOIN tag_groups g ON g.id = t.group_id JOIN tag_definition_tags dt ON dt.tag_id = t.id JOIN tag_definitions d ON d.id = dt.definition_id ORDER BY t.label"),
        );
        $db->close();
    }

    /**
     * A set imported into an empty library and exported again holds what came in: every group,
     * tag, and rule with each of its parts, the set's keys aside. A rule's description is not
     * kept, because a rule here has none, and a condition gains its stored defaults.
     */
    public function testAnImportedSetExportsAsItCameIn(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 5) . '/web/assets/templates/tag_set/starter-rules.json');
        $template = (array) json_decode($file, true);
        $read = (new TagSetFileReader())->read((string) json_encode(array_diff_key($template, ['category' => 1, 'description' => 1, 'keywords' => 1])));
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $in = $read->getValue();
        self::ok($this->importer->apply($in, []));
        $tagIds = array_map(static fn(array $row): int => RowCast::int($row[0] ?? null), $this->rows('SELECT id FROM tags'));
        $ruleIds = array_map(static fn(TitleTagRule $rule): int => $rule->id, self::ok($this->rules->listRules()));

        $exported = self::ok($this->exporter->export($in->name, $tagIds, $ruleIds));
        $out = (new TagSetFileReader())->read((string) json_encode($exported['file']));

        self::assertTrue($out->isSuccess(), $out->getMessage());
        self::assertSame([], $exported['notes']);
        self::assertSame(self::shape($in), self::shape($out->getValue()));
    }

    /**
     * A set without its keys: groups and tags by name, rules naming their tags by label.
     *
     * @return array<string, mixed>
     */
    private static function shape(TagSet $set): array
    {
        $groups = [];
        foreach ($set->groups as $group) {
            $groups[$group->name] = [$group->color, $group->icon];
        }
        $tags = [];
        foreach ($set->tags as $tag) {
            $tags[$tag->label] = [$tag->description, $tag->color, $tag->icon, $tag->group === null ? null : $set->group($tag->group)?->name,
                $tag->followGroupColor, $tag->followGroupIcon, $tag->showInMediaPanel];
        }
        $rules = [];
        foreach ($set->rules as $rule) {
            $rules[$rule->name] = [$rule->description, array_map(static fn(string $key): ?string => $set->tag($key)?->label, $rule->tags), $rule->assignmentMode, $rule->fileMatchMode,
                array_map(static function (array $condition): array {
                    $condition = array_diff_key($condition, ['id' => 1]) + ['connector' => 'and', 'enabled' => true];
                    ksort($condition);

                    return $condition;
                }, $rule->conditions)];
        }
        ksort($groups);
        ksort($tags);
        ksort($rules);

        return ['groups' => $groups, 'tags' => $tags, 'rules' => $rules];
    }

    public function testExportLeavesOutARuleThatReadsWhatOnlyThisLibraryHasAndNamesIt(): void
    {
        $tag = self::ok($this->tags->save(null, 'Kids', '', 'style-green'));
        $keep = self::ok($this->tags->save(null, 'Keep', ''));
        $library = self::ok($this->rules->saveRow(null, 'Kids Library', 'kids library', false, 'maintain', 'any_file', '', [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['3'], 'connector' => 'and', 'enabled' => true]]));
        self::ok($this->rules->replaceOutputTags($library, [$tag->id]));
        $chained = self::ok($this->rules->saveRow(null, 'Not Kept', 'not kept', false, 'maintain', 'any_file', '', [['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_none', 'values' => [$keep->tagKey], 'connector' => 'and', 'enabled' => true]]));
        self::ok($this->rules->replaceOutputTags($chained, [$tag->id]));

        $exported = $this->exporter->export('Kids', [$tag->id], [$library, $chained]);

        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame([
            'The rule “Kids Library” was left out. Its condition 1 reads Library. A tag set never names a library.',
            'The rule “Not Kept” was left out. Its condition 1 reads the title tags. A rule of a tag set reads what a title and its files are, never the tags of the library it came from.',
        ], $exported->getValue()['notes']);
        self::assertSame([], $exported->getValue()['file']['config']['rules']);
        self::assertSame(['Kids'], array_column($exported->getValue()['file']['config']['tags'], 'label'));
        self::assertSame(TagSetFile::KIND, $exported->getValue()['file']['preset_type']);
    }

    /** A tag with the longest description the app takes exports, and reads back with it. */
    public function testATagWithTheLongestDescriptionExports(): void
    {
        $description = str_repeat('Long words. ', 40) . str_repeat('x', 20);
        self::assertSame(500, mb_strlen($description));
        $tag = self::ok($this->tags->save(null, 'Described', $description));

        $exported = $this->exporter->export('Described', [$tag->id], []);

        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        self::assertSame($description, $exported->getValue()['file']['config']['tags'][0]['description']);
    }

    public function testExportOfNothingIsRefused(): void
    {
        self::assertSame('Pick at least one tag or rule.', $this->exporter->export('Empty', [], [])->getMessage());
        self::assertSame('Give the tag set a name.', $this->exporter->export(' ', [1], [])->getMessage());
    }

    /**
     * The value of a Result that has to succeed.
     *
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function ok(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        return self::rowsOf($this->db, $sql);
    }

    /** @return list<list<mixed>> */
    private static function rowsOf(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_NUM);
        self::assertIsArray($rows);

        return array_values(array_map(array_values(...), $rows));
    }
}
