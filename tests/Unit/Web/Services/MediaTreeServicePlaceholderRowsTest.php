<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The tree's on-disk fallback.
 *
 * `buildPlaceholderTreeRows()` runs when a user path-jumps into a directory the scan has
 * never reached: it `scandir`s the folder and produces rows in the SAME shape
 * `TreeRepository::fetchChildren()` returns, so the tree renders immediate structure and
 * each placeholder is swapped for a real row as `file.updated` events arrive.
 *
 * "The same shape" is the whole contract, and nothing asserted it. A mutation baseline
 * found every field of both row shapes individually mutable, along with the extension
 * parse, the folder-first sort and the guard that keeps a non-directory out. A placeholder
 * missing a key the renderer reads is an undefined-index on the tree; one carrying a wrong
 * `type` sorts a file above a folder and then never gets swapped, because the swap is keyed
 * on the row it replaced.
 */
final class MediaTreeServicePlaceholderRowsTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use CreatesTemporaryDirectories;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('media-tree-placeholder') . '/media-tree-placeholder';
        self::assertTrue(mkdir($this->root, 0777, true));
    }


    // The two row shapes


    /**
     * A directory becomes a five-key folder row and nothing more. It carries no file
     * fields, because a folder has no size, no extension and no media file id.
     */
    public function testADirectoryBecomesAFolderRowCarryingOnlyTheFolderFields(): void
    {
        self::assertTrue(mkdir($this->root . '/Season 01'));

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 3);

        self::assertCount(1, $rows);
        self::assertSame([
            'depth'          => 3,
            'parent_path'    => $this->root,
            'full_path'      => str_replace('\\', '/', $this->root . DIRECTORY_SEPARATOR . 'Season 01'),
            'item_name'      => 'Season 01',
            'is_placeholder' => true,
            'type'           => 'folder',
            'file_count'     => 0,
        ], $rows[0]);
    }

    /**
     * A file becomes the full row the tree renderer reads, with the placeholder values
     * that make it visibly provisional: `id` 0, with nothing to link to yet, and every
     * metadata field empty rather than absent. The lane draws awaiting scan from
     * `is_placeholder`.
     */
    public function testAFileBecomesTheFullRowShapeTheRendererReads(): void
    {
        file_put_contents($this->root . '/Episode 01.mkv', str_repeat('x', 1_234));
        touch($this->root . '/Episode 01.mkv', 1_700_000_000);

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 2);

        self::assertCount(1, $rows);
        self::assertSame([
            'depth'           => 2,
            'parent_path'     => $this->root,
            'full_path'       => str_replace('\\', '/', $this->root . DIRECTORY_SEPARATOR . 'Episode 01.mkv'),
            'item_name'       => 'Episode 01.mkv',
            'is_placeholder'  => true,
            'type'            => 'file',
            'file_count'      => 1,
            'id'              => 0,
            'media_title_id'  => 0,
            'filename'        => 'Episode 01.mkv',
            'file_path'       => str_replace('\\', '/', $this->root . DIRECTORY_SEPARATOR . 'Episode 01.mkv'),
            'file_extension'  => 'mkv',
            'file_size'       => 1_234,
            'file_mtime'      => 1_700_000_000,
            'container'       => '',
            'video_codec'     => '',
            'resolution'      => '',
            'duration'        => 0,
            'created_at'      => '',
            'library_id'      => 0,
            'title'           => '',
            'basepath'        => $this->root,
            'group_label'     => '',
            'media_type'      => 'other',
            'exists'          => true,
            'stale'           => false,
        ], $rows[0]);
    }

    /**
     * Both `full_path` and `file_path` are normalized to forward slashes. Windows builds
     * them with a backslash separator, and a stored path with the wrong separator does not
     * match the one the scan writes. Which is how a placeholder never gets swapped.
     */
    public function testBothPathFieldsAreNormalizedToForwardSlashes(): void
    {
        file_put_contents($this->root . '/a.mkv', 'x');
        self::assertTrue(mkdir($this->root . '/sub'));

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 1);

        foreach ($rows as $row) {
            self::assertIsString($row['full_path']);
            self::assertStringNotContainsString('\\', $row['full_path'], 'full_path must use one separator');
            if (($row['file_path'] ?? null) !== null) {
                self::assertIsString($row['file_path']);
                self::assertStringNotContainsString('\\', $row['file_path'], 'file_path must use one separator');
            }
        }
    }


    // The extension parse


    /**
     * The extension is what follows the LAST dot, lowercased. And only when that dot is
     * neither the first character (a dotfile has no extension, it has a name) nor the last
     * (a trailing dot leaves nothing after it).
     *
     * The trailing-dot half cannot be exercised here: Windows silently strips a trailing dot
     * at creation, so `trailing.` becomes `trailing` on disk and the case never reaches the
     * parse. Rather than assert the development host's answer to a question it cannot ask,
     * the case is left out as an equivalent mutant. `a.b` below pins the other side of the
     * same comparison (a one-character extension at the very end), so the bound is not
     * unheld.
     */
    #[DataProvider('filenamesAndTheirExtensions')]
    public function testTheExtensionIsWhatFollowsTheLastInteriorDot(string $filename, string $expected): void
    {
        file_put_contents($this->root . '/' . $filename, 'x');

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 1);

        self::assertCount(1, $rows);
        self::assertSame($expected, $rows[0]['file_extension'], $filename);
    }

    /** @return array<string, array{string, string}> */
    public static function filenamesAndTheirExtensions(): array
    {
        return [
            'an ordinary extension'         => ['show.mkv', 'mkv'],
            'the LAST dot wins'             => ['show.s01e01.1080p.mkv', 'mkv'],
            'an uppercase extension is lowered' => ['SHOW.MKV', 'mkv'],
            'a mixed-case extension is lowered' => ['show.MkV', 'mkv'],
            'no dot at all'                 => ['README', ''],
            'a leading dot is a name, not an extension' => ['.hidden', ''],
            'a one-character extension'     => ['a.b', 'b'],
        ];
    }


    // Ordering and the guards


    /**
     * Folders first, then files, each alphabetically and case-insensitively. The same
     * ordering the SQL path produces, so a path-jump does not visibly reorder itself the
     * moment the real rows arrive.
     */
    public function testFoldersSortBeforeFilesAndEachGroupSortsCaseInsensitively(): void
    {
        foreach (['zeta.mkv', 'Alpha.mkv', 'beta.mkv'] as $file) {
            file_put_contents($this->root . '/' . $file, 'x');
        }
        foreach (['Zulu', 'alpha', 'Bravo'] as $dir) {
            self::assertTrue(mkdir($this->root . '/' . $dir));
        }

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 1);

        self::assertSame(
            ['alpha', 'Bravo', 'Zulu', 'Alpha.mkv', 'beta.mkv', 'zeta.mkv'],
            array_map(static fn(array $row): mixed => $row['item_name'], $rows),
        );
    }

    /** The two directory self-references are never rows. They would nest the tree into itself. */
    public function testTheDotEntriesAreNeverRows(): void
    {
        self::assertTrue(mkdir($this->root . '/real'));

        $rows = $this->service()->buildPlaceholderTreeRows($this->root, 1);

        self::assertSame(['real'], array_map(static fn(array $row): mixed => $row['item_name'], $rows));
    }

    /**
     * A path that is not a directory produces nothing rather than a row for itself. The
     * trailing separator is stripped first, so the guard sees the same string whichever
     * way the caller spelled the folder.
     */
    #[DataProvider('pathsThatAreNotFolders')]
    public function testAPathThatIsNotAFolderProducesNoRows(string $suffix): void
    {
        file_put_contents($this->root . '/a-file.mkv', 'x');

        self::assertSame([], $this->service()->buildPlaceholderTreeRows($this->root . $suffix, 1));
    }

    /** @return array<string, array{string}> */
    public static function pathsThatAreNotFolders(): array
    {
        return [
            'a file'              => ['/a-file.mkv'],
            'a path that is gone' => ['/does-not-exist'],
        ];
    }

    public function testAnEmptyFolderPathProducesNoRows(): void
    {
        self::assertSame([], $this->service()->buildPlaceholderTreeRows('', 1));
        self::assertSame([], $this->service()->buildPlaceholderTreeRows('/', 1), 'a bare separator trims to empty');
    }

    /**
     * The trailing separator is stripped before the folder is used, so `parent_path` and
     * `basepath` never carry one. They are compared against stored paths, which do not.
     */
    public function testATrailingSeparatorIsStrippedFromTheFolderItReports(): void
    {
        file_put_contents($this->root . '/a.mkv', 'x');

        $rows = $this->service()->buildPlaceholderTreeRows($this->root . '/', 1);

        self::assertCount(1, $rows);
        self::assertSame($this->root, $rows[0]['parent_path']);
        self::assertSame($this->root, $rows[0]['basepath']);
    }

    private function service(?\App\Core\Files\UnreachableRootGuard $rootGuard = null): MediaTreeService
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaTreeService(
            self::createStub(MediaTableService::class),
            self::createStub(LibraryRepository::class),
            self::createStub(TitlePathResolver::class),
            $this->webSettings(),
            new ResultHandler($logger),
            $logger,
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    /** A folder on a share that gives no answer has no placeholder rows, at once, and is asked from a child. */
    public function testAFolderOnASilentShareHasNoRows(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();

        $rows = $this->service(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk))->buildPlaceholderTreeRows('//nas/media/Shows/Show', 3);

        self::assertSame([], $rows);
        self::assertSame(['//nas/media'], $disk->asked);
    }
}
