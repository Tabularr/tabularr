<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Library\TitleTags\TitleTagTaskScope;
use PHPUnit\Framework\TestCase;

/**
 * Tag-aware task scope, resolved against the assignments as they are at launch.
 *
 * The class had no test of any kind. Its answer decides which files a task actually
 * touches, so a wrong one is not a wrong report. It is a batch job running over files
 * the user excluded, or skipping the ones they picked, with nothing in the outcome to
 * say so.
 */
final class TitleTagTaskScopeTest extends TestCase
{
    private SqliteConnection $db;
    private TitleTagTaskScope $scope;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->scope = new TitleTagTaskScope($mainDatabase, $logger, new SqliteRunnerFactory());

        $this->seedTag(1, 'anime');
        $this->seedTag(2, 'keep');
        $this->seedTag(3, 'skip');
        // Title 1, anime + keep. Title 2, anime only. Title 3, skip. Title 4, untagged.
        $this->seedTitle(1, 10, 100, '/media/A/one.mkv');
        $this->seedTitle(2, 20, 200, '/media/A/two.mkv');
        $this->seedTitle(3, 30, 300, '/media/A/three.mkv');
        $this->seedTitle(4, 40, 400, '/media/A/four.mkv');
        $this->assign(1, 1);
        $this->assign(1, 2);
        $this->assign(2, 1);
        $this->assign(3, 3);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * On Linux and a Mac a backslash is a character a folder's name may hold, so a task started for
     * the folder `AC\DC` finds its files and not those of a folder `AC`. On Windows it separates folders.
     */
    public function testAFolderNamedWithABackslashFindsItsFilesOnLinuxAndAMac(): void
    {
        $this->seedTitle(5, 50, 500, '/music/AC\\DC/Back in Black/one.flac');
        $this->seedTitle(6, 60, 600, '/music/AC/DC/two.flac');
        $this->assign(5, 1);
        $this->assign(6, 1);
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $files = static function (HostPlatform $host, string $target) use ($mainDatabase): array {
            $found = (new TitleTagTaskScope($mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $host))->resolve([$target], ['anime'], [], 'any');
            self::assertTrue($found->isSuccess(), $found->getMessage());

            return $found->getValue()['paths'];
        };

        foreach ([HostPlatform::Linux, HostPlatform::MacOs] as $host) {
            self::assertSame(['/music/AC\\DC/Back in Black/one.flac'], $files($host, '/music/AC\\DC'), $host->name);
            self::assertSame(['/music/AC\\DC/Back in Black/one.flac'], $files($host, '/music/AC\\DC/'), $host->name);
            self::assertSame(['/music/AC\\DC/Back in Black/one.flac'], $files($host, '/music/AC\\DC/Back in Black/one.flac'), $host->name);
        }
        self::assertSame(['/music/AC/DC/two.flac'], $files(HostPlatform::Windows, '\\music\\AC\\DC'));
        self::assertSame(['/music/AC/DC/two.flac'], $files(HostPlatform::Windows, '\\music\\AC\\DC\\two.flac'), 'A file.');
    }

    /** No tags on either side is not a scope. The target list is handed straight back. */
    public function testNoTagsAtAllLeavesTheTargetListUntouchedAndCostsNoQuery(): void
    {
        $result = $this->scope->resolve(['/media/A', '/media/B/missing.mkv'], [], [], 'any');

        self::assertTrue($result->isSuccess());
        self::assertSame(['/media/A', '/media/B/missing.mkv'], $result->getValue()['paths'], 'Nothing is resolved away.');
        self::assertSame(0, $result->getValue()['excluded']);
        self::assertSame('No title-tag task scope configured.', $result->getMessage());
    }

