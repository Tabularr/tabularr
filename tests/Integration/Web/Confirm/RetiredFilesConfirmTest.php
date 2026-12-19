<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ExcludedFileCountRepository;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RetiredFiles;
use App\Web\Controllers\ExclusionPreviewController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;
use Tests\Support\Web\ControllerDatabaseTest;

/** The Scanning page says how many files a new exclusion retires, and what the scan takes with them. */
final class RetiredFilesConfirmTest extends ControllerDatabaseTest
{
    use AssertsConsequences;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFile(10, 1, $this->libraryPath . '/Example/Sample/clip.MKV');
        $this->seedFile(11, 1, $this->libraryPath . '/Example/notes.nfo');
        $this->seedFile(12, 1, $this->libraryPath . '/Example/noextension');
        $this->db->exec("UPDATE media_files SET library_id = 1, file_extension = CASE id WHEN 11 THEN 'nfo' WHEN 12 THEN '' ELSE 'mkv' END");
    }

    /** @return iterable<string, array{array<string, string>, int}> the posted fields, and the files they retire of five live ones */
    public static function rules(): iterable
    {
        yield 'nothing' => [[], 0];
        yield 'an extension' => [['library.exclude.ignore_extensions' => '.NFO'], 1];
        yield 'a group' => [['library.exclude.ignore_extensions' => '@video'], 3];
        yield 'an only-list' => [['library.index.only_extensions' => 'nfo'], 4];
        yield 'a pattern' => [['library.exclude.ignore_patterns' => "*/Sample/*\n*[broken"], 1];
        yield 'all three' => [['library.index.only_extensions' => 'mkv', 'library.exclude.ignore_extensions' => 'nfo', 'library.exclude.ignore_patterns' => '*/sample/*'], 3];
    }

    /** @param array<string, string> $posted */
    #[DataProvider('rules')]
    public function testThePreviewCountsWhatTheRulesRetire(array $posted, int $retired): void
    {
        $data = $this->preview($posted);

        self::assertSame(['excluded' => $retired, 'total' => 5], ['excluded' => $data['excluded'], 'total' => $data['total']]);
        $policy = $this->service(ScanExclusionPolicyFactory::class)->withIndexRules($posted);
        self::assertSame($retired, count(array_filter($this->livePaths(), $policy->isIgnored(...))), 'The scan retires what the count says.');
        self::assertSame($retired === 0, $data['confirm'] === null);
        if ($retired === 0) {
            return;
        }
        self::assertIsArray($data['confirm']);
        self::assertStringContainsString($retired . ' of 5 indexed files', (string) json_encode($data['confirm']['message']));
    }

    /** A group the rules name is counted as it would be saved, before it is. */
    public function testTheGroupPreviewCountsWhatItsNewListRetires(): void
    {
        $this->config->setDatabaseSettings(['library.exclude.ignore_extensions' => '@subtitle']);

        $grown = $this->preview(['name' => 'subtitle', 'extensions' => 'srt, .NFO'], 'previewGroup');
        self::assertSame([1, 1, 5], [$grown['excluded'], $grown['added'], $grown['total']]);
        self::assertIsArray($grown['confirm']);
        self::assertSame('Save Extension Group', $grown['confirm']['title']);
        self::assertSame(NameMark::fromStars('With this list, the rules under *Indexing Scope* take 1 of 5 indexed files out of the library at the next scan. The files on disk stay.'), $grown['confirm']['message']);

        self::assertNull($this->preview(['name' => 'subtitle', 'extensions' => 'srt, ass'], 'previewGroup')['confirm']);
        self::assertNull($this->preview(['name' => 'audio', 'extensions' => 'nfo'], 'previewGroup')['confirm'], 'No rule names this group.');
        self::assertNull($this->preview(['name' => 'subtitle', 'extensions' => ' , '], 'previewGroup')['confirm'], 'The save refuses an empty list.');
        self::assertNull($this->preview(['name' => 'nowhere', 'extensions' => 'nfo'], 'previewGroup')['confirm'], 'The save refuses a group that is not there.');
    }

    /** Delete and Reset change the same rules, so they count the same files in the same words. */
    public function testTheRemovalPreviewCountsWhatDeleteAndResetRetire(): void
    {
        $groups = $this->service(ExtensionGroupService::class);
        self::assertTrue($groups->createGroup('mine', 'nfo, txt')->isSuccess());
        self::assertTrue($groups->updateGroup('video', 'mp4')->isSuccess());
        self::assertTrue($groups->updateGroup('subtitle', 'srt, nfo')->isSuccess());
        $message = fn(string $name): mixed => Cast::toStringKeyedArray($this->preview(['name' => $name], 'previewGroupRemoval')['confirm'])['message'] ?? null;

        // A custom group an only-list names: without it, the notes leave.
        $this->config->setDatabaseSettings(['library.index.only_extensions' => 'mkv, @mine']);
        self::assertSame(2, $this->preview(['name' => 'mine'], 'previewGroupRemoval')['excluded']);
        self::assertSame(NameMark::fromStars('Without the group, the rules under *Indexing Scope* take 2 of 5 indexed files out of the library at the next scan. The files on disk stay.'), $message('mine'));
        $proposed = $this->service(ScanExclusionPolicyFactory::class)->withoutExtensionGroup('mine');
        self::assertTrue($groups->deleteGroup('mine')->isSuccess());
        self::assertSame(2, count(array_filter($this->livePaths(), $proposed->isIgnored(...))), 'The scan retires what the count says.');
        self::assertSame($proposed->indexOnlyExtensions(), $this->service(ScanExclusionPolicyFactory::class)->withIndexRules([])->indexOnlyExtensions());

        // A built-in group an exclusion names: its own list holds the videos again.
        $this->config->setDatabaseSettings(['library.index.only_extensions' => '', 'library.exclude.ignore_extensions' => '@video']);
        self::assertSame(NameMark::fromStars('With the built-in list, the rules under *Indexing Scope* take 3 of 5 indexed files out of the library at the next scan. The files on disk stay.'), $message('video'));

        // Nothing leaves, so nothing is added to the question.
        self::assertNull($this->preview(['name' => 'subtitle'], 'previewGroupRemoval')['confirm'], 'No rule names this group.');
        self::assertNull($this->preview(['name' => 'audio'], 'previewGroupRemoval')['confirm'], 'The group is at its built-in list.');
        self::assertNull($this->preview(['name' => 'nowhere'], 'previewGroupRemoval')['confirm'], 'There is no such group.');
        $this->config->setDatabaseSettings(['library.exclude.ignore_extensions' => '@subtitle']);
        self::assertNull($this->preview(['name' => 'subtitle'], 'previewGroupRemoval')['confirm'], 'A Reset that brings files back.');
    }

    /**
     * A group an Auto Tagging rule names changes the files the rule looks at, so a list that drops
     * an extension names the rules, though no indexed file leaves the library, and a list that
     * only grows asks nothing.
     */
    public function testTheGroupPreviewNamesTheAutoTaggingRulesThatLoseFiles(): void
    {
        $this->saveRule('4K', '@video, @disc');
        $this->saveRule('Covers', '@image');
        $this->saveRule('Every File', '');

        $narrowed = $this->preview(['name' => 'disc', 'extensions' => 'iso'], 'previewGroup');
        self::assertSame(0, $narrowed['added']);
        self::assertIsArray($narrowed['confirm']);
        self::assertSame('Save Extension Group', $narrowed['confirm']['title']);
        self::assertSame(NameMark::fromStars('With this list, the *Auto Tagging* rule “4K”, which names @disc, no longer looks at files with the extension img.'), $narrowed['confirm']['message']);
        self::assertSame(['4K'], $narrowed['confirm']['list']);
        self::assertSame(NameMark::fromStars('The *Auto Tagging* rule that names @disc:'), $narrowed['confirm']['listLabel']);
        self::assertSame('Save', $narrowed['confirm']['okLabel']);

        self::assertNull($this->preview(['name' => 'disc', 'extensions' => 'iso, img, bin'], 'previewGroup')['confirm'], 'The list only grows.');
        self::assertNull($this->preview(['name' => 'audio', 'extensions' => 'flac'], 'previewGroup')['confirm'], 'No rule names this group.');

        // An only-list names the group too, so the question counts the files and names the rule.
        $this->config->setDatabaseSettings(['library.index.only_extensions' => '@video, nfo']);
        $both = $this->preview(['name' => 'video', 'extensions' => 'mp4'], 'previewGroup');
        self::assertIsArray($both['confirm']);
        self::assertIsString($both['confirm']['message']);
        self::assertStringStartsWith(NameMark::fromStars('With this list, the rules under *Indexing Scope* take 4 of 5 indexed files out of the library at the next scan. The files on disk stay. The *Auto Tagging* rule “4K”, which names @video, no longer looks at files with the extensions '), $both['confirm']['message']);
        self::assertMatchesRegularExpression('/, and \d+ more\.$/', $both['confirm']['message']);
        self::assertSame(ConfirmLines::of(RetiredFiles::cases()), $both['confirm']['list'], 'The list stays what the scan takes.');
    }

    /** Delete leaves a rule that names the group undecided, and Reset takes away what the built-in list lacks. */
    public function testTheRemovalPreviewNamesTheAutoTaggingRules(): void
    {
        $groups = $this->service(ExtensionGroupService::class);
        self::assertTrue($groups->createGroup('mine', 'nfo, txt')->isSuccess());
        self::assertTrue($groups->updateGroup('disc', 'iso, img, bin')->isSuccess());
        $this->saveRule('Notes A', '@mine');
        $this->saveRule('Notes B', 'mkv, @mine');
        $this->saveRule('4K', '@video, @disc');

        $deleted = $this->preview(['name' => 'mine'], 'previewGroupRemoval');
        self::assertIsArray($deleted['confirm']);
        self::assertSame(NameMark::fromStars('Without the group, the *Auto Tagging* rules “Notes A” and “Notes B”, which name @mine, leave every title they look at undecided until you change the extensions in their sentences on the *Title Tags* page in *Settings*.'), $deleted['confirm']['message']);
        self::assertSame(['Notes A', 'Notes B'], $deleted['confirm']['list']);
        self::assertSame('The tags these rules gave stay on their titles while the titles are undecided.', $deleted['confirm']['detail']);
        self::assertSame(NameMark::fromStars('The *Auto Tagging* rules that name @mine:'), $deleted['confirm']['listLabel']);

        // One rule reads in the singular.
        self::assertTrue($groups->createGroup('boxsets', 'iso')->isSuccess());
        $this->saveRule('Box Sets', '@boxsets');
        $one = $this->preview(['name' => 'boxsets'], 'previewGroupRemoval');
        self::assertIsArray($one['confirm']);
        self::assertSame('The tags this rule gave stay on their titles while the titles are undecided.', $one['confirm']['detail']);
        self::assertSame(NameMark::fromStars('The *Auto Tagging* rule that names @boxsets:'), $one['confirm']['listLabel']);

        $reset = $this->preview(['name' => 'disc'], 'previewGroupRemoval');
        self::assertIsArray($reset['confirm']);
        self::assertSame(NameMark::fromStars('With the built-in list, the *Auto Tagging* rule “4K”, which names @disc, no longer looks at files with the extension bin.'), $reset['confirm']['message']);

        self::assertTrue($groups->updateGroup('disc', 'iso')->isSuccess());
        self::assertNull($this->preview(['name' => 'disc'], 'previewGroupRemoval')['confirm'], 'The built-in list is wider.');
    }

    /** A save asks for the files it adds, and the count holds every file the next scan takes. */
    public function testOnlyTheFilesASaveAddsAreCounted(): void
    {
        $factory = $this->service(ScanExclusionPolicyFactory::class);
        $before = $factory->withIndexRules(['library.exclude.ignore_extensions' => 'nfo']);
        self::assertSame(0, $this->countsBeside($before, ['library.exclude.ignore_extensions' => 'nfo'])['added']);
        self::assertSame(0, $this->countsBeside($before, [])['added'], 'A rule taken away retires nothing.');
        $both = $this->countsBeside($before, ['library.exclude.ignore_extensions' => 'nfo', 'library.exclude.ignore_patterns' => '*/Sample/*']);
        self::assertSame([1, 2], [$both['added'], $both['excluded']], 'The next scan takes the files of both saves.');
    }

    /** A file of no configured library, or of a work folder, is left alone by a scan. */
    public function testOnlyFilesOfConfiguredLibrariesAreCounted(): void
    {
        $this->insert('libraries', ['id' => 2, 'name' => 'Work', 'kind' => 'work_folder']);
        $this->db->exec('UPDATE media_files SET library_id = CASE id WHEN 11 THEN 2 WHEN 12 THEN NULL ELSE library_id END');

        $data = $this->preview(['library.index.only_extensions' => 'mkv']);

        self::assertSame([0, 3], [$data['excluded'], $data['total']]);
    }

    /**
     * Removing the rule brings the files back, so the question warns rather than reads as a
     * deletion, and it names nothing a newcomer has not met on that page.
     */
    public function testTheQuestionWarnsInPlainWords(): void
    {
        $confirm = Cast::toStringKeyedArray($this->preview(['library.exclude.ignore_extensions' => 'nfo'])['confirm']);

        self::assertSame('warning', $confirm['variant']);
        self::assertSame('What goes away until then:', $confirm['listLabel']);
        self::assertSame('Titles, file history, and tags stay. Remove the rule and scan the library, and the files come back.', $confirm['detail']);
        self::assertStringNotContainsString('Guard', (string) json_encode($confirm));
    }

    public function testTheDialogListsWhatTheScanTakes(): void
    {
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $paths = [$this->libraryPath . '/Example/episode.mkv'];
        $snapshots = $this->service(LiveFileSnapshotRepository::class);
        $cleaner = $this->service(RegenerableFileDataCleaner::class);

        $writes = WriteRecorder::during($this->db, function () use ($paths, $snapshots, $cleaner): void {
            $retired = $snapshots->markMissingLivePathsDeleted($paths, DbClock::now(), DeleteReason::EXCLUDED);
            self::assertTrue($retired->isSuccess(), $retired->getMessage());
            $purged = $cleaner->purgeByScope([$this->libraryPath], []);
            self::assertTrue($purged->isSuccess(), $purged->getMessage());
        });

        self::assertConfirmListsTheWrites(RetiredFiles::cases(), $writes, [
            'library_file_generations.generation' => 'a cache version',
            'app_table_changes.changes' => 'a cache version',
            'cache_episode_order_groups' => 'a cache, which marks each series the write can move as owed a new grouping',
            'media_titles.added_at' => 'a title dated by its files is dated again by the files it keeps, and the files come back with their date',
        ]);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'), 'Titles stay.');
        self::assertFileExists($paths[0]);
    }

    /**
     * @param array<string, string> $values
     * @return array{excluded: int, added: int, total: int}
     */
    private function countsBeside(ScanExclusionPolicy $before, array $values): array
    {
        $counted = $this->service(ExcludedFileCountRepository::class)
            ->counts($this->service(ScanExclusionPolicyFactory::class)->withIndexRules($values), $before);
        self::assertTrue($counted->isSuccess(), $counted->getMessage());

        return $counted->getValue();
    }

    /**
     * @param array<string, string> $posted
     * @return array<string, mixed>
     */
    private function preview(array $posted, string $method = 'preview'): array
    {
        $controller = $this->service(ExclusionPreviewController::class);
        $response = match ($method) {
            'preview'      => $controller->preview(new Request('POST', '/ui/settings/scanning/exclusion-preview', [], [], $posted)),
            'previewGroup' => $controller->previewGroup(new Request('POST', '/ui/settings/scanning/extension-group-preview', [], [], $posted)),
            default        => $controller->previewGroupRemoval(new Request('POST', '/ui/settings/scanning/extension-group-removal-preview', [], [], $posted)),
        };
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = Json::decodeValue($response->getBody(), $error);
        self::assertIsArray($body);
        self::assertIsArray($body['data']);

        return Cast::toStringKeyedArray($body['data']);
    }

    private function saveRule(string $name, string $fileExtensions): void
    {
        $saved = $this->service(TitleTagRuleRepository::class)->saveRow(
            null,
            $name,
            TitleTagRuleService::normalizedName($name),
            false,
            'maintain',
            'any_file',
            $fileExtensions,
            TitleTagRuleService::normalizeConditions([['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie']]]),
        );
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    /** @return list<string> */
    private function livePaths(): array
    {
        $paths = [];
        $rows = $this->db->query('SELECT file_path FROM media_files WHERE deleted_at IS NULL');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }

        return $paths;
    }
}