    /**
     * `any` keeps a file whose title carries at least one required tag; `all` keeps only
     * the titles carrying every one.
     *
     * The operator and the threshold are chosen on the same line
     * (`'=' : '>='` and `count($required) : 1`), and mixing them up in either direction
     * is a scope that silently means the other thing. "all" running on titles that have
     * one of the tags is a batch job over files the user did not select.
     */
    public function testTheRequiredModeChoosesBetweenAtLeastOneTagAndAllOfThem(): void
    {
        $any = $this->scope->resolve(['/media/A'], ['anime', 'keep'], [], 'any');
        self::assertTrue($any->isSuccess(), $any->getMessage());
        self::assertSame(['/media/A/one.mkv', '/media/A/two.mkv'], $any->getValue()['paths']);

        $all = $this->scope->resolve(['/media/A'], ['anime', 'keep'], [], 'all');
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertSame(['/media/A/one.mkv'], $all->getValue()['paths'], 'Only the title carrying both survives "all".');
    }

    /** An excluded tag removes its titles even when nothing is required. */
    public function testAnExcludedTagRemovesItsTitlesOnItsOwn(): void
    {
        $result = $this->scope->resolve(['/media/A'], [], ['skip'], 'any');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['/media/A/four.mkv', '/media/A/one.mkv', '/media/A/two.mkv'],
            $result->getValue()['paths'],
            'Everything but the skipped title, untagged files included.',
        );
    }

    /** Required and excluded are ANDed: a title carrying both is out. */
    public function testExclusionWinsOverAMetRequirement(): void
    {
        $this->assign(2, 3);

        $result = $this->scope->resolve(['/media/A'], ['anime'], ['skip'], 'any');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/A/one.mkv'], $result->getValue()['paths']);
    }

    /**
     * Tag keys arrive from a form as free text: they are lower-cased, trimmed,
     * comma-split and de-duplicated before they reach the query.
     *
     * A key that survives with its whitespace matches nothing, and under `all` a
     * duplicate raises the threshold. `['anime', 'anime']` would demand two distinct
     * tags and resolve to nothing at all.
     */
    public function testTagKeysAreSplitTrimmedLowercasedAndDeduplicated(): void
    {
        $result = $this->scope->resolve(['/media/A'], [' ANIME , keep ', 'Anime'], [], 'all');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/A/one.mkv'], $result->getValue()['paths'], 'Two distinct keys, not three.');

        $blankOnly = $this->scope->resolve(['/media/A'], ['  ', ','], [], 'any');
        self::assertTrue($blankOnly->isSuccess(), $blankOnly->getMessage());
        self::assertSame(
            ['/media/A'],
            $blankOnly->getValue()['paths'],
            'A list that normalizes to nothing is no scope at all.',
        );
    }

    /**
     * A target path may be a file or a directory, and the directory form stops at the
     * folder boundary.
     *
     * The predicate is an exact match OR a `rtrim($path,'/\\') . '/%'` LIKE with the
     * wildcards escaped. Losing the trailing slash sweeps in `/media/A Extras`; losing
     * the escaping lets a literal `_` in a real folder name match any character.
     */
    public function testADirectoryTargetCoversItsSubtreeWithoutReachingASiblingPrefix(): void
    {
        $this->seedTitle(5, 50, 500, '/media/A Extras/bonus.mkv');
        $this->assign(5, 1);

        $result = $this->scope->resolve(['/media/A'], ['anime'], [], 'any');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['/media/A/one.mkv', '/media/A/two.mkv'],
            $result->getValue()['paths'],
            'A folder sharing a name prefix is a different folder.',
        );

        $exact = $this->scope->resolve(['/media/A/two.mkv'], ['anime'], [], 'any');
        self::assertTrue($exact->isSuccess(), $exact->getMessage());
        self::assertSame(['/media/A/two.mkv'], $exact->getValue()['paths'], 'An exact file path resolves to itself.');
    }

    /**
     * A target list that trims away to nothing resolves to nothing. Not to the whole
     * library.
     *
     * The empty-predicate guard is what stands between a blank form field and a task
     * running over every file there is.
     */
    public function testABlankTargetListResolvesToNothingRatherThanEverything(): void
    {
        $result = $this->scope->resolve(['   ', ''], ['anime'], [], 'any');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()['paths']);
        self::assertSame(0, $result->getValue()['excluded']);
        self::assertSame('No task target paths.', $result->getMessage());
    }

    /**
     * A whole-scope run asks the tags across every library, so an empty target list then
     * covers every folder, and the tags still decide which files are in it.
     */
    public function testAWholeLibraryScopeAsksTheTagsAcrossEveryFolder(): void
    {
        $this->seedTitle(5, 50, 500, '/media/B/five.mkv');
        $this->assign(5, 1);

        $result = $this->scope->resolve([], ['anime'], ['keep'], 'any', wholeLibrary: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/A/two.mkv', '/media/B/five.mkv'], $result->getValue()['paths']);
        self::assertSame(0, $result->getValue()['excluded']);
    }

    /** Soft-deleted rows are not in scope, whatever their title is tagged with. */
    public function testASoftDeletedFileIsNeverInScope(): void
    {
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-08-30 00:00:00' WHERE id = 100"));

        $result = $this->scope->resolve(['/media/A'], ['anime'], [], 'any');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['/media/A/two.mkv'], $result->getValue()['paths']);
    }

    /**
     * `excluded` is the count the launch screen shows, and it never goes negative.
     *
     * One directory target that fans out to two files is `max(0, 1 - 2)`. The floor is
     * what stops "-1 files excluded" reaching a user, and the subtraction is what makes
     * the number mean anything at all when a scope removes files.
     */
    public function testTheExcludedCountIsFlooredAtZeroAndCountsWhatTheScopeRemoved(): void
    {
        $fannedOut = $this->scope->resolve(['/media/A'], ['anime'], [], 'any');
        self::assertTrue($fannedOut->isSuccess(), $fannedOut->getMessage());
        self::assertCount(2, $fannedOut->getValue()['paths']);
        self::assertSame(0, $fannedOut->getValue()['excluded'], 'One target, two files — never negative.');

        $perFile = $this->scope->resolve(
            ['/media/A/one.mkv', '/media/A/two.mkv', '/media/A/three.mkv', '/media/A/four.mkv'],
            ['anime'],
            [],
            'any',
        );
        self::assertTrue($perFile->isSuccess(), $perFile->getMessage());
        self::assertSame(['/media/A/one.mkv', '/media/A/two.mkv'], $perFile->getValue()['paths']);
        self::assertSame(2, $perFile->getValue()['excluded'], 'Two of the four targets fell outside the scope.');
    }

    /** The scope read a page at a time, each page after the last path of the one before, holds every file the whole read holds. */
    public function testTheScopeReadAPageAtATimeHoldsTheFilesOfTheWholeRead(): void
    {
        $this->seedTag(91, 'paged');
        foreach ([91 => '/media/P/one.mkv', 92 => '/media/P/two.mkv', 93 => '/media/Q/three.mkv', 94 => '/media/R/four.mkv'] as $id => $path) {
            $this->seedTitle($id, $id, $id, $path);
            if ($id !== 93) {
                $this->assign($id, 91);
            }
        }
        $whole = $this->scope->resolve([], ['paged'], [], 'any', wholeLibrary: true);
        self::assertTrue($whole->isSuccess(), $whole->getMessage());

        $paged = [];
        $after = '';
        do {
            $page = $this->scope->resolve([], ['paged'], [], 'any', true, [$after, 2]);
            self::assertTrue($page->isSuccess(), $page->getMessage());
            $paths = $page->getValue()['paths'];
            self::assertLessThanOrEqual(2, count($paths));
            $paged = [...$paged, ...$paths];
            $after = $paths === [] ? $after : $paths[count($paths) - 1];
        } while (count($paths) === 2);

        $expected = $whole->getValue()['paths'];
        sort($expected);
        self::assertSame(['/media/P/one.mkv', '/media/P/two.mkv', '/media/R/four.mkv'], $expected);
        self::assertSame($expected, $paged);
    }

    private function seedTag(int $id, string $key): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES ({$id}, '{$key}', '{$key}', '{$key}', '{$now}', '{$now}')",
        ));
    }

    private function assign(int $titleId, int $tagId): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES ({$titleId}, {$tagId}, 'person', '', '{$now}')",
        ));
    }

    private function seedTitle(int $titleId, int $itemId, int $fileId, string $path): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES ({$titleId}, 'Title {$titleId}', '/media/title-{$titleId}', 'movie', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             VALUES ({$itemId}, {$titleId}, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$fileId}, {$itemId}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$now}')",
        ));
    }
}
